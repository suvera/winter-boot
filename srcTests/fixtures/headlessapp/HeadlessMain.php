<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\headlessapp;

use dev\winterframework\core\app\WinterHeadlessWebApplication;

/** What a tool does: boot headless, read the context, end normally. */
final class HeadlessMain {
    public static function main(string $app): array {
        $boot = new WinterHeadlessWebApplication();
        $boot->run($app);
        $ctx = $boot->getApplicationContext();
        return [
            'eagerBuilt' => EagerProbe::$built,
            'ready' => ReadyProbe::$ran,
            'throwingInit' => ThrowingModule::$initialised,
            'safeBegun' => SafeModule::$begun,
            'route' => $boot->getWebContext()->getRequestMappingRegistry()->find('/limited', 'GET') !== null,
            'probeAfterLookup' => $ctx->beanByClass(EagerProbe::class) instanceof EagerProbe ? EagerProbe::$built : -1,
        ];
    }
}
