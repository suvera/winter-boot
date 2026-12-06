<?php
declare(strict_types=1);

namespace dev\winterframework\paxb\ex;

use dev\winterframework\exception\code\CodedException;
use dev\winterframework\exception\code\CodedExceptionTrait;
use dev\winterframework\exception\code\XmlError;

class PaxbException extends \RuntimeException implements CodedException {
    use CodedExceptionTrait;

    protected const DEFAULT_ERROR_CODE = XmlError::BINDING_FAILED;
}