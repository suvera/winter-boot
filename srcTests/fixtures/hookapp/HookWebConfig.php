<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\hookapp;

use dev\winterframework\core\web\config\InterceptorRegistry;
use dev\winterframework\core\web\config\WebMvcConfigurer;
use dev\winterframework\stereotype\Configuration;
use winterBootTests\Fixtures\Hooks\HookTenantResolver;

#[Configuration(name: 'webMvcConfigurer')]
class HookWebConfig implements WebMvcConfigurer {
    public function addInterceptors(InterceptorRegistry $registry): void {
        $registry->addInterceptor(new OrderLog('api'), '^\/api');
        $registry->addInterceptor(new OrderLog('app'), '.*');
        $registry->addArgumentResolver(new HookTenantResolver());
    }
}
