<?php
declare(strict_types=1);

namespace dev\winterframework\paxb\ex;

use dev\winterframework\exception\code\XmlError;

class NodeBindDoesNotExist extends PaxbException {
    protected const DEFAULT_ERROR_CODE = XmlError::NODE_BIND_MISSING;

}