<?php
declare(strict_types=1);

namespace dev\winterframework\web\version;

/** One `winter.web.apiVersion.deprecations` entry (2.4+). */
final class ApiVersionDeprecation {

    public function __construct(
        public readonly ?\DateTimeImmutable $deprecatedAt,
        public readonly ?\DateTimeImmutable $sunsetAt,
        public readonly ?string $link
    ) {
    }

    /**
     * The response headers (pure): `Deprecation: @<epoch>` (RFC 9745),
     * `Sunset: <IMF-fixdate>` (RFC 8594), `Link: <url>; rel="deprecation"`.
     *
     * @return array<string, string>
     */
    public function headers(): array {
        $h = [];
        if ($this->deprecatedAt !== null) {
            $h['Deprecation'] = '@' . $this->deprecatedAt->getTimestamp();
        }
        if ($this->sunsetAt !== null) {
            $h['Sunset'] = gmdate('D, d M Y H:i:s', $this->sunsetAt->getTimestamp()) . ' GMT';
        }
        if ($this->link !== null) {
            $h['Link'] = '<' . $this->link . '>; rel="deprecation"; type="text/html"';
        }
        return $h;
    }
}
