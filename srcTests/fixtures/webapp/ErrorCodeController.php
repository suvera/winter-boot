<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\webapp;

use dev\winterframework\exception\code\ErrorCodeCatalog;
use dev\winterframework\stereotype\Autowired;
use dev\winterframework\stereotype\RestController;
use dev\winterframework\stereotype\web\GetMapping;

#[RestController]
class ErrorCodeController {
    #[Autowired]
    private ErrorCodeCatalog $catalog;

    #[GetMapping(path: '/ec/catalog')]
    public function catalog(): array {
        return [
            'frozen' => $this->catalog->isFrozen(),
            'app' => $this->catalog->has('WBFIX-ORDER-0001'),
            'core' => $this->catalog->has('WINTER-WEB-0001'),
        ];
    }
}
