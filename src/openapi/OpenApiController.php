<?php
declare(strict_types=1);

namespace dev\winterframework\openapi;

use dev\winterframework\core\web\DispatcherServlet;
use dev\winterframework\stereotype\RestController;
use dev\winterframework\stereotype\web\PathVariable;
use dev\winterframework\web\http\HttpStatus;
use dev\winterframework\web\http\HttpRequest;
use dev\winterframework\web\http\ResponseEntity;
use Symfony\Component\Yaml\Yaml;

/**
 * Serves the OpenAPI documents (2.4+). Every body is rendered once at boot
 * (in the Swoole master, inherited by workers); a request only picks a
 * pre-rendered string by its route and compares If-None-Match. Nothing is
 * stored per request.
 */
#[RestController]
final class OpenApiController {

    public const ALLOW = 'GET';

    /** @var array<string, string> routing path ("/openapi.json") => document name */
    private array $routes = [];

    /** @var array<string, array{json: string, pretty: string, yaml: string, etag: string}> */
    private array $rendered = [];

    /**
     * @param array<string, string> $routes routing path => document name
     */
    public function __construct(array $routes = []) {
        $this->routes = $routes;
    }

    /** @param array<string, array> $documents document name => document */
    public function setDocuments(array $documents): void {
        $rendered = [];
        foreach ($documents as $name => $doc) {
            $rendered[$name] = self::render($doc);
        }
        $this->rendered = $rendered;
    }

    public function isReady(): bool {
        return $this->rendered !== [];
    }

    /** @return array{json: string, pretty: string, yaml: string, etag: string} */
    public static function render(array $document): array {
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;
        $json = json_encode($document, $flags);
        return [
            'json' => $json,
            'pretty' => json_encode($document, $flags | JSON_PRETTY_PRINT),
            'yaml' => Yaml::dump(
                json_decode($json, false, 512, JSON_THROW_ON_ERROR),
                10,
                2,
                Yaml::DUMP_OBJECT_AS_MAP | Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE | Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK
            ),
            'etag' => '"' . substr(hash('sha256', $json), 0, 32) . '"',
        ];
    }

    public function json(HttpRequest $request): ResponseEntity {
        return $this->serve($request, false);
    }

    public function yaml(HttpRequest $request): ResponseEntity {
        return $this->serve($request, true);
    }

    /** A version document: <path>/<name>.json or .yaml; names are fixed at boot. */
    public function file(HttpRequest $request, #[PathVariable] string $file): ResponseEntity {
        return $this->serve($request, str_ends_with($file, '.yaml'));
    }

    public function notAllowed(): ResponseEntity {
        return ResponseEntity::status(HttpStatus::$METHOD_NOT_ALLOWED)->withHeader('Allow', self::ALLOW);
    }

    public function notAllowedFile(#[PathVariable] string $file): ResponseEntity {
        return $this->notAllowed();
    }

    private function serve(HttpRequest $request, bool $yaml): ResponseEntity {
        $name = $this->routes[DispatcherServlet::routingPathOf($request)] ?? null;
        $doc = $name === null ? null : ($this->rendered[$name] ?? null);
        if ($doc === null) {
            return ResponseEntity::status(HttpStatus::$NOT_FOUND)
                ->withContentType('application/json')
                ->setBody('{"status":404,"message":"Not Found"}');
        }
        $response = ResponseEntity::status(HttpStatus::$OK)
            ->withHeader('ETag', $doc['etag'])
            ->withHeader('Cache-Control', 'no-cache')
            ->withHeader('X-Content-Type-Options', 'nosniff');
        if (self::matchesEtag($request->getFirstHeader('If-None-Match'), $doc['etag'])) {
            return $response->withStatus(HttpStatus::$NOT_MODIFIED);
        }
        if ($yaml) {
            return $response->withContentType('application/yaml')->setBody($doc['yaml']);
        }
        $pretty = array_key_exists('pretty', $request->getQueryParams());
        return $response->withContentType('application/json')->setBody($pretty ? $doc['pretty'] : $doc['json']);
    }

    /** If-None-Match: "*" or a list of (weak or strong) tags; compared, never echoed. */
    public static function matchesEtag(mixed $header, string $etag): bool {
        if (!is_string($header) || $header === '' || strlen($header) > 2048) {
            return false;
        }
        foreach (explode(',', $header) as $tag) {
            $tag = trim($tag);
            if ($tag === '*' || $tag === $etag || $tag === 'W/' . $etag) {
                return true;
            }
        }
        return false;
    }
}
