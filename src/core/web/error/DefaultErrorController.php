<?php

declare(strict_types=1);

namespace dev\winterframework\core\web\error;

use dev\winterframework\core\context\ApplicationContext;
use dev\winterframework\core\web\ResponseRenderer;
use dev\winterframework\exception\HttpRestException;
use dev\winterframework\stereotype\Autowired;
use dev\winterframework\stereotype\Component;
use dev\winterframework\validation\ConstraintViolationException;
use dev\winterframework\web\http\HttpRequest;
use dev\winterframework\web\http\HttpStatus;
use dev\winterframework\web\http\ResponseEntity;
use dev\winterframework\web\MediaType;
use Throwable;

#[Component]
class DefaultErrorController implements ErrorController {

    #[Autowired]
    private ResponseRenderer $renderer;

    /** 2.4+: null = the process-wide winter.web.error.includeCode. A subclass need not call this. */
    protected ?ErrorBodyConfig $errorBody = null;

    #[Autowired]
    protected ?ApplicationContext $appCtx = null;

    public function __construct(?ErrorBodyConfig $errorBody = null) {
        $this->errorBody = $errorBody;
    }

    /** The config given, else the framework's ErrorBodyConfig bean (a subclass that skipped the constructor). */
    protected function errorBodyConfig(): ?ErrorBodyConfig {
        if ($this->errorBody === null && $this->appCtx?->hasBeanByClass(ErrorBodyConfig::class)) {
            $this->errorBody = $this->appCtx->beanByClass(ErrorBodyConfig::class);
        }
        return $this->errorBody;
    }

    public function handleError(
        HttpRequest $request,
        ResponseEntity $response,
        HttpStatus $status,
        ?Throwable $t = null
    ): void {
        if ($t instanceof HttpRestException) {
            $response->withStatus($t->getStatus());
            $status = $t->getStatus();
            $error = $t->getMessage();
        } else {
            $response->withStatus($status);
            // WB-007: hide unexpected 5xx detail; 4xx keeps framework message.
            $error = ($t !== null && $status->getValue() < 500) ? $t->getMessage() : null;
        }

        $response->withContentType(MediaType::APPLICATION_JSON);

        $body = [
            'timestamp' => gmdate('Y-m-d\TH:i:s\Z'),
            'status' => $status->getValue(),
            'message' => $status->getReasonPhrase(),
            'error' => $error
        ];
        // 2.4+: the field list of a validation failure (paths, codes and
        // templates only, never the rejected values).
        if ($t instanceof ConstraintViolationException) {
            $body['errors'] = $t->getViolations();
            if ($t->isTruncated()) {
                $body['truncated'] = true;
            }
        }
        // 2.4+: the error code, and an incident id on 5xx (doc 15 §6.3).
        $includeCode = ErrorBodyConfig::includeCode($this->errorBodyConfig());
        $localizer = $this->errorBodyConfig()?->localizer;
        $coded = $includeCode || $localizer !== null
            ? ErrorCodeBody::resolve($status->getValue(), $t, $request, $includeCode) : null;
        if ($includeCode) {
            $body['code'] = $coded->code;
            if ($coded->incidentId !== null) {
                $body['incidentId'] = $coded->incidentId;
            }
        }
        // 2.4+ winter.i18n: the error text and field messages in the request's locale,
        // where a bundle has them; "message" (the reason phrase) stays English.
        if ($localizer !== null) {
            $locale = $localizer->localeFor($request, $response);
            $hit = $body['error'] !== null ? $localizer->message($coded, $t, $locale) : null;
            $answered = $hit[1] ?? null;
            if ($hit !== null) {
                $body['error'] = $hit[0];
            }
            if (isset($body['errors'])) {
                [$body['errors'], $fields] = $localizer->violations($body['errors'], $locale);
                $answered ??= $fields;
            }
            ErrorLocalizer::contentLanguage($response, $answered);
        }
        $response->setBody($body);

        $this->renderer->renderAndExit($response, $request);
    }
}
