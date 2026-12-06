<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\ratelimitapp;

use dev\winterframework\core\web\config\InterceptorRegistry;
use dev\winterframework\core\web\config\WebMvcConfigurer;
use dev\winterframework\stereotype\Configuration;

#[Configuration(name: 'webMvcConfigurer')]
class RateWebConfig implements WebMvcConfigurer {
    public function addInterceptors(InterceptorRegistry $registry): void {
        $registry->addInterceptor(new RateInterceptor(), '.*');
    }
}
