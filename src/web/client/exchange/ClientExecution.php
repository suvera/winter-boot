<?php
declare(strict_types=1);

namespace dev\winterframework\web\client\exchange;

/** The rest of the interceptor chain. */
interface ClientExecution {
    /**
     * Sends the request (or calls the next interceptor). Re-callable: a retry
     * runs the whole chain again. A streamed call cannot be re-executed once
     * an item was delivered.
     */
    public function execute(ClientRequest $request): ClientResponse;
}
