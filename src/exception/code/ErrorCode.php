<?php
declare(strict_types=1);

namespace dev\winterframework\exception\code;

/**
 * A stable error code (2.4+). Only backed enums can implement it (it extends
 * \BackedEnum), so the set of codes is closed and bounded: safe as a metric
 * label. ->value is the code string, e.g. "WINTER-WEB-0001".
 *
 * Framework codes are WINTER-<AREA>-<NNNN>; application codes use any other
 * prefix (e.g. SHOP-ORDER-0001), never WINTER- or WB-.
 */
interface ErrorCode extends \BackedEnum {

    /**
     * English client-facing template with {name} placeholders. Never contains
     * request values except through declared args.
     */
    public function template(): string;

    /** English problem title, or null for the HTTP reason phrase. */
    public function title(): ?string;

    /**
     * True when this code is a deliberate, public outcome clients may act on
     * even as a 5xx (e.g. the 503 concurrency limit). Only codes whose
     * template is generic and names no internals may return true.
     */
    public function isClientVisible(): bool;
}
