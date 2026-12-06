<?php

declare(strict_types=1);

namespace dev\winterframework\reflection;

use dev\winterframework\exception\code\AttrError;
use dev\winterframework\exception\InvalidSyntaxException;
use dev\winterframework\stereotype\aop\RequiresBeanStereoType;
use dev\winterframework\stereotype\RequiresModuleStereoType;
use dev\winterframework\util\log\Wlf4p;
use ReflectionClass;
use Throwable;

/**
 * Boot checks for attributes that would otherwise be ignored silently
 * (2.4+, README P8): a {@see RequiresBeanStereoType} attribute on a non-bean
 * class, and a {@see RequiresModuleStereoType} attribute whose module is not
 * enabled. Attribute names are resolved through the autoloader once per
 * boot; a name that does not resolve (or whose class fails to load) is
 * ignored, as PHP ignores unknown attributes.
 */
final class StereoTypeGuard {
    use Wlf4p;

    /** @var array<string, bool> */
    private static array $requiresBean = [];
    /** @var array<string, string|false> attribute class => module class, false when none */
    private static array $requiredModule = [];

    /** @var array<string, true> */
    private array $enabled = [];
    /** @var array<string, true> */
    private array $allowInert = [];
    /** @var array<string, true> warned once per attribute name */
    private array $warned = [];

    /**
     * @param string[] $enabledModules module classes enabled under `modules:`
     * @param string[] $allowInert `winter.stereotypes.allowInert`
     * @param string|null $profile the boot profile
     */
    public function __construct(array $enabledModules, array $allowInert = [], ?string $profile = null) {
        foreach ($enabledModules as $m) {
            $this->enabled[self::norm($m)] = true;
        }
        $allowInert = array_values(array_filter($allowInert, 'is_string'));
        if ($allowInert !== [] && !self::isRelaxedProfile($profile)) {
            throw new InvalidSyntaxException('winter.stereotypes.allowInert is honoured only in a dev or test boot'
                . ' profile (profile: ' . ($profile ?? 'none') . ')')->withWinterErrorCode(AttrError::ALLOW_INERT_PROFILE);
        }
        foreach ($allowInert as $m) {
            $this->allowInert[self::norm($m)] = true;
        }
    }

    public static function isRelaxedProfile(?string $profile): bool {
        return $profile === 'dev' || $profile === 'test';
    }

    private static function norm(string $class): string {
        return strtolower(ltrim($class, '\\'));
    }

    /** Whether the attribute class is marked {@see RequiresBeanStereoType}. */
    public static function requiresBean(string $attribute): bool {
        if (!isset(self::$requiresBean[$attribute])) {
            try {
                self::$requiresBean[$attribute] = class_exists($attribute)
                    && is_subclass_of($attribute, RequiresBeanStereoType::class);
            } catch (Throwable) {
                self::$requiresBean[$attribute] = false;
            }
        }
        return self::$requiresBean[$attribute];
    }

    /** The module the attribute class needs, or null. */
    public static function requiredModule(string $attribute): ?string {
        if (!isset(self::$requiredModule[$attribute])) {
            $module = false;
            try {
                if (class_exists($attribute) && is_subclass_of($attribute, RequiresModuleStereoType::class)) {
                    $module = (string)$attribute::requiredModule();
                }
            } catch (Throwable) {
                $module = false;
            }
            self::$requiredModule[$attribute] = $module;
        }
        return self::$requiredModule[$attribute] === false ? null : self::$requiredModule[$attribute];
    }

    /**
     * Fails when a method of a class the scanner drops (no scanned class
     * attribute, so never a bean) carries a RequiresBeanStereoType attribute.
     */
    public static function checkDroppedClass(ReflectionClass $ref): void {
        // An abstract base, interface or trait is never a bean itself: a bean
        // that extends or uses it inherits the method with its attribute.
        if ($ref->isAbstract() || $ref->isInterface() || $ref->isTrait()) {
            return;
        }
        foreach ($ref->getMethods() as $method) {
            foreach ($method->getAttributes() as $attr) {
                if (self::requiresBean($attr->getName())) {
                    $short = self::shortName($attr->getName());
                    throw new InvalidSyntaxException('#[' . $short . '] on ' . $ref->getName() . '::'
                        . $method->getName() . '(): ' . $ref->getName() . ' is not a bean (add #[Service] or'
                        . ' #[Component]), so the attribute would never run')
                        ->withWinterErrorCode(AttrError::REQUIRES_BEAN, ['attribute' => $short]);
                }
            }
        }
    }

    /**
     * Fails when a RequiresBeanStereoType attribute sits on a RestController
     * method without a request mapping (the dispatcher drives advice only for
     * request-mapped methods).
     *
     * @param object[] $methAttrs scanned attributes of the method
     */
    public static function checkUnmappedControllerMethod(array $methAttrs, string $where): void {
        foreach ($methAttrs as $attr) {
            if ($attr instanceof RequiresBeanStereoType) {
                $short = self::shortName($attr::class);
                throw new InvalidSyntaxException('#[' . $short . '] on ' . $where . ': on a RestController it'
                    . ' needs a request-mapped method; move it to a Service bean')
                    ->withWinterErrorCode(AttrError::REQUIRES_MAPPING, ['attribute' => $short]);
            }
        }
    }

    /**
     * Fails when the class or one of its methods carries a
     * RequiresModuleStereoType attribute whose module is not enabled (a WARN
     * instead when the module is in allowInert, dev/test profile only).
     */
    public function checkModules(ReflectionClass $ref): void {
        $this->checkAttributes($ref->getAttributes(), $ref->getName());
        foreach ($ref->getMethods() as $method) {
            if ($method->getDeclaringClass()->getName() !== $ref->getName()) {
                continue;
            }
            $this->checkAttributes($method->getAttributes(), $ref->getName() . '::' . $method->getName() . '()');
        }
    }

    /** @param \ReflectionAttribute[] $attrs */
    private function checkAttributes(array $attrs, string $where): void {
        foreach ($attrs as $attr) {
            $name = $attr->getName();
            $module = self::requiredModule($name);
            if ($module === null || isset($this->enabled[self::norm($module)])) {
                continue;
            }
            $short = self::shortName($name);
            if (isset($this->allowInert[self::norm($module)])) {
                if (!isset($this->warned[$name])) {
                    $this->warned[$name] = true;
                    self::logWarning('#[' . $short . '] is inert: module ' . $module . ' is not enabled'
                        . ' (winter.stereotypes.allowInert); first seen on ' . $where);
                }
                continue;
            }
            throw new InvalidSyntaxException('#[' . $short . '] on ' . $where . ' needs module ' . $module
                . ', which is not an enabled entry of modules:')
                ->withWinterErrorCode(AttrError::MODULE_NOT_ENABLED, ['attribute' => $short, 'module' => $module]);
        }
    }

    private static function shortName(string $class): string {
        $pos = strrpos($class, '\\');
        return $pos === false ? $class : substr($class, $pos + 1);
    }
}
