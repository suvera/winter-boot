<?php
declare(strict_types=1);

namespace dev\winterframework\exception\code;

/** Area CORE: Application context, beans, boot and modules. Numbers are never reused or renumbered. */
enum CoreError: string implements ErrorCode {
    use ErrorCodeDefaults;

    case UNCLASSIFIED                      = 'WINTER-CORE-0000';
    case FOREIGN                           = 'WINTER-CORE-0001';
    case INVALID_ERROR_CODES               = 'WINTER-CORE-0002';
    case CATALOG_FROZEN                    = 'WINTER-CORE-0003';
    case BEANS_ERROR                       = 'WINTER-CORE-0004';
    case BEAN_DEPENDENCY                   = 'WINTER-CORE-0005';
    case CLASS_NOT_FOUND                   = 'WINTER-CORE-0006';
    case ILLEGAL_STATE                     = 'WINTER-CORE-0007';
    case MISSING_EXTENSION                 = 'WINTER-CORE-0008';
    case MODULE_ERROR                      = 'WINTER-CORE-0009';
    case NO_UNIQUE_BEAN                    = 'WINTER-CORE-0010';
    case NOT_WINTER_APPLICATION            = 'WINTER-CORE-0011';
    case NULL_VALUE                        = 'WINTER-CORE-0012';
    case DUPLICATE_BEAN_NAME               = 'WINTER-CORE-0013';
    case POST_CONSTRUCT_FAILED             = 'WINTER-CORE-0014';
    case INSTANTIATION_FAILED              = 'WINTER-CORE-0015';
    case METHOD_CALL_FAILED                = 'WINTER-CORE-0016';
    case INTERSECTION_TYPE_NOT_AUTOWIRABLE = 'WINTER-CORE-0017';
    case CLASS_NOT_INSTANTIABLE            = 'WINTER-CORE-0018';
    case UNTYPED_PARAMETER                 = 'WINTER-CORE-0019';
    case PARAMETER_NOT_AUTOWIRABLE         = 'WINTER-CORE-0020';
    case REFLECTION_CLASS_NOT_FOUND        = 'WINTER-CORE-0021';
    case REFLECTION_METHOD_NOT_FOUND       = 'WINTER-CORE-0022';
    case REFLECTION_PARAMETER_NOT_FOUND    = 'WINTER-CORE-0023';
    case REFLECTION_PROPERTY_NOT_FOUND     = 'WINTER-CORE-0024';
    case CONTEXT_BUILD_IN_PROGRESS         = 'WINTER-CORE-0025';
    /** #[WinterBootApplication] lacks configDirectory or scanNamespaces (2.4+). */
    case BOOT_APP_INCOMPLETE               = 'WINTER-CORE-0090';

    public function template(): string {
        return match ($this) {
            self::UNCLASSIFIED => 'Unclassified core error',
            self::FOREIGN => 'Unexpected error',
            self::INVALID_ERROR_CODES => 'Invalid error code declaration',
            self::CATALOG_FROZEN => 'Error codes can only be registered during boot',
            self::BEANS_ERROR => 'Bean creation or lookup failed',
            self::BEAN_DEPENDENCY => 'A bean dependency could not be resolved',
            self::CLASS_NOT_FOUND => 'Class not found',
            self::ILLEGAL_STATE => 'Illegal state',
            self::MISSING_EXTENSION => 'A required PHP extension is missing',
            self::MODULE_ERROR => 'Module initialization failed',
            self::NO_UNIQUE_BEAN => 'More than one bean matches',
            self::NOT_WINTER_APPLICATION => 'The class is not a Winter application',
            self::NULL_VALUE => 'A required value is null',
            self::DUPLICATE_BEAN_NAME => 'Duplicate bean name',
            self::POST_CONSTRUCT_FAILED => 'A #[PostConstruct] method failed',
            self::INSTANTIATION_FAILED => 'Could not instantiate the bean class',
            self::METHOD_CALL_FAILED => 'Could not call the bean method',
            self::INTERSECTION_TYPE_NOT_AUTOWIRABLE => 'Intersection-typed parameters cannot be autowired',
            self::CLASS_NOT_INSTANTIABLE => 'The class is not instantiable',
            self::UNTYPED_PARAMETER => 'A bean method parameter has no type',
            self::PARAMETER_NOT_AUTOWIRABLE => 'A built-in parameter without a default value cannot be autowired',
            self::REFLECTION_CLASS_NOT_FOUND => 'Could not load the class',
            self::REFLECTION_METHOD_NOT_FOUND => 'Could not find the class method',
            self::REFLECTION_PARAMETER_NOT_FOUND => 'Could not find the method parameter',
            self::REFLECTION_PROPERTY_NOT_FOUND => 'Could not find the class property',
            self::CONTEXT_BUILD_IN_PROGRESS => 'The application context build is already in progress',
            self::BOOT_APP_INCOMPLETE => '#[WinterBootApplication] {name} is empty',
        };
    }
}
