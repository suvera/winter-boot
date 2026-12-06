<?php

declare(strict_types=1);

namespace dev\winterframework\core\web\error;

/** Why request binding failed; problem details build their detail from it, never from message text. */
enum BindingErrorKind: string {
    case ParamMissing = 'param_missing';
    case ParamInvalid = 'param_invalid';
    case BodyInvalidJson = 'body_invalid_json';
    case BodyBinding = 'body_binding';
    case MissingParameter = 'missing_parameter';
}
