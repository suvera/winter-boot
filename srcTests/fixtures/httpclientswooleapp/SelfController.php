<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\httpclientswooleapp;

use dev\winterframework\stereotype\Autowired;
use dev\winterframework\stereotype\RestController;
use dev\winterframework\stereotype\web\GetMapping;
use dev\winterframework\stereotype\web\RequestParam;
use Swoole\Coroutine;
use Swoole\Coroutine\WaitGroup;

#[RestController]
class SelfController {
    #[Autowired]
    private SelfClient $client;

    #[GetMapping(path: '/hcs/slow')]
    public function slow(): array {
        Coroutine::sleep(0.3);
        return ['pid' => getmypid()];
    }

    /** $n concurrent client calls from this request. */
    #[GetMapping(path: '/hcs/fan')]
    public function fan(#[RequestParam] int $n = 20): array {
        $start = microtime(true);
        $wg = new WaitGroup();
        $ok = 0;
        $errors = [];
        for ($i = 0; $i < $n; $i++) {
            $wg->add();
            Coroutine::create(function () use ($wg, &$ok, &$errors): void {
                try {
                    $this->client->slow();
                    $ok++;
                } catch (\Throwable $e) {
                    $errors[] = $e::class . ': ' . $e->getMessage();
                } finally {
                    $wg->done();
                }
            });
        }
        $wg->wait(30);
        return ['ok' => $ok, 'elapsed' => microtime(true) - $start, 'errors' => array_slice($errors, 0, 3),
            'pid' => getmypid()];
    }
}
