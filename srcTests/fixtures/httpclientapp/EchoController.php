<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\httpclientapp;

use dev\winterframework\core\context\ApplicationContext;
use dev\winterframework\stereotype\Autowired;
use dev\winterframework\stereotype\RestController;
use dev\winterframework\stereotype\web\GetMapping;
use dev\winterframework\web\client\RestTemplate;

#[RestController]
class EchoController {
    #[Autowired]
    private EchoClient $echo;
    #[Autowired]
    private ApplicationContext $ctx;

    #[GetMapping(path: '/hc/item')]
    public function item(): array {
        return $this->echo->item(7);
    }

    #[GetMapping(path: '/hc/shared')]
    public function shared(): array {
        $viaGroup = $this->ctx->beanByName('sharedEcho')->get();
        $direct = $this->ctx->beanByName('sharedClient')->getForObject('http://shared.test/direct');
        $default = $this->ctx->beanByClass(RestTemplate::class);
        return [
            'group' => $viaGroup['headers'],
            'direct' => $direct['headers'],
            'sharedCustomizers' => count($this->ctx->beanByName('sharedClient')->getRequestCustomizers()),
            'defaultCustomizers' => count($default->getRequestCustomizers()),
            'byName' => $this->ctx->beanByName('echoClient') === $this->echo,
            'configured' => ClientConfigurer::$calls,
        ];
    }
}
