<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\webapp;

use dev\winterframework\stereotype\Autowired;
use dev\winterframework\stereotype\RestController;
use dev\winterframework\stereotype\web\PostMapping;
use dev\winterframework\stereotype\web\RequestBody;
use dev\winterframework\stereotype\web\RequestParam;

#[RestController]
class ValidationController {
    #[Autowired]
    private ValGreeter $greeter;

    #[PostMapping(path: '/val/signup')]
    public function signup(#[RequestBody] ValSignup $req): array {
        return ['username' => $req->username];
    }

    #[PostMapping(path: '/val/greet')]
    public function greet(#[RequestParam] string $name): array {
        return ['name' => $this->greeter->greet($name)];
    }
}
