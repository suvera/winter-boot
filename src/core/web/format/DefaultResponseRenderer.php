<?php

/** @noinspection PhpUnusedParameterInspection */

declare(strict_types=1);

namespace dev\winterframework\core\web\format;

use ArrayObject;
use dev\winterframework\core\System;
use dev\winterframework\core\web\ResponseRenderer;
use dev\winterframework\io\stream\HttpOutputStream;
use dev\winterframework\util\log\Wlf4p;
use dev\winterframework\web\http\HttpRequest;
use dev\winterframework\web\http\HttpStatus;
use dev\winterframework\web\http\ResponseEntity;
use dev\winterframework\web\MediaType;
use dev\winterframework\web\view\View;
use JsonSerializable;
use SplFileInfo;

class DefaultResponseRenderer extends AbstractResponseRenderer implements ResponseRenderer {
    use Wlf4p;

    /**
     * @param bool $prettyPrintJson winter.web.json.prettyPrint; false (the
     *      default) emits compact JSON, true indents it.
     */
    public function __construct(
        private bool $prettyPrintJson = false,
        /** 2.4+ winter.web.error.includeCode: an encoding failure answers a coded JSON error body. */
        private bool $includeCode = true,
    ) {
    }

    /**
     * 2.4+: the body for a response that could not be encoded as JSON. With
     * codes on, the legacy JSON error body (error null, WINTER-WEB-0500 and
     * an incident id); the encoder's message goes to the log only. With
     * codes off, the pre-2.4 text.
     */
    private function encodingFailure(): string {
        $reason = json_last_error_msg();
        if (!$this->includeCode) {
            self::logError('JSON Encoding error: ' . $reason);
            return 'JSON Encoding error: ' . $reason;
        }
        $incident = \dev\winterframework\core\web\error\ErrorCodeBody::incidentId(null);
        self::logError('[' . \dev\winterframework\exception\code\WebError::RESPONSE_ENCODING->value . '] incident='
            . $incident . ' response body could not be encoded: ' . $reason);
        return (string)json_encode([
            'timestamp' => gmdate('Y-m-d\TH:i:s\Z'),
            'status' => 500,
            'message' => HttpStatus::$INTERNAL_SERVER_ERROR->getReasonPhrase(),
            'error' => null,
            'code' => \dev\winterframework\exception\code\WebError::INTERNAL->value,
            'incidentId' => $incident,
        ]);
    }

    public function renderAndExit(ResponseEntity $entity, HttpRequest $request): void {
        $this->render($entity, $request);

        if ($request->exitsAfterResponse()) {
            System::exit();
        }
    }

    public function render(ResponseEntity $entity, HttpRequest $request): void {
        $stream = $entity->getOutputStream();

        $this->checkResponseContentType($entity, $stream);

        $this->renderHeaders($entity, $stream);

        $this->renderBody($entity, $stream);

        $stream->close();
    }

    protected function checkResponseContentType(ResponseEntity $entity, HttpOutputStream $stream): void {
        if (!empty($entity->getHeaders()->getContentType())) {
            return;
        }

        $this->processResponse($entity, true, $stream);
    }

    protected function processResponse(
        ResponseEntity $entity,
        bool $checkOnly,
        HttpOutputStream $stream
    ): void {

        $body = $entity->getBody();
        $prettyPrint = $this->prettyPrintJson ? JSON_PRETTY_PRINT : 0;

        if ($body instanceof View) {
            if ($checkOnly) {
                $entity->withContentType(MediaType::TEXT_HTML);
            } else {
                $body->render($stream);
            }
        } else if (is_scalar($body)) {
            if ($checkOnly) {
                $entity->withContentType(MediaType::TEXT_PLAIN);
            } else {
                $stream->write($body);
            }
        } else if ($body instanceof JsonSerializable) {
            $json = json_encode($body->jsonSerialize(), $prettyPrint);
            if ($checkOnly) {
                $entity->withContentType(MediaType::APPLICATION_JSON);
                if ($json === false) {
                    $entity->withStatus(HttpStatus::$INTERNAL_SERVER_ERROR);
                    $entity->setBody($this->encodingFailure());
                } else {
                    $entity->setBody($json);
                }
            } else {
                if ($json === false) {
                    $json = $this->encodingFailure();
                }
                $stream->write($json);
            }
        } else if (
            is_array($body)
            || $body instanceof ArrayObject
        ) {
            $json = json_encode($body, $prettyPrint);
            if ($checkOnly) {
                $entity->withContentType(MediaType::APPLICATION_JSON);
                if ($json === false) {
                    $entity->withStatus(HttpStatus::$INTERNAL_SERVER_ERROR);
                    $entity->setBody($this->encodingFailure());
                } else {
                    $entity->setBody($json);
                }
            } else {
                if ($json === false) {
                    $json = $this->encodingFailure();
                }
                $stream->write($json);
            }
        } else if ($body instanceof SplFileInfo) {
            if ($checkOnly) {
                $entity->withContentLength($body->getSize());
                $entity->withContentType(mime_content_type($body->getRealPath()));
                $entity->getHeaders()->setIfNot(
                    'Content-Disposition',
                    'attachment; filename="' . self::sanitizeDownloadFileName($body->getFileName()) . '"'
                );
            } else {
                $handle = fopen($body->getRealPath(), 'rb');
                if (false === $handle) {
                    self::logError('Could not read file ' . $body->getRealPath());
                } else {
                    while (!feof($handle)) {
                        $stream->write(fread($handle, 8192));
                    }
                    fclose($handle);
                }
            }
        } else {
            if ($checkOnly) {
                $entity->withContentType(MediaType::TEXT_PLAIN);
            } else if (isset($body)) {
                $stream->write($body);
            }
        }
    }

    /**
     * Strips directories, CR/LF, quotes and backslashes from a download
     * file name so it cannot break out of the Content-Disposition header
     * or inject response headers. Falls back to "download" when empty.
     */
    protected static function sanitizeDownloadFileName(string $fileName): string {
        $fileName = basename(str_replace('\\', '/', $fileName));
        $fileName = (string)preg_replace('/[\x00-\x1F\x7F"\\\\]+/', '', $fileName);
        $fileName = trim($fileName, '.');
        return $fileName !== '' ? $fileName : 'download';
    }

    protected function renderBody(ResponseEntity $entity, HttpOutputStream $stream): void {
        $this->processResponse($entity, false, $stream);
        $stream->flush();
    }
}
