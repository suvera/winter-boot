<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\webapp;

use dev\winterframework\stereotype\JsonProperty;
use dev\winterframework\validation\constraints\NotBlank;

class ValSignup {
    #[JsonProperty] #[NotBlank] #[SlowAvailable]
    public ?string $username = null;
}
