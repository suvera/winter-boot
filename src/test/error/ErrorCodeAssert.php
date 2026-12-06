<?php
declare(strict_types=1);

namespace dev\winterframework\test\error;

use dev\winterframework\exception\builtin\WinterLogicException;
use dev\winterframework\exception\code\CodedException;
use dev\winterframework\exception\code\CoreError;
use dev\winterframework\exception\code\ErrorCode;
use dev\winterframework\exception\code\ErrorCodeCatalog;
use dev\winterframework\exception\code\ErrorCodes;
use PhpToken;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Throwable;

/**
 * Test helper for error codes (2.4+), used by winter-boot and the module
 * repositories:
 *
 *  - assertCatalog(): every case of the given enums has a well-formed,
 *    unique code in the given areas, each framework area keeps its …-0000
 *    placeholder, templates have well-formed placeholders, and client-visible
 *    codes have generic templates.
 *  - scanThrowSites(): a token scan of every `new <Throwable>(` (thrown or
 *    not) under a directory. A site is uncoded when its class is not a
 *    CodedException, or when its code (an explicit ->withWinterErrorCode(
 *    Enum::CASE) right after the constructor call, else the class default)
 *    is a …-0000 placeholder or WINTER-CORE-0001. Uncoded sites per file must
 *    match a baseline that may only shrink.
 */
final class ErrorCodeAssert {
    private const PLACEHOLDER = '/\{([A-Za-z][A-Za-z0-9_]*)\}/';

    private function __construct() {
    }

    /**
     * @param class-string<ErrorCode>[] $enums
     * @param string[] $areas
     * @throws WinterLogicException listing every problem
     */
    public static function assertCatalog(array $enums, array $areas): void {
        $problems = self::catalogProblems($enums, $areas);
        if ($problems !== []) {
            throw new WinterLogicException("Error code catalog problems:\n  " . implode("\n  ", $problems))
                ->withWinterErrorCode(CoreError::INVALID_ERROR_CODES);
        }
    }

    /**
     * @param class-string<ErrorCode>[] $enums
     * @param string[] $areas
     * @return string[]
     */
    public static function catalogProblems(array $enums, array $areas): array {
        $problems = [];
        $seen = [];
        $zeroAreas = [];
        $usedAreas = [];
        foreach ($enums as $enum) {
            if (!enum_exists($enum) || !is_a($enum, ErrorCode::class, true)) {
                $problems[] = $enum . ' is not an enum implementing ErrorCode';
                continue;
            }
            foreach ($enum::cases() as $case) {
                $code = (string)$case->value;
                $where = $enum . '::' . $case->name . ' (' . $code . ')';
                $p = ErrorCodeCatalog::problemOf($code, $areas);
                if ($p !== null) {
                    $problems[] = $where . ' ' . $p;
                }
                if (isset($seen[$code])) {
                    $problems[] = $where . ' duplicates ' . $seen[$code];
                }
                $seen[$code] = $enum . '::' . $case->name;
                if (ErrorCodes::isFrameworkCode($code)) {
                    $area = ErrorCodes::areaOf($code);
                    $usedAreas[$area] = true;
                    if (str_ends_with($code, '-0000')) {
                        $zeroAreas[$area] = true;
                    }
                }
                $t = $case->template();
                $bare = (string)preg_replace(self::PLACEHOLDER, '', $t);
                if (trim($t) === '' || str_contains($bare, '{') || str_contains($bare, '}')) {
                    $problems[] = $where . ' has a malformed template';
                }
                $title = $case->title();
                if ($title !== null && str_contains($title, '{')) {
                    $problems[] = $where . ' has placeholders in its title';
                }
                if ($case->isClientVisible() && preg_match(self::PLACEHOLDER, $t) === 1) {
                    $problems[] = $where . ' is client-visible but its template is not generic';
                }
            }
        }
        foreach (array_keys($usedAreas) as $area) {
            if (!isset($zeroAreas[$area])) {
                $problems[] = 'area ' . $area . ' has no WINTER-' . $area . '-0000 placeholder case';
            }
        }
        return $problems;
    }

    /**
     * Compares the uncoded sites under $dir with $baselineFile ("<relative
     * path> <count>" per line). Fails on a file with more uncoded sites than
     * its baseline, on a stale baseline line (fewer sites: shrink it), on any
     * uncoded site under a $phasedPrefixes path (those must be fully coded),
     * and on a dynamic `throw new $var(` outside $dynamicAllowlist.
     *
     * @param string[] $phasedPrefixes relative path prefixes that must have no uncoded site
     * @param string[] $dynamicAllowlist relative paths allowed a dynamic throw
     * @return string[] problems, empty when the guard passes
     */
    public static function scanThrowSites(
        string $dir,
        array $phasedPrefixes,
        string $baselineFile,
        array $dynamicAllowlist = []
    ): array {
        $scan = self::scanDirectory($dir);
        $baseline = self::readBaseline($baselineFile);
        $problems = [];
        foreach ($scan['dynamic'] as $file => $lines) {
            if (!in_array($file, $dynamicAllowlist, true)) {
                $problems[] = $file . ': dynamic throw new $class( at line(s) ' . implode(', ', $lines);
            }
        }
        foreach ($scan['uncoded'] as $file => $sites) {
            foreach ($phasedPrefixes as $prefix) {
                if (str_starts_with($file, $prefix)) {
                    $problems[] = $file . ': uncoded site(s) in a fully coded area: ' . implode('; ', $sites);
                    continue 2;
                }
            }
            $allowed = $baseline[$file] ?? 0;
            if (count($sites) > $allowed) {
                $problems[] = $file . ': ' . count($sites) . ' uncoded site(s), baseline ' . $allowed
                    . ': ' . implode('; ', $sites);
            }
        }
        foreach ($baseline as $file => $allowed) {
            $now = count($scan['uncoded'][$file] ?? []);
            if ($now < $allowed) {
                $problems[] = $file . ': baseline ' . $allowed . ' but ' . $now
                    . ' uncoded site(s); shrink the baseline';
            }
        }
        return $problems;
    }

    /** The baseline text for the current state of $dir: "<relative path> <count>" per file, sorted. */
    public static function generateBaseline(string $dir): string {
        $out = '';
        foreach (self::scanDirectory($dir)['uncoded'] as $file => $sites) {
            $out .= $file . ' ' . count($sites) . "\n";
        }
        return $out;
    }

    /**
     * @return array{uncoded: array<string, string[]>, dynamic: array<string, int[]>}
     *         uncoded site labels ("line N: Class") and dynamic-throw lines, per relative path
     */
    public static function scanDirectory(string $dir): array {
        $dir = rtrim($dir, '/');
        $files = [];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->isFile() && $f->getExtension() === 'php') {
                $files[] = $f->getPathname();
            }
        }
        sort($files);
        $uncoded = [];
        $dynamic = [];
        foreach ($files as $path) {
            $rel = substr($path, strlen($dir) + 1);
            $res = self::scanSource((string)file_get_contents($path));
            if ($res['uncoded'] !== []) {
                $uncoded[$rel] = $res['uncoded'];
            }
            if ($res['dynamic'] !== []) {
                $dynamic[$rel] = $res['dynamic'];
            }
        }
        return ['uncoded' => $uncoded, 'dynamic' => $dynamic];
    }

    /**
     * Scans one PHP source.
     *
     * @return array{uncoded: string[], dynamic: int[]}
     */
    public static function scanSource(string $src): array {
        $toks = array_values(array_filter(
            PhpToken::tokenize($src),
            fn(PhpToken $t) => !$t->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT])
        ));
        $ns = '';
        $imports = [];
        $depth = 0;
        $uncoded = [];
        $dynamic = [];
        $n = count($toks);
        for ($i = 0; $i < $n; $i++) {
            $t = $toks[$i];
            if ($t->text === '{' || $t->id === T_CURLY_OPEN || $t->id === T_DOLLAR_OPEN_CURLY_BRACES) {
                $depth++;
            } else if ($t->text === '}') {
                $depth--;
            } else if ($t->id === T_NAMESPACE && $depth === 0) {
                $ns = $toks[$i + 1]->text ?? '';
            } else if ($t->id === T_USE && $depth === 0) {
                $i = self::readUse($toks, $i, $imports);
            } else if ($t->id === T_NEW) {
                $next = $toks[$i + 1] ?? null;
                if ($next === null) {
                    continue;
                }
                if ($next->id === T_VARIABLE) {
                    if (($toks[$i - 1] ?? null)?->id === T_THROW) {
                        $dynamic[] = $next->line;
                    }
                    continue;
                }
                if (!$next->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
                    continue;
                }
                $class = self::resolve($next->text, $ns, $imports);
                if (!self::isThrowable($class)) {
                    continue;
                }
                $close = self::closingParen($toks, $i + 2);
                $code = null;
                if ($close !== null
                    && ($toks[$close + 1] ?? null)?->id === T_OBJECT_OPERATOR
                    && ($toks[$close + 2] ?? null)?->text === 'withWinterErrorCode'
                    && ($toks[$close + 3] ?? null)?->text === '(') {
                    $code = self::caseAt($toks, $close + 4, $ns, $imports);
                } else {
                    $code = ErrorCodes::defaultOf($class);
                }
                if ($code === null || ErrorCodes::isUnspecific($code)) {
                    $uncoded[] = 'line ' . $next->line . ': ' . $class;
                }
            }
        }
        return ['uncoded' => $uncoded, 'dynamic' => $dynamic];
    }

    /** @param PhpToken[] $toks */
    private static function readUse(array $toks, int $i, array &$imports): int {
        $j = $i + 1;
        if (($toks[$j] ?? null)?->is([T_FUNCTION, T_CONST])) {
            while (isset($toks[$j]) && $toks[$j]->text !== ';') {
                $j++;
            }
            return $j;
        }
        while (isset($toks[$j]) && $toks[$j]->text !== ';') {
            $name = ltrim($toks[$j]->text, '\\');
            $alias = substr($name, (int)strrpos('\\' . $name, '\\'));
            if (($toks[$j + 1] ?? null)?->id === T_AS) {
                $alias = $toks[$j + 2]->text;
                $j += 2;
            }
            $imports[strtolower($alias)] = $name;
            $j++;
            if (($toks[$j] ?? null)?->text === ',') {
                $j++;
            }
        }
        return $j;
    }

    private static function resolve(string $name, string $ns, array $imports): string {
        if ($name[0] === '\\') {
            return substr($name, 1);
        }
        $parts = explode('\\', $name, 2);
        $first = strtolower($parts[0]);
        if (isset($imports[$first])) {
            return $imports[$first] . (isset($parts[1]) ? '\\' . $parts[1] : '');
        }
        return ($ns === '' ? '' : $ns . '\\') . $name;
    }

    private static function isThrowable(string $class): bool {
        try {
            return (class_exists($class) || interface_exists($class)) && is_a($class, Throwable::class, true);
        } catch (Throwable) {
            return false;
        }
    }

    /** @param PhpToken[] $toks */
    private static function closingParen(array $toks, int $j): ?int {
        if (($toks[$j] ?? null)?->text !== '(') {
            return null;
        }
        $depth = 0;
        for ($n = count($toks); $j < $n; $j++) {
            if ($toks[$j]->text === '(') {
                $depth++;
            } else if ($toks[$j]->text === ')' && --$depth === 0) {
                return $j;
            }
        }
        return null;
    }

    /** The ErrorCode named by `Enum::CASE` at $j, or null when it is not a literal case. */
    private static function caseAt(array $toks, int $j, string $ns, array $imports): ?ErrorCode {
        $name = $toks[$j] ?? null;
        if ($name === null || !$name->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])
            || ($toks[$j + 1] ?? null)?->id !== T_DOUBLE_COLON || !isset($toks[$j + 2])) {
            return null;
        }
        $const = self::resolve($name->text, $ns, $imports) . '::' . $toks[$j + 2]->text;
        try {
            $v = defined($const) ? constant($const) : null;
        } catch (Throwable) {
            return null;
        }
        return $v instanceof ErrorCode ? $v : null;
    }

    /** @return array<string, int> */
    private static function readBaseline(string $file): array {
        $out = [];
        if (!is_file($file)) {
            return $out;
        }
        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            [$path, $count] = array_pad(preg_split('/\s+/', $line), 2, '0');
            $out[$path] = (int)$count;
        }
        return $out;
    }

    /**
     * Every Throwable class declared under $dir whose class default is not a
     * specific code (not a CodedException, or a …-0000/WINTER-CORE-0001
     * default), by class name.
     *
     * @return array<class-string, string> class => reason
     */
    public static function uncodedClasses(string $dir): array {
        $out = [];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if (!$f->isFile() || $f->getExtension() !== 'php') {
                continue;
            }
            $src = (string)file_get_contents($f->getPathname());
            if (preg_match('/^namespace\s+([^;]+);/m', $src, $ns) !== 1
                || preg_match_all('/^(?:final\s+|abstract\s+|readonly\s+)*class\s+(\w+)/m', $src, $m) < 1) {
                continue;
            }
            foreach ($m[1] as $short) {
                $class = $ns[1] . '\\' . $short;
                if (!self::isThrowable($class)) {
                    continue;
                }
                if (!is_a($class, CodedException::class, true)) {
                    $out[$class] = 'not a CodedException';
                    continue;
                }
                $code = ErrorCodes::defaultOf($class);
                if ($code === null || ErrorCodes::isUnspecific($code)) {
                    $out[$class] = 'default ' . ($code?->value ?? 'none');
                }
            }
        }
        ksort($out);
        return $out;
    }
}
