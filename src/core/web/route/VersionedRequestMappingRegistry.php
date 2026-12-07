<?php
declare(strict_types=1);

namespace dev\winterframework\core\web\route;

use dev\winterframework\core\web\MatchedRequestMapping;
use dev\winterframework\web\version\ApiVersion;
use dev\winterframework\web\version\ApiVersioning;

/**
 * A route registry that matches API versions (2.4+). A sub-interface, so
 * custom RequestMappingRegistry implementations keep compiling; the
 * dispatcher versions requests only through this one.
 */
interface VersionedRequestMappingRegistry extends RequestMappingRegistry {

    /** `winter.web.apiVersion.*`, or null when versioning is off. */
    public function getApiVersioning(): ?ApiVersioning;

    /** Does any route matching path + method declare a version? */
    public function hasVersionedCandidate(string $path, string $method): bool;

    /**
     * The best mapping for the version (fixed, then highest baseline, then
     * neutral unless $versionedOnly), or why there is none.
     */
    public function findVersioned(string $path, string $method, ?ApiVersion $version, bool $versionedOnly = false): VersionedMatch;

    /** Exactly the mapping with this id on the path (MCP REST tools); null when it is not there. */
    public function findMappingById(string $path, string $method, string $mappingId): ?MatchedRequestMapping;
}
