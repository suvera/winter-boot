<?php
declare(strict_types=1);

namespace dev\winterframework\stereotype\validation;

use Attribute;
use dev\winterframework\reflection\ref\RefMethod;
use dev\winterframework\reflection\support\StereoTypeValidations;
use dev\winterframework\stereotype\aop\OrderedAopStereoType;
use dev\winterframework\stereotype\aop\WinterAspect;
use dev\winterframework\stereotype\RestController;
use dev\winterframework\type\TypeAssert;
use dev\winterframework\util\log\Wlf4p;
use dev\winterframework\validation\meta\ConstraintMetadataRegistry;
use dev\winterframework\validation\meta\ParameterConstraints;
use dev\winterframework\validation\ValidatedAspect;

/**
 * Validates the arguments of a service or component method against its
 * parameter constraints and #[Valid] cascades, before the body runs (2.4+).
 *
 * Begins at order -100: after security aspects (lower orders) and before
 * #[Transactional], #[Lockable], #[Cacheable] and plain guards (order 0),
 * so a violation never opens a transaction or takes a lock.
 */
#[Attribute(Attribute::TARGET_METHOD)]
final class Validated implements OrderedAopStereoType {
    use StereoTypeValidations;
    use Wlf4p;

    const ORDER = -100;

    private ?WinterAspect $aspect = null;

    /** @var ParameterConstraints[] */
    private array $parameters = [];
    private bool $noop = false;
    private string $methodLabel = '';
    private ?RefMethod $method = null;

    /**
     * @param string[] $groups groups to check; [] = Groups::DEFAULT
     * @param bool $clientError false (default): a violation throws
     *        MethodConstraintViolationException (500, internal contract breach).
     *        true: it throws ConstraintViolationException (400), for services
     *        that are the input boundary (e.g. #[McpTool] service methods).
     */
    public function __construct(public array $groups = [], public bool $clientError = false) {
    }

    public function isPerInstance(): bool {
        return false;
    }

    public function getOrder(): int {
        return self::ORDER;
    }

    public function getAspect(): WinterAspect {
        if ($this->aspect === null) {
            $this->aspect = new ValidatedAspect();
        }
        return $this->aspect;
    }

    public function init(object $ref): void {
        /** @var RefMethod $ref */
        TypeAssert::typeOf($ref, RefMethod::class);
        $this->method = $ref;
        $this->methodLabel = $ref->getDeclaringClass()->getName() . '::' . $ref->getShortName();

        if ($ref->getDeclaringClass()->getAttributes(RestController::class) !== []) {
            self::logWarning('#[Validated] on ' . $this->methodLabel . '() is redundant: request-mapped'
                . ' controller methods are validated by the dispatcher. It does nothing here.');
            $this->noop = true;
            return;
        }

        $this->validateAopMethod($ref, 'Validated');

        foreach ($ref->getParameters() as $param) {
            $meta = ConstraintMetadataRegistry::forParameter($param, $param->getName(), 'param');
            if ($meta !== null) {
                $this->parameters[] = $meta;
                $type = $param->getType();
                if ($meta->cascade && $type instanceof \ReflectionNamedType && !$type->isBuiltin()) {
                    ConstraintMetadataRegistry::prebuild($type->getName());
                }
            }
        }
        if ($this->parameters === []) {
            self::logWarning('#[Validated] on ' . $this->methodLabel
                . '() has no constrained parameter: nothing to validate.');
            $this->noop = true;
        }
    }

    public function isNoop(): bool {
        return $this->noop;
    }

    /** @return ParameterConstraints[] */
    public function getParameters(): array {
        return $this->parameters;
    }

    /** "Class::method" of the annotated method. */
    public function getMethodLabel(): string {
        return $this->methodLabel;
    }

    public function getMethod(): ?RefMethod {
        return $this->method;
    }
}
