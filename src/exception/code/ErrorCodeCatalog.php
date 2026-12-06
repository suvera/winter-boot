<?php
declare(strict_types=1);

namespace dev\winterframework\exception\code;

use dev\winterframework\exception\builtin\WinterLogicException;
use dev\winterframework\exception\ModuleException;

/**
 * Boot-time registry of every error code (2.4+). Core enums are registered
 * when the catalog is created, module enums from their module's init(), and
 * application enums (marked #[ErrorCodes]) by ErrorCatalogBootstrap, which
 * then freezes the catalog before the server starts, so workers inherit a
 * read-only catalog. Codes work without registration; registration adds the
 * cross-repository duplicate check at boot.
 */
final class ErrorCodeCatalog {
    /** @var array<string, ErrorCode> code => case */
    private array $codes = [];
    /** @var array<class-string, true> */
    private array $enums = [];
    private bool $frozen = false;

    public function __construct() {
        foreach (ErrorArea::CORE_ENUMS as $enum => $area) {
            $this->register($enum, [$area]);
        }
    }

    /**
     * Registers every case of an ErrorCode enum. Each value must be a
     * framework code (WINTER-AREA-NNNN, area reserved) or an application code
     * whose area is not a framework area; its area must be one of $areas; it
     * must not be registered already nor look like an audit id (WB-...).
     *
     * @param class-string<ErrorCode> $enum
     * @param string[] $areas
     * @throws ModuleException naming the enum and the code
     */
    public function register(string $enum, array $areas): void {
        if ($this->frozen) {
            throw new WinterLogicException('ErrorCodeCatalog is frozen; register error codes during boot')
                ->withWinterErrorCode(CoreError::CATALOG_FROZEN);
        }
        if (!enum_exists($enum) || !is_a($enum, ErrorCode::class, true)) {
            throw new ModuleException('Error code enum ' . $enum . ' is not an enum implementing ErrorCode')
                ->withWinterErrorCode(CoreError::INVALID_ERROR_CODES);
        }
        if (isset($this->enums[$enum])) {
            return;
        }
        $new = [];
        foreach ($enum::cases() as $case) {
            $code = (string)$case->value;
            $problem = self::problemOf($code, $areas);
            if ($problem === null && (isset($this->codes[$code]) || isset($new[$code]))) {
                $problem = 'is already registered';
            }
            if ($problem !== null) {
                throw new ModuleException('Error code ' . $code . ' of ' . $enum . ' ' . $problem)
                    ->withWinterErrorCode(CoreError::INVALID_ERROR_CODES);
            }
            $new[$code] = $case;
        }
        $this->codes += $new;
        $this->enums[$enum] = true;
    }

    /** Why a code may not be registered for these areas, or null when it may. */
    public static function problemOf(string $code, array $areas): ?string {
        if (preg_match(ErrorArea::AUDIT_ID, $code) === 1) {
            return 'looks like an audit id (WB-...)';
        }
        $area = ErrorCodes::areaOf($code);
        if (ErrorCodes::isFrameworkCode($code)) {
            if (!isset(ErrorArea::RESERVED[$area])) {
                return 'uses the unknown framework area ' . $area;
            }
        } else if (!ErrorCodes::isAppCode($code)) {
            return 'does not match WINTER-<AREA>-<NNNN> nor the application format (e.g. SHOP-ORDER-0001)';
        } else if (isset(ErrorArea::RESERVED[$area])) {
            return 'uses the framework area ' . $area;
        }
        if (!in_array($area, $areas, true)) {
            return 'is outside the areas ' . implode(', ', $areas);
        }
        return null;
    }

    public function freeze(): void {
        $this->frozen = true;
    }

    public function isFrozen(): bool {
        return $this->frozen;
    }

    public function has(string $code): bool {
        return isset($this->codes[$code]);
    }

    public function get(string $code): ?ErrorCode {
        return $this->codes[$code] ?? null;
    }

    /** @return array<string, ErrorCode> code => case, in registration order */
    public function all(): array {
        return $this->codes;
    }

    /** @return class-string<ErrorCode>[] */
    public function enums(): array {
        return array_keys($this->enums);
    }
}
