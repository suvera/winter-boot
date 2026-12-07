<?php
declare(strict_types=1);

namespace winterBootTests\fixtures\i18napp;

use dev\winterframework\exception\HttpRestException;
use dev\winterframework\i18n\LocaleContext;
use dev\winterframework\stereotype\Autowired;
use dev\winterframework\stereotype\RestController;
use dev\winterframework\stereotype\web\GetMapping;
use dev\winterframework\stereotype\web\PostMapping;
use dev\winterframework\stereotype\web\RequestBody;
use dev\winterframework\stereotype\web\RequestParam;
use dev\winterframework\web\http\HttpStatus;

#[RestController]
class I18nController {
    #[Autowired]
    private LocaleContext $locales;

    #[GetMapping(path: '/i18n/q')]
    public function q(#[RequestParam] int $n): array {
        return ['n' => $n];
    }

    #[GetMapping(path: '/i18n/locale')]
    public function locale(): array {
        return ['locale' => $this->locales->current()->toTag()];
    }

    #[GetMapping(path: '/i18n/conflict')]
    public function conflict(): array {
        throw new HttpRestException(HttpStatus::$CONFLICT, 'Already there');
    }

    #[GetMapping(path: '/i18n/authored')]
    public function authored(): array {
        throw new \dev\winterframework\web\problem\ErrorResponseException(
            new \dev\winterframework\web\problem\ProblemDetail(409, title: 'Insufficient funds', detail: 'Balance too low',
                properties: ['code' => 'WINTER-WEB-0010']));
    }

    #[PostMapping(path: '/i18n/signup')]
    public function signup(#[RequestBody] I18nSignup $s): array {
        return ['ok' => true];
    }
}
