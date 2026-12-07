<?php

declare(strict_types=1);

namespace winterBootTests;

use dev\winterframework\exception\code\CodedException;
use dev\winterframework\exception\code\ErrorCodes;
use dev\winterframework\test\error\ErrorCodeAssert;
use winterBootTests\Support\TestCase;

/**
 * Doc 15 slice A (README P10): every framework throwable carries a specific
 * error code. The sites and classes not migrated yet are listed in baselines
 * that may only shrink; the 2.4.0 tag needs both baselines empty.
 *
 * Regenerate after migrating sites:
 *     WB_UPDATE_ERROR_BASELINE=1 php srcTests/run.php ThrowSiteGuard
 */
final class ThrowSiteGuardTest extends TestCase {
    private const SRC = __DIR__ . '/../src';
    private const SITE_BASELINE = __DIR__ . '/fixtures/error-codes/uncoded-baseline.txt';
    private const CLASS_BASELINE = __DIR__ . '/fixtures/error-codes/uncoded-classes.txt';

    /** Areas written for 2.4: fully coded, never in a baseline. */
    private const PHASED = [
        'resilience/', 'validation/', 'web/problem/', 'core/web/error/', 'exception/code/',
        'exception/builtin/', 'test/error/', 'core/aop/AopInvocation.php', 'core/aop/AopReentry.php',
        'task/scheduling/', 'util/Clock.php', 'util/SystemClock.php', 'test/FakeClock.php',
        'web/client/exchange/', 'stereotype/web/client/', 'test/web/client/', 'schema/',
        'web/client/RestRequestSpec.php',
        'test/WinterTest', 'stereotype/test/', 'core/app/WinterHeadlessWebApplication.php',
        'ai/', 'test/ai/', 'mcp/McpToolExecutor.php', 'mcp/McpToolOutcome.php',
    ];

    /**
     * Extendable roots whose class default is WINTER-APP-0000 by design (an
     * application subclass without a code is "uncoded"; framework sites always
     * pass a specific code), and the coded built-ins, whose sites must attach
     * a code.
     */
    private const CLASS_ALLOWLIST = [
        'dev\winterframework\exception\WinterException' => 'extendable root, APP-0000',
        'dev\winterframework\exception\HttpRestException' => 'extendable root, APP-0000',
        'dev\winterframework\web\problem\ErrorResponseException' => 'application-authored problem, APP-0000',
        'dev\winterframework\exception\builtin\WinterTypeError' => 'coded built-in',
        'dev\winterframework\exception\builtin\WinterValueError' => 'coded built-in',
        'dev\winterframework\exception\builtin\WinterInvalidArgumentException' => 'coded built-in',
        'dev\winterframework\exception\builtin\WinterUnexpectedValueException' => 'coded built-in',
        'dev\winterframework\exception\builtin\WinterLogicException' => 'coded built-in',
        'dev\winterframework\exception\builtin\WinterBadMethodCallException' => 'coded built-in',
        'dev\winterframework\exception\builtin\WinterOverflowException' => 'coded built-in',
        'dev\winterframework\exception\builtin\WinterLengthException' => 'coded built-in',
        'dev\winterframework\exception\builtin\WinterOutOfBoundsException' => 'coded built-in',
        'dev\winterframework\exception\builtin\WinterRuntimeException' => 'coded built-in',
        'dev\winterframework\exception\builtin\WinterJsonException' => 'coded built-in',
        'dev\winterframework\exception\builtin\WinterReflectionException' => 'coded built-in',
    ];

    /** The only dynamic `throw new $class(`: every $class there is a RestClientException subclass. */
    private const DYNAMIC_ALLOWLIST = ['web/client/stream/HttpStreamClient.php'];

    public function __construct() {
        if (getenv('WB_UPDATE_ERROR_BASELINE') === '1') {
            file_put_contents(self::SITE_BASELINE, self::header('<relative path> <uncoded sites>')
                . ErrorCodeAssert::generateBaseline(self::SRC));
            $classes = '';
            foreach (ErrorCodeAssert::uncodedClasses(self::SRC) as $class => $why) {
                if (!isset(self::CLASS_ALLOWLIST[$class])) {
                    $classes .= $class . "\n";
                }
            }
            file_put_contents(self::CLASS_BASELINE, self::header('<class>') . $classes);
        }
    }

    private static function header(string $format): string {
        return "# Doc 15 migration ratchet: may only shrink; must be empty for the 2.4.0 tag.\n# Format: $format\n";
    }

    public function testEveryThrowableClassResolvesACode(): void {
        $baseline = [];
        foreach (file(self::CLASS_BASELINE, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            if ($line !== '' && $line[0] !== '#') {
                $baseline[trim($line)] = true;
            }
        }
        $uncoded = ErrorCodeAssert::uncodedClasses(self::SRC);
        $problems = [];
        foreach ($uncoded as $class => $why) {
            if ($why === 'not a CodedException') {
                $problems[] = $class . ' is not a CodedException';
            } else if (!isset(self::CLASS_ALLOWLIST[$class]) && !isset($baseline[$class])) {
                $problems[] = $class . ' has no specific class default (' . $why . ')';
            }
        }
        foreach (array_keys($baseline) as $class) {
            if (!isset($uncoded[$class])) {
                $problems[] = $class . ' is coded now; remove it from uncoded-classes.txt';
            }
            foreach (self::PHASED as $p) {
                if (str_starts_with(str_replace('\\', '/', substr($class, strlen('dev\\winterframework\\'))), $p)) {
                    $problems[] = $class . ' is in a fully coded area';
                }
            }
        }
        $this->assertSame([], $problems);
    }

    public function testEveryThrowSiteHasSpecificCode(): void {
        $this->assertSame([], ErrorCodeAssert::scanThrowSites(self::SRC, self::PHASED, self::SITE_BASELINE, self::DYNAMIC_ALLOWLIST));
    }

    public function testNoBareBuiltinThrows(): void {
        // Bare built-ins are uncoded sites; in the fully coded areas there are none.
        $scan = ErrorCodeAssert::scanDirectory(self::SRC);
        foreach ($scan['uncoded'] as $file => $sites) {
            foreach (self::PHASED as $p) {
                $this->assertFalse(str_starts_with($file, $p), $file . ': ' . implode('; ', $sites));
            }
        }
        $src = "<?php\nnamespace a;\nthrow new \\TypeError('x');\nthrow new \\RuntimeException('y');\n";
        $this->assertSame(2, count(ErrorCodeAssert::scanSource($src)['uncoded']));
    }

    public function testScannerReadsExplicitAndDefaultCodes(): void {
        $src = <<<'PHP'
<?php
namespace dev\winterframework\x;
use dev\winterframework\exception\AnnotationException;
use dev\winterframework\exception\code\RetryError;
use dev\winterframework\exception\code\RetryError as RE;
use dev\winterframework\resilience\retry\RetryException;
use dev\winterframework\exception\builtin\WinterInvalidArgumentException;
function f() {
    throw new AnnotationException('a' . f('(')
        . ')')->withWinterErrorCode(RetryError::UNKNOWN_POLICY);
    throw new WinterInvalidArgumentException('uncoded');
    throw new AnnotationException('zero')->withWinterErrorCode(RetryError::UNCLASSIFIED);
    $e = new RetryException('n', 1, []);
    throw new WinterInvalidArgumentException('x')->withWinterErrorCode(RE::INVALID_RECOVER);
    throw new WinterInvalidArgumentException('no code');
    $o = new \ArrayObject([]);
    $c = new class extends \RuntimeException {};
    throw new $cls('dyn');
}
PHP;
        $r = ErrorCodeAssert::scanSource($src);
        $this->assertSame([
            'line 11: dev\winterframework\exception\builtin\WinterInvalidArgumentException',
            'line 12: dev\winterframework\exception\AnnotationException',
            'line 15: dev\winterframework\exception\builtin\WinterInvalidArgumentException',
        ], $r['uncoded']);
        $this->assertSame([18], $r['dynamic']);
    }

    public function testCodeArgsNeverCarryRequestData(): void {
        $forbidden = ['getQueryParam', 'getQueryParams', 'getPostParam', 'getPostParams', 'getRawBody',
            'getFirstHeader', 'getHeaders', 'getHeader', 'getCookie', 'getCookies', 'getUri', 'getQueryString',
            'getMessage', 'getRequestParamValue'];
        $hits = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::SRC, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->getExtension() !== 'php') {
                continue;
            }
            $toks = \PhpToken::tokenize((string)file_get_contents($f->getPathname()));
            $n = count($toks);
            for ($i = 0; $i < $n; $i++) {
                if ($toks[$i]->text !== 'withWinterErrorCode' || ($toks[$i - 1]->id ?? 0) !== T_OBJECT_OPERATOR) {
                    continue;
                }
                $depth = 0;
                for ($j = $i + 1; $j < $n; $j++) {
                    if ($toks[$j]->text === '(') {
                        $depth++;
                    } else if ($toks[$j]->text === ')' && --$depth === 0) {
                        break;
                    } else if (in_array($toks[$j]->text, $forbidden, true)) {
                        $hits[] = $f->getFilename() . ':' . $toks[$j]->line . ' ' . $toks[$j]->text;
                    }
                }
            }
        }
        $this->assertSame([], $hits);
    }

    public function testDynamicThrowAllowlisted(): void {
        $scan = ErrorCodeAssert::scanDirectory(self::SRC);
        $this->assertSame(self::DYNAMIC_ALLOWLIST, array_keys($scan['dynamic']));
        $src = (string)file_get_contents(self::SRC . '/web/client/stream/HttpStreamClient.php');
        $this->assertTrue(str_contains($src, 'RestClientTimeoutException::class')
            || str_contains($src, 'RestClientException'), 'the dynamic class is a RestClientException');
        $this->assertTrue(is_a(\dev\winterframework\web\client\RestClientException::class, CodedException::class, true));
        $this->assertTrue(ErrorCodes::defaultOf(\dev\winterframework\web\client\RestClientException::class) !== null);
    }
}
