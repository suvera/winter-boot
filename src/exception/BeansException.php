<?php
declare(strict_types=1);

namespace dev\winterframework\exception;

use RuntimeException;
use Throwable;
use dev\winterframework\exception\code\CodedException;
use dev\winterframework\exception\code\CodedExceptionTrait;
use dev\winterframework\exception\code\CoreError;

class BeansException extends RuntimeException implements CodedException {
    use CodedExceptionTrait;

    protected const DEFAULT_ERROR_CODE = CoreError::UNCLASSIFIED;

    public function __construct(string $beanName, int $code = 0, ?Throwable $previous = null) {
        parent::__construct("Could not find/create Bean of type/name $beanName ", $code, $previous);
    }

}