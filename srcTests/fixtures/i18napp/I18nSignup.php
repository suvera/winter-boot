<?php
declare(strict_types=1);

namespace winterBootTests\fixtures\i18napp;

use dev\winterframework\stereotype\JsonProperty;
use dev\winterframework\validation\constraints\Length;
use dev\winterframework\validation\constraints\NotBlank;

class I18nSignup {
    #[JsonProperty] #[NotBlank]
    public string $name = '';

    #[JsonProperty] #[Length(min: 3, max: 8)]
    public string $nick = '';

    #[JsonProperty] #[NotBlank(message: '{app.city.required}')]
    public string $city = '';

    #[JsonProperty] #[NotBlank(message: 'own text')]
    public string $street = '';
}
