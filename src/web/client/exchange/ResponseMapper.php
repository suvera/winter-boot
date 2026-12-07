<?php
declare(strict_types=1);

namespace dev\winterframework\web\client\exchange;

use dev\winterframework\exception\code\HttpClError;
use dev\winterframework\reflection\ObjectCreator;
use dev\winterframework\web\client\RestClientException;
use dev\winterframework\web\http\HttpHeaders;
use dev\winterframework\web\http\HttpStatus;
use dev\winterframework\web\http\ResponseEntity;
use Throwable;

/**
 * Maps a successful response body to an #[HttpExchange] method's return
 * type (2.4+). Mapping errors name the method and the type, never the body.
 */
final class ResponseMapper {

    private function __construct() {
    }

    /** @throws RestClientException */
    public static function map(ExchangeMethod $m, ClientResponse $response): mixed {
        $spec = $m->returns;
        return match ($spec['kind']) {
            'void' => null,
            'stream' => $response->stream,
            'headers' => self::headers($response->headers),
            'entity' => self::entity($response, self::body($m, $spec['body'], $response)),
            default => self::body($m, $spec, $response),
        };
    }

    /** The error entity of a throwOnError: false group: raw string body. */
    public static function errorEntity(ClientResponse $response): ResponseEntity {
        return self::entity($response, $response->body);
    }

    /** @param array<string, string[]> $headers */
    public static function headers(array $headers): HttpHeaders {
        $out = new HttpHeaders();
        foreach ($headers as $name => $values) {
            foreach ((array)$values as $value) {
                $out->add((string)$name, (string)$value);
            }
        }
        return $out;
    }

    private static function entity(ClientResponse $response, mixed $body): ResponseEntity {
        $entity = new ResponseEntity();
        $status = HttpStatus::findStatus($response->status);
        if ($status !== null) {
            $entity->withStatus($status);
        } else {
            $entity->withStatusCode($response->status);
        }
        $entity->setHeaders(self::headers($response->headers));
        $entity->setBody($body);
        return $entity;
    }

    /** @param array{kind: string, nullable?: bool, class?: string, scalar?: string} $spec */
    private static function body(ExchangeMethod $m, array $spec, ClientResponse $response): mixed {
        $raw = $response->body;
        $nullable = (bool)($spec['nullable'] ?? false);
        $kind = $spec['kind'];
        if ($kind === 'string') {
            return $raw === '' && $nullable ? null : $raw;
        }
        if (trim($raw) === '') {
            if ($nullable) {
                return null;
            }
            if ($kind === 'array') {
                return [];
            }
            throw self::fail($m, $spec, 'the response body is empty');
        }
        try {
            $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            throw self::fail($m, $spec, 'the response body is not valid JSON');
        }
        if ($data === null && $nullable) {
            return null;
        }
        switch ($kind) {
            case 'scalar':
                $type = $spec['scalar'];
                if ($type === 'int' && is_int($data)) {
                    return $data;
                }
                if ($type === 'float' && (is_int($data) || is_float($data))) {
                    return (float)$data;
                }
                if ($type === 'bool' && is_bool($data)) {
                    return $data;
                }
                throw self::fail($m, $spec, 'the JSON value has another type');
            case 'enum':
                $class = $spec['class'];
                $case = (is_int($data) || is_string($data)) ? $class::tryFrom($data) : null;
                if ($case === null) {
                    throw self::fail($m, $spec, 'the value is not a case of the enum');
                }
                return $case;
            case 'array':
                if (!is_array($data)) {
                    throw self::fail($m, $spec, 'expected a JSON object or array');
                }
                return $data;
            case 'dto':
                if (!is_array($data) || ($data !== [] && array_is_list($data))) {
                    throw self::fail($m, $spec, 'expected a JSON object');
                }
                return self::create($m, $spec, $data);
            case 'list':
                if (!is_array($data) || !array_is_list($data)) {
                    throw self::fail($m, $spec, 'expected a JSON array');
                }
                $out = [];
                foreach ($data as $item) {
                    if (!is_array($item)) {
                        throw self::fail($m, $spec, 'an element is not a JSON object');
                    }
                    $out[] = self::create($m, $spec, $item);
                }
                return $out;
            case 'map':
                if (!is_array($data)) {
                    throw self::fail($m, $spec, 'expected a JSON object');
                }
                $out = [];
                foreach ($data as $key => $item) {
                    if (!is_array($item)) {
                        throw self::fail($m, $spec, 'an element is not a JSON object');
                    }
                    $out[$key] = self::create($m, $spec, $item);
                }
                return $out;
        }
        throw self::fail($m, $spec, 'the return type is not supported');
    }

    private static function create(ExchangeMethod $m, array $spec, array $data): object {
        try {
            return ObjectCreator::createObject($spec['class'], $data);
        } catch (Throwable $e) {
            // The binder's message may quote input: report its class only.
            throw self::fail($m, $spec, 'the object could not be built (' . $e::class . ')');
        }
    }

    private static function fail(ExchangeMethod $m, array $spec, string $why): RestClientException {
        $type = match ($spec['kind']) {
            'scalar' => $spec['scalar'],
            'list' => 'list<' . $spec['class'] . '>',
            'map' => 'array<string, ' . $spec['class'] . '>',
            'dto', 'enum' => $spec['class'],
            default => $spec['kind'],
        };
        return new RestClientException('Cannot map response body to ' . $type . ' for ' . $m->shortKey() . ': ' . $why)
            ->withWinterErrorCode(HttpClError::RESPONSE_MAPPING_FAILED);
    }
}
