<?php
declare(strict_types=1);

namespace dev\winterframework\exception\code;

/** Area ATTR: Attribute and stereotype validation at boot. Numbers are never reused or renumbered. */
enum AttrError: string implements ErrorCode {
    use ErrorCodeDefaults;

    case UNCLASSIFIED                     = 'WINTER-ATTR-0000';
    case INVALID_ATTRIBUTE                = 'WINTER-ATTR-0001';
    case INVALID_SYNTAX                   = 'WINTER-ATTR-0002';
    case NOT_ON_CONSTRUCTOR               = 'WINTER-ATTR-0003';
    case NOT_ON_ABSTRACT_METHOD           = 'WINTER-ATTR-0004';
    case NOT_ON_FINAL_METHOD              = 'WINTER-ATTR-0005';
    case NOT_ON_PRIVATE_METHOD            = 'WINTER-ATTR-0006';
    case METHOD_NOT_PUBLIC                = 'WINTER-ATTR-0007';
    case NOT_ON_STATIC_METHOD             = 'WINTER-ATTR-0008';
    case NOT_ON_STATIC_PROPERTY           = 'WINTER-ATTR-0009';
    case RETURN_TYPE_NOT_ALLOWED          = 'WINTER-ATTR-0010';
    case REQUIRED_ARGUMENTS_NOT_ALLOWED   = 'WINTER-ATTR-0011';
    case INVALID_ARGUMENT_COUNT           = 'WINTER-ATTR-0012';
    case CONFLICTING_ATTRIBUTES           = 'WINTER-ATTR-0013';
    case COMPANION_ATTRIBUTE_MISSING      = 'WINTER-ATTR-0014';
    case INVALID_PARAMETER_TYPE           = 'WINTER-ATTR-0015';
    case MUST_IMPLEMENT_INTERFACE         = 'WINTER-ATTR-0016';
    case MUST_EXTEND_CLASS                = 'WINTER-ATTR-0017';
    case MUST_BE_INSTANTIABLE             = 'WINTER-ATTR-0018';
    case TYPE_REQUIRED                    = 'WINTER-ATTR-0019';
    case UNION_TYPE_NOT_ALLOWED           = 'WINTER-ATTR-0020';
    case BUILTIN_TYPE_NOT_ALLOWED         = 'WINTER-ATTR-0021';
    case AUTOWIRE_CLASS_NOT_LOADED        = 'WINTER-ATTR-0022';
    case BEAN_NEEDS_CONFIGURATION         = 'WINTER-ATTR-0023';
    case BEAN_RETURN_TYPE_REQUIRED        = 'WINTER-ATTR-0024';
    case BEAN_LIFECYCLE_METHOD_MISSING    = 'WINTER-ATTR-0025';
    case BEAN_LIFECYCLE_METHOD_NOT_PUBLIC = 'WINTER-ATTR-0026';
    case BUILTIN_TYPE_REQUIRED            = 'WINTER-ATTR-0027';
    case INVALID_VALUE_PLACEHOLDER        = 'WINTER-ATTR-0028';
    case SCALAR_TYPE_REQUIRED             = 'WINTER-ATTR-0029';
    case NEEDS_WINTER_BOOT_APPLICATION    = 'WINTER-ATTR-0030';
    case NEGATIVE_LOCK_TIMING             = 'WINTER-ATTR-0031';
    case UNRECOGNIZED_COLUMN_TYPE         = 'WINTER-ATTR-0032';
    case LIST_CLASS_REQUIRED              = 'WINTER-ATTR-0033';
    /** A RequiresBeanStereoType attribute on a method of a class that is not a bean (2.4+). */
    case REQUIRES_BEAN                    = 'WINTER-ATTR-0090';
    /** A RequiresBeanStereoType attribute on a RestController method without a request mapping (2.4+). */
    case REQUIRES_MAPPING                 = 'WINTER-ATTR-0091';
    /** An attribute whose module is not an enabled entry of modules: (2.4+). */
    case MODULE_NOT_ENABLED               = 'WINTER-ATTR-0092';
    /** winter.stereotypes.allowInert outside a dev or test boot profile (2.4+). */
    case ALLOW_INERT_PROFILE              = 'WINTER-ATTR-0093';

    public function template(): string {
        return match ($this) {
            self::UNCLASSIFIED => 'Unclassified attribute error',
            self::INVALID_ATTRIBUTE => 'Invalid attribute declaration',
            self::INVALID_SYNTAX => 'Invalid syntax',
            self::NOT_ON_CONSTRUCTOR => 'The attribute is not allowed on a constructor or destructor',
            self::NOT_ON_ABSTRACT_METHOD => 'The attribute is not allowed on an abstract method',
            self::NOT_ON_FINAL_METHOD => 'The attribute is not allowed on a final method',
            self::NOT_ON_PRIVATE_METHOD => 'The attribute is not allowed on a private method',
            self::METHOD_NOT_PUBLIC => 'The attribute needs a public method',
            self::NOT_ON_STATIC_METHOD => 'The attribute is not allowed on a static method',
            self::NOT_ON_STATIC_PROPERTY => 'The attribute is not allowed on a static property',
            self::RETURN_TYPE_NOT_ALLOWED => 'The attributed method cannot declare a return type',
            self::REQUIRED_ARGUMENTS_NOT_ALLOWED => 'The attributed method must not have required arguments',
            self::INVALID_ARGUMENT_COUNT => 'The attributed method has an invalid number of arguments',
            self::CONFLICTING_ATTRIBUTES => 'The attribute cannot be combined with the other attributes present',
            self::COMPANION_ATTRIBUTE_MISSING => 'The attribute needs one of its companion attributes',
            self::INVALID_PARAMETER_TYPE => 'The attributed parameter or property has an invalid type',
            self::MUST_IMPLEMENT_INTERFACE => 'The class must implement the required interface',
            self::MUST_EXTEND_CLASS => 'The class must extend the required class',
            self::MUST_BE_INSTANTIABLE => 'The class must be instantiable',
            self::TYPE_REQUIRED => 'The property or parameter must declare a type',
            self::UNION_TYPE_NOT_ALLOWED => 'Union types are not allowed here',
            self::BUILTIN_TYPE_NOT_ALLOWED => 'Built-in types cannot be autowired',
            self::AUTOWIRE_CLASS_NOT_LOADED => 'The autowired class could not be loaded',
            self::BEAN_NEEDS_CONFIGURATION => 'A #[Bean] method needs its class annotated with #[Configuration]',
            self::BEAN_RETURN_TYPE_REQUIRED => 'A #[Bean] method must declare a class return type',
            self::BEAN_LIFECYCLE_METHOD_MISSING => 'The #[Bean] lifecycle method does not exist',
            self::BEAN_LIFECYCLE_METHOD_NOT_PUBLIC => 'The #[Bean] lifecycle method is not public',
            self::BUILTIN_TYPE_REQUIRED => 'The property must have a built-in type',
            self::INVALID_VALUE_PLACEHOLDER => 'A #[Value] name must be a property placeholder',
            self::SCALAR_TYPE_REQUIRED => 'The parameter must have a scalar type',
            self::NEEDS_WINTER_BOOT_APPLICATION => 'The attribute needs the class annotated with #[WinterBootApplication]',
            self::NEGATIVE_LOCK_TIMING => '#[Lockable] waitMilliSecs and ttlSeconds must not be negative',
            self::UNRECOGNIZED_COLUMN_TYPE => 'The column has an unrecognized data type',
            self::LIST_CLASS_REQUIRED => '#[XmlElement] with list=true needs listClass',
            self::REQUIRES_BEAN => '#[{attribute}] needs a bean',
            self::REQUIRES_MAPPING => '#[{attribute}] needs a request-mapped method',
            self::MODULE_NOT_ENABLED => '#[{attribute}] needs module {module}',
            self::ALLOW_INERT_PROFILE => 'winter.stereotypes.allowInert is honoured only in a dev or test profile',
        };
    }
}
