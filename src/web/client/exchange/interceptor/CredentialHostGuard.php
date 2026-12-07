<?php
declare(strict_types=1);

namespace dev\winterframework\web\client\exchange\interceptor;

use dev\winterframework\util\log\Wlf4p;
use dev\winterframework\web\client\exchange\ClientRequest;
use dev\winterframework\web\client\exchange\HttpClientGroup;

/** Run-time re-check of the credential host rule (defence in depth; boot already checked it). */
trait CredentialHostGuard {
    use Wlf4p;

    /** @var array<string, true> methods already warned about (bounded by declared methods) */
    private array $warned = [];

    private function allowed(ClientRequest $request, string $baseHost, array $trustedHosts): bool {
        $host = $request->host();
        if (($baseHost !== '' && $host === $baseHost) || HttpClientGroup::hostMatches($host, $trustedHosts)) {
            return true;
        }
        $key = $request->target->key();
        if (!isset($this->warned[$key])) {
            $this->warned[$key] = true;
            self::logWarning('HTTP client ' . $request->target->shortKey() . ': credential not sent to host '
                . $host . ' (not the group base host or a trusted host)');
        }
        return false;
    }
}
