<?php

declare(strict_types=1);

namespace dev\winterframework\core\web\error;

/**
 * A framework error with a problem type (slug) and a detail built from
 * structured data. Implemented by HttpRestException subclasses only; the
 * legacy error body keeps using their status and message.
 */
interface FrameworkProblemSource {
    /** One of the FrameworkProblem slugs. */
    public function getSlug(): string;

    /** The problem detail: fixed text plus code-side names, never request values. */
    public function getProblemDetail(): ?string;

    /** @return array<string, mixed> extension members */
    public function getExtensions(): array;
}
