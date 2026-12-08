<?php

declare(strict_types=1);

namespace dev\winterframework\core\context;

use dev\winterframework\actuator\stereotype\HealthInformer;
use dev\winterframework\actuator\stereotype\InfoInformer;
use dev\winterframework\coroutine\CoroutineScopeProviders;
use dev\winterframework\exception\BeansDependencyException;
use dev\winterframework\exception\BeansException;
use dev\winterframework\exception\ClassNotFoundException;
use dev\winterframework\exception\NoUniqueBeanDefinitionException;
use dev\winterframework\exception\WinterException;
use dev\winterframework\core\aop\NativeAopDriver;
use dev\winterframework\reflection\ClassResource;
use dev\winterframework\reflection\MethodResource;
use dev\winterframework\reflection\ref\RefKlass;
use dev\winterframework\reflection\ref\RefMethod;
use dev\winterframework\reflection\ReflectionUtil;
use dev\winterframework\stereotype\aop\AopStereoType;
use dev\winterframework\stereotype\Autowired;
use dev\winterframework\stereotype\Bean;
use dev\winterframework\stereotype\Component;
use dev\winterframework\stereotype\Configuration;
use dev\winterframework\stereotype\Module;
use dev\winterframework\stereotype\PostConstruct;
use dev\winterframework\stereotype\Qualifier;
use dev\winterframework\stereotype\RestController;
use dev\winterframework\stereotype\web\WebSocketController;
use dev\winterframework\stereotype\Service;
use dev\winterframework\stereotype\test\TestBean;
use dev\winterframework\stereotype\test\WinterBootTest;
use dev\winterframework\exception\code\TestError;
use dev\winterframework\stereotype\Value;
use dev\winterframework\stereotype\web\RequestMapping;
use dev\winterframework\stereotype\WinterBootApplication;
use ReflectionIntersectionType;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionObject;
use ReflectionParameter;
use ReflectionUnionType;
use Swoole\Coroutine;
use Throwable;
use TypeError;
use dev\winterframework\exception\code\CoreError;
use dev\winterframework\exception\builtin\WinterTypeError;

final class WinterBeanProviderContext implements BeanProviderContext {
    /**
     * @var BeanProvider[]
     */
    protected array $beanNameFactory = [];

    /**
     * @var BeanProvider[][]
     */
    protected array $beanClassFactory = [];
    /** @var array<int, BeanProvider> providers replaced by test doubles (kept so ids stay unique) */
    private array $replacedProviders = [];

    /**
     * Scope key => beans that scope is resolving (cycle detection is per
     * coroutine: concurrent requests must not see each other's chains).
     *
     * @var array<string, BeanProvider[]>
     */
    private array $beanResolutionOrder = [];

    /**
     * Bean id => scope key of the coroutine building it. Building a bean can
     * yield (a DataSource opens a connection), so a concurrent request that
     * needs the same bean waits for it instead of seeing a false cycle.
     *
     * @var array<string, string>
     */
    private array $beanBuilders = [];

    /** @var array<string, string> scope key => bean id it is waiting for */
    private array $beanWaiters = [];

    private const BEAN_WAIT_SECS = 30;

    public function __construct(
        protected ApplicationContextData $ctxData,
        protected ApplicationContext $appCtx
    ) {
    }

    public function addProviderClass(ClassResource $class): void {
        $this->_addProviderClass($class);
    }

    public function addProviderClassAs(ClassResource $class, array $attributes): void {
        $this->_addProviderClass($class, $attributes);
    }

    private function _addProviderClass(ClassResource $class, ?array $moreAttributes = null): void {
        $this->validateBeanClass($class->getClass());
        $attributes = $class->getAttributes();
        if ($moreAttributes) {
            $attributes->addAll($moreAttributes);
        }

        foreach ($attributes as $attribute) {
            $this->processClassAttribute($class, $attribute);
        }

        foreach ($class->getMethods() as $method) {
            if ($method->isProxyNeeded() || $this->hasAopAttributes($method)) {
                $this->ctxData->getAopRegistry()->register($class, $method);
            }
            $this->addProviderMethod($class, $method);
        }
    }

    /**
     * @return array<string, array<string, BeanProvider>>
     */
    public function getBeanClassFactory(): array {
        return $this->beanClassFactory;
    }

    /**
     * Process an Annotation at Class Level
     *
     * @param ClassResource $class
     * @param object $attribute
     */
    /**
     * Controllers carry no interception, yet their AOP attributes still
     * need a registered interceptor — the dispatcher drives it directly.
     */
    private function hasAopAttributes(MethodResource $method): bool {
        foreach ($method->getAttributes() as $attribute) {
            if ($attribute instanceof AopStereoType) {
                return true;
            }
        }
        return false;
    }

    private function processClassAttribute(ClassResource $class, object $attribute): void {
        $attrClass = $attribute::class;

        if ($attribute instanceof RequestMapping) {
            // Not a Bean
            return;
        }

        switch ($attrClass) {
            case Component::class:
            case Configuration::class:
            case RestController::class:
            case WebSocketController::class:
            case Service::class:
            case WinterBootTest::class:
            case WinterBootApplication::class:
            case Module::class:
                /**
                 * @var Component|Configuration|RestController|WebSocketController|Service $attribute
                 * @var WinterBootTest|Module $attribute
                 */
                $beanProvider = new BeanProvider($class, null);
                $beanDef = new Bean($attribute->name);
                if ($attrClass == Module::class) {
                    $beanDef->destroyMethod = $attribute->destroyMethod ?: null;
                }
                $this->registerBeanProvider($beanProvider, $beanDef);
                break;

            case TestBean::class:
                // 2.4+: fail closed outside a WinterTestApplication boot.
                if (!$this->ctxData->testDoublesEnabled()) {
                    throw new WinterException('#[TestBean] ' . $class->getClass()->getName() . ' found outside a'
                        . ' WinterTestApplication boot; test doubles never load in a normal application.'
                        . ' Exclude the tests namespace from scanning.')
                        ->withWinterErrorCode(TestError::TEST_DOUBLES_OUTSIDE_TEST_BOOT);
                }
                // Under its own class only (no *Impl aliases); the builder points
                // the replaced type at it (applyTestBeanOverrides()).
                $own = $class->getClass()->getName();
                if (!isset($this->beanClassFactory[$own][$own])) {
                    $beanProvider = new BeanProvider($class, null);
                    $this->beanClassFactory[$own][$own] = $beanProvider;
                    $beanProvider->addNames($own);
                }
                break;

            case HealthInformer::class:
            case InfoInformer::class:
                if (
                    $this->ctxData->getAttributesToScan()->offsetExists($attrClass)
                    && !$this->hasBeanByClass($class->getClass()->getName())
                ) {
                    /** @var HealthInformer|InfoInformer $attribute */
                    $beanProvider = new BeanProvider($class, null);
                    $beanDef = new Bean();
                    $this->registerBeanProvider($beanProvider, $beanDef);
                }
                break;

            default:
                // ignore
                break;
        }
    }

    public function addProviderMethod(ClassResource $class, MethodResource $method): void {
        $attributes = $method->getAttributes();
        foreach ($attributes as $attribute) {
            $this->processMethodAttribute($class, $method, $attribute);
        }
    }

    /**
     * Process an Annotation at Class Level
     *
     * @param ClassResource $class
     * @param MethodResource $method
     * @param object $beanDef
     */
    private function processMethodAttribute(ClassResource $class, MethodResource $method, object $beanDef): void {
        $attrClass = $beanDef::class;

        if ($attrClass !== Bean::class) {
            return;
        }
        /** @var Bean $beanDef */

        /**
         * This cannot be validated as Interface maybe defined at #[Bean]
         */
        //$this->validateBeanClass($method->getReturnClass());
        $returnClass = $method->getReturnClass();
        if ($returnClass == null) {
            throw new BeansException($method->getReturnType() . ' for method '
                . ReflectionUtil::getFqName($method));
        }

        $beanProvider = new BeanProvider($class, $method);
        $this->registerBeanProvider($beanProvider, $beanDef);
    }

    private function registerBeanProvider(BeanProvider $beanProvider, Bean $beanDef) {
        if ($beanDef->name) {
            if (
                isset($this->beanNameFactory[$beanDef->name])
                && !$this->beanNameFactory[$beanDef->name]->equals($beanProvider)
            ) {
                throw new WinterException(
                    'Duplicate Bean name found at class definition '
                        . $beanProvider->toString()
                        . ', as it was already defined for class '
                        . $this->beanNameFactory[$beanDef->name]->toString()
                )->withWinterErrorCode(CoreError::DUPLICATE_BEAN_NAME);
            }
            $this->beanNameFactory[$beanDef->name] = $beanProvider;
            $beanProvider->addNames($beanDef->name);
        }

        if ($beanProvider->getMethod() != null) {
            $className = $beanProvider->getMethod()->getReturnType();
        } else {
            $className = $beanProvider->getClass()->getClass()->getName();
            $this->registerBeanProviderClassAliases($beanProvider, $beanProvider->getClass()->getClass());
        }

        $beanProvider->setInitMethod($beanDef->initMethod);
        $beanProvider->setDestroyMethod($beanDef->destroyMethod);

        $this->beanClassFactory[$className][$className] = $beanProvider;
        $beanProvider->addNames($className);

        if ($beanProvider->hasDestroyMethod()) {
            $this->ctxData->getShutDownRegistry()->registerBeanProvider($beanProvider);
        }
    }

    private function registerBeanProviderClassAliases(
        BeanProvider $beanProvider,
        RefKlass $aliasable
    ): void {

        $aliases = [];
        $className = $aliasable->getName();
        $interfaces = $aliasable->getInterfaces();

        if (str_ends_with($className, 'Impl')) {
            foreach ($interfaces as $interface) {
                $aliases[$interface->getName()] = $interface->getName();
            }
        }

        foreach ($aliases as $alias) {
            $this->beanClassFactory[$alias][$className] = $beanProvider;
            $beanProvider->addNames($alias);
        }
    }

    /**
     * Bean Public methods
     * ------------------------------
     *
     * @param string $name
     * @return object|null
     */
    public function beanByName(string $name): ?object {
        if (isset($this->beanNameFactory[$name])) {
            return $this->getInstance($this->beanNameFactory[$name]);
        }
        throw new BeansException($name);
    }

    public function beanByClass(string $class): ?object {
        if (isset($this->beanClassFactory[$class])) {

            if (count($this->beanClassFactory[$class]) > 1) {
                throw new NoUniqueBeanDefinitionException(
                    'No qualifying bean of type '
                        . "'$class' available: expected single matching bean but found "
                        . count($this->beanClassFactory[$class]) . ': '
                        . implode(', ', array_keys($this->beanClassFactory[$class]))
                );
            }

            $key = array_key_first($this->beanClassFactory[$class]);
            return $this->getInstance($this->beanClassFactory[$class][$key]);
        }
        throw new BeansException($class);
    }

    public function beanByNameClass(string $name, string $class): ?object {
        if (!isset($this->beanNameFactory[$name])) {
            throw new BeansException($name);
        }

        $obj = $this->getInstance($this->beanNameFactory[$name]);

        if (!$obj instanceof $class) {
            throw new BeansException($name . ' of type ' . $class);
        }

        return $obj;
    }

    public function hasBeanByName(string $name): bool {
        return isset($this->beanNameFactory[$name]);
    }

    public function hasBeanByClass(string $class): bool {
        return isset($this->beanClassFactory[$class]);
    }

    /**
     * -----------------------------------------------------------------------
     * Create Instance of given bean
     *
     * @param BeanProvider $beanProvider
     * @return object|null
     */
    private function getInstance(BeanProvider $beanProvider): ?object {
        if ($beanProvider->hasCached()) {
            return $beanProvider->getCached();
        }

        $scope = self::resolutionScope();
        $this->awaitOtherBuilder($beanProvider, $scope);
        if ($beanProvider->hasCached()) {
            return $beanProvider->getCached();
        }

        $beanId = spl_object_hash($beanProvider);
        $this->addToCircularDependency($beanProvider, $scope);
        $this->beanBuilders[$beanId] = $scope;
        try {
            $method = $beanProvider->getMethod();

            if ($method !== null) {
                $bean = $this->buildInstanceByMethod($beanProvider);
            } else {
                $bean = $this->buildInstanceForClass($beanProvider);
            }

            $this->postConstruct($bean, $beanProvider);

            $beanProvider->setCached($bean);
        } finally {
            // Always clear, or a failed build reports a "cycle" forever after.
            unset($this->beanBuilders[$beanId]);
            $this->removeFromCircularDependency($beanProvider, $scope);
        }
        return $bean;
    }

    /** Scope key of the current coroutine, or 'process' outside one. */
    private static function resolutionScope(): string {
        try {
            return CoroutineScopeProviders::shared()->getScopeId() ?? 'process';
        } catch (Throwable) {
            return 'process';
        }
    }

    /**
     * Wait while another coroutine is building this bean. Two coroutines
     * each waiting for a bean the other is building is a real cycle.
     */
    private function awaitOtherBuilder(BeanProvider $beanProvider, string $scope): void {
        $beanId = spl_object_hash($beanProvider);
        if ($scope === 'process' || !isset($this->beanBuilders[$beanId])) {
            return;
        }
        $deadline = microtime(true) + self::BEAN_WAIT_SECS;
        $this->beanWaiters[$scope] = $beanId;
        try {
            while (isset($this->beanBuilders[$beanId]) && $this->beanBuilders[$beanId] !== $scope) {
                $owner = $this->beanBuilders[$beanId];
                $ownerWaitsFor = $this->beanWaiters[$owner] ?? null;
                if ($ownerWaitsFor !== null && ($this->beanBuilders[$ownerWaitsFor] ?? null) === $scope) {
                    throw new BeansDependencyException('The dependencies of some of the beans in the '
                        . 'application context form a cycle: ' . $beanProvider->toString()
                        . ' (being created by a concurrent request)');
                }
                if (microtime(true) >= $deadline) {
                    throw new BeansDependencyException('Timed out waiting for bean '
                        . $beanProvider->toString() . ' being created by a concurrent request');
                }
                Coroutine::sleep(0.001);
            }
        } finally {
            unset($this->beanWaiters[$scope]);
        }
    }

    protected function postConstruct(object $bean, BeanProvider $beanProvider): void {

        $methodsCalled = [];
        if ($beanProvider->hasInitMethod()) {
            $initMethod = $beanProvider->getInitMethod();
            $bean->$initMethod();
            $methodsCalled[$initMethod] = 1;
        }
        $ref = new RefKlass($bean);
        foreach ($ref->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if (isset($methodsCalled[$method->getShortName()])) {
                continue;
            }
            $pc = $method->getAttributes(PostConstruct::class);
            if ($pc) {
                $args = $this->buildMethodArguments($method);

                try {
                    $method->invokeArgs($bean, $args);
                } catch (Throwable $e) {
                    throw new WinterException("Could not call #[PostConstruct] method "
                        . ReflectionUtil::getFqName($method), 0, $e)
                        ->withWinterErrorCode(CoreError::POST_CONSTRUCT_FAILED);
                }
                $methodsCalled[$method->getShortName()] = 1;
            }
        }
    }


    private function addToCircularDependency(BeanProvider $beanProvider, string $scope): void {
        $beanId = spl_object_hash($beanProvider);

        if (isset($this->beanResolutionOrder[$scope][$beanId])) {
            $msg = "|‾‾‾‾‾‾‾‾‾‾‾|\n";
            foreach ($this->beanResolutionOrder[$scope] as $beanProv) {
                $msg .= '  -- ' . $beanProv->toString() . "\n";
            }
            $msg .= "|__________|\n";
            throw new BeansDependencyException(
                "The dependencies of some of the beans "
                    . "in the application context form a cycle: \n\n$msg\n"
            );
        }
        $this->beanResolutionOrder[$scope][$beanId] = $beanProvider;
    }

    private function removeFromCircularDependency(BeanProvider $beanProvider, string $scope): void {
        $beanId = spl_object_hash($beanProvider);
        unset($this->beanResolutionOrder[$scope][$beanId]);
        if (empty($this->beanResolutionOrder[$scope])) {
            unset($this->beanResolutionOrder[$scope]);
        }
    }

    /**
     * The bean keeps its original class; each method carrying advice is
     * intercepted in the VM via winter_boot_advise(). Registration is
     * idempotent, so repeated bean builds for the same class simply
     * re-assert the same entries.
     */
    private function applyNativeAdvice(BeanProvider $beanProvider): ClassResource {
        $class = $beanProvider->getClass();

        if (count($class->getProxyMethods()) === 0) {
            return $class;
        }

        $className = $class->getClass()->getName();

        foreach ($class->getProxyMethods() as $method) {
            /** @var MethodResource $method */
            $ref = $method->getMethod();
            if ($ref->isAbstract() || $ref->isConstructor() || $ref->isDestructor()) {
                continue;
            }
            winter_boot_advise($className, $ref->getShortName());
        }

        return $class;
    }

    /**
     * Build BEAN Object from CLass definition
     *
     * @param BeanProvider $beanProvider
     * @return object
     */
    private function buildInstanceForClass(BeanProvider $beanProvider): object {
        $class = $this->applyNativeAdvice($beanProvider);

        try {
            /**
             * Circular Dependency lead to infinite Loop so,
             * we are creating object without calling Constructor
             */
            $bean = $class->getClass()->newInstanceWithoutConstructor();
        } catch (Throwable $e) {
            throw new WinterException("Could not instantiate object for class "
                . ReflectionUtil::getFqName($class->getClass()), 0, $e)
                ->withWinterErrorCode(CoreError::INSTANTIATION_FAILED);
        }

        $this->injectProperties($bean, $class, $beanProvider);
        $this->callConstructor($bean, $class, $beanProvider);

        return $bean;
    }

    /** @noinspection PhpUnusedParameterInspection */
    private function injectProperties(object $bean, ClassResource $class, BeanProvider $beanProvider): void {
        $variables = $class->getVariables();

        foreach ($variables as $variable) {
            /** @var $variable VariableResource */

            /** @var Autowired $autoWired */
            $autoWired = $variable->getAttribute(Autowired::class);
            if ($autoWired !== null) {
                $this->injectAutowired($autoWired, $bean);
            }

            /** @var Value $autoValue */
            $autoValue = $variable->getAttribute(Value::class);
            if ($autoValue !== null) {
                $this->injectAutoValue($autoValue, $bean);
            }
        }
    }

    private function injectAutowired(Autowired $autoWired, object $bean): void {
        ReflectionUtil::performAutoWired($this->appCtx, $autoWired, $bean);
    }

    private function injectAutoValue(Value $autoValue, object $bean): void {
        ReflectionUtil::performAutoValue($this->appCtx, $autoValue, $bean);
    }

    private function callConstructor(object $bean, ClassResource $class, BeanProvider $beanProvider): void {
        $constructor = $class->getClass()->getConstructor();
        if ($constructor === null) {
            return;
        }

        $this->callObjectMethod($bean, $constructor, $beanProvider);
    }

    private function callObjectMethod(
        object $bean,
        ReflectionMethod $method,
        BeanProvider $beanProvider
    ): mixed {
        if ($beanProvider->hasMethodArgs()) {
            $args = $beanProvider->getMethodArgs();
        } else {
            $args = $this->buildMethodArguments($method);
        }

        try {
            return $method->invokeArgs($bean, $args);
        } catch (Throwable $e) {
            throw new WinterException("Could not call method, " . $e->getMessage() . ' '
                . ReflectionUtil::getFqName($method), 0, $e)->withWinterErrorCode(CoreError::METHOD_CALL_FAILED);
        }
    }

    protected function buildMethodArguments(ReflectionMethod $method): array {
        $args = [];
        foreach ($method->getParameters() as $parameter) {
            $type = $parameter->getType();

            $this->validateBeanMethodParam($method, $parameter);

            // WB-017: never call named-type APIs on union/intersection types.
            if ($type instanceof ReflectionIntersectionType) {
                throw new WinterTypeError("Method " . ReflectionUtil::getFqName($method)
                    . " has intersection-typed parameter " . $parameter->getName()
                    . ", which cannot be autowired")->withWinterErrorCode(CoreError::INTERSECTION_TYPE_NOT_AUTOWIRABLE);
            }
            if ($type instanceof ReflectionUnionType) {
                $args[$parameter->getName()] = $this->beanByUnionParam($method, $parameter, $type);
                continue;
            }

            /** @var ReflectionNamedType $type */
            if ($type->isBuiltin()) {
                continue;
            }

            $qualifiers = $parameter->getAttributes(Qualifier::class);
            if (!empty($qualifiers)) {
                /** @var Qualifier $attr */
                $attr = $qualifiers[0]->newInstance();
                $beanArg = $this->beanByName($attr->name);
            } else {
                $beanArg = $this->beanByClass($type->getName());
            }

            $args[$parameter->getName()] = $beanArg;
        }

        return $args;
    }

    // WB-017: autowire union params via Qualifier or a single class candidate.
    private function beanByUnionParam(
        ReflectionMethod $method,
        ReflectionParameter $parameter,
        ReflectionUnionType $type
    ): object {
        $qualifiers = $parameter->getAttributes(Qualifier::class);
        if (!empty($qualifiers)) {
            /** @var Qualifier $attr */
            $attr = $qualifiers[0]->newInstance();
            return $this->beanByName($attr->name);
        }
        $classes = [];
        foreach ($type->getTypes() as $subType) {
            if ($subType instanceof ReflectionNamedType && !$subType->isBuiltin()) {
                $classes[] = $subType->getName();
            }
        }
        if (count($classes) === 1) {
            return $this->beanByClass($classes[0]);
        }
        throw new BeansException("Method " . ReflectionUtil::getFqName($method)
            . " has ambiguous union parameter " . $parameter->getName()
            . ", use #[Qualifier] to select a bean");
    }

    private function buildInstanceByMethod(
        BeanProvider $beanProvider
    ): object {

        $method = $beanProvider->getMethod();
        if ($beanProvider->hasProviderObject()) {
            $providerBean = $beanProvider->getProviderObject();
        } else {
            $providerBean = $this->beanByClass($beanProvider->getClass()->getClass()->getName());
        }

        $m = $method->getMethod();

        $bean = $this->callObjectMethod($providerBean, $m->getDelegate(), $beanProvider);
        if (!isset($bean)) {
            throw new BeansException(
                '' . $m->getReturnType()->getName()
                    . ', out of #[Bean] method '
                    . ReflectionUtil::getFqName($m)
            );
        }

        return $bean;
    }

    private function validateBeanClass(RefKlass $cls) {
        if (!$cls->isInstantiable()) {
            throw new WinterTypeError('Class ' . ReflectionUtil::getFqName($cls)
                . ' cannot be Instantiable')->withWinterErrorCode(CoreError::CLASS_NOT_INSTANTIABLE);
        }

        $constructor = $cls->getConstructor();
        if ($constructor !== null) {
            foreach ($constructor->getParameters() as $parameter) {
                $this->validateBeanMethodParam($constructor, $parameter);
            }
        }
    }

    private function validateBeanMethodParam(
        ReflectionMethod $method,
        ReflectionParameter $parameter
    ): void {
        $type = $parameter->getType();
        if ($type === null) {
            throw new WinterTypeError(
                "Arguments for Method "
                    . ReflectionUtil::getFqName($method)
                    . " must have Type Hinted"
            )->withWinterErrorCode(CoreError::UNTYPED_PARAMETER);
        }

        // WB-017: reject intersections early; unions resolve at build time.
        if ($type instanceof ReflectionIntersectionType) {
            throw new WinterTypeError(
                "Method "
                    . ReflectionUtil::getFqName($method)
                    . " has intersection-typed parameter " . ReflectionUtil::getFqName($parameter)
                    . ", which cannot be autowired"
            )->withWinterErrorCode(CoreError::INTERSECTION_TYPE_NOT_AUTOWIRABLE);
        }
        if ($type instanceof ReflectionUnionType) {
            foreach ($type->getTypes() as $subType) {
                if ($subType instanceof ReflectionNamedType && $subType->isBuiltin()
                    && $subType->getName() !== 'null' && !$parameter->isDefaultValueAvailable()) {
                    throw new WinterTypeError(
                        "Method "
                            . ReflectionUtil::getFqName($method)
                            . " has parameter " . ReflectionUtil::getFqName($parameter)
                            . " without default value, so cannot instantiate this class"
                    )->withWinterErrorCode(CoreError::PARAMETER_NOT_AUTOWIRABLE);
                }
            }
            return;
        }

        /** @var ReflectionNamedType $type */
        if ($type->isBuiltin()) {
            if (!$parameter->isDefaultValueAvailable()) {
                throw new WinterTypeError(
                    "Method "
                        . ReflectionUtil::getFqName($method)
                        . " has parameter " . ReflectionUtil::getFqName($parameter)
                        . " without default value, so cannot instantiate this class"
                )->withWinterErrorCode(CoreError::PARAMETER_NOT_AUTOWIRABLE);
            }
        }
    }

    /**
     * 2.4+ (test boots only): makes the bean of $providerClass the bean for
     * $asClass, and for every name that pointed at $asClass's provider (for
     * example an #[HttpExchange] client's bean name), and for $asName.
     * Returns false when $asClass already resolves to that provider.
     *
     * @throws WinterException when the gate is closed, $providerClass has no
     *         provider, or the replaced bean was already built
     */
    public function replaceBeanProvider(string $providerClass, string $asClass, string $asName = ''): bool {
        $this->assertTestDoubles();
        $provider = $this->beanClassFactory[$providerClass][$providerClass] ?? null;
        if ($provider === null) {
            throw new WinterException('No bean provider for test double ' . $providerClass)
                ->withWinterErrorCode(TestError::OVERRIDE_INVALID);
        }
        return $this->pointAt($provider, $asClass, $asName);
    }

    /**
     * 2.4+ (test boots only): registers $bean as the bean for $key, a class
     * or interface (it must be one) or else a bean name.
     */
    public function overrideBean(string $key, object $bean): bool {
        $this->assertTestDoubles();
        $isType = class_exists($key) || interface_exists($key);
        if ($isType && !$bean instanceof $key) {
            throw new WinterException('Bean override for ' . $key . ' is not an instance of it')
                ->withWinterErrorCode(TestError::OVERRIDE_INVALID);
        }
        $current = $isType ? ($this->beanClassFactory[$key] ?? []) : (isset($this->beanNameFactory[$key])
            ? [$this->beanNameFactory[$key]] : []);
        foreach ($current as $p) {
            if ($p->hasCached() && $p->getCached() === $bean) {
                return false;
            }
        }
        $class = new ClassResource();
        $class->setClass(new RefKlass($bean::class));
        $provider = new BeanProvider($class);
        $provider->setCached($bean);
        if ($isType) {
            return $this->pointAt($provider, $key, '');
        }
        $this->assertNotBuilt($current, $key);
        $this->beanNameFactory[$key] = $provider;
        $provider->addNames($key);
        return true;
    }

    /** @param BeanProvider[] $providers */
    private function assertNotBuilt(array $providers, string $what): void {
        foreach ($providers as $p) {
            if ($p->hasCached()) {
                throw new WinterException('Bean ' . $what . ' was already built before its test double was applied'
                    . ' (a module or an earlier bean holds the real one)')
                    ->withWinterErrorCode(TestError::MODULE_HOLDS_REPLACED_BEAN);
            }
        }
    }

    private function pointAt(BeanProvider $provider, string $asClass, string $asName): bool {
        $old = $this->beanClassFactory[$asClass] ?? [];
        if (count($old) === 1 && reset($old) === $provider
            && ($asName === '' || ($this->beanNameFactory[$asName] ?? null) === $provider)) {
            return false;
        }
        $this->assertNotBuilt($old, $asClass);
        if ($asName !== '' && isset($this->beanNameFactory[$asName]) && $this->beanNameFactory[$asName] !== $provider) {
            $this->assertNotBuilt([$this->beanNameFactory[$asName]], $asName);
        }
        foreach ($old as $p) {
            if ($p !== $provider) {
                $this->replacedProviders[spl_object_id($p)] = $p;
            }
        }
        foreach ($this->beanNameFactory as $name => $p) {
            if (in_array($p, $old, true)) {
                $this->beanNameFactory[$name] = $provider;
                $provider->addNames((string)$name);
            }
        }
        $this->beanClassFactory[$asClass] = [$asClass => $provider];
        $provider->addNames($asClass);
        if ($asName !== '') {
            $this->beanNameFactory[$asName] = $provider;
            $provider->addNames($asName);
        }
        return true;
    }

    /** 2.4+: whether a test double replaced this provider (eager loading skips it). */
    public function isReplacedByTestDouble(BeanProvider $provider): bool {
        return isset($this->replacedProviders[spl_object_id($provider)]);
    }

    private function assertTestDoubles(): void {
        if (!$this->ctxData->testDoublesEnabled()) {
            throw new WinterException('Bean overrides are allowed only in a WinterTestApplication boot')
                ->withWinterErrorCode(TestError::TEST_DOUBLES_OUTSIDE_TEST_BOOT);
        }
    }

    /**
     * Register internal Beans, so that they can be autowired
     *
     * @param object $bean
     * @param string $beanClass
     * @param bool $overwriteClass
     * @param string $beanName
     * @param bool $overwriteName
     */
    public function registerInternalBean(
        object $bean,
        string $beanClass = '',
        bool $overwriteClass = true,
        string $beanName = '',
        bool $overwriteName = false
    ): void {
        $beanClass = empty($beanClass) ? $bean::class : $beanClass;

        $clsOverWritable = ($overwriteClass || !$this->hasBeanByClass($beanClass));
        $nameOverWritable = ($beanName && ($overwriteName || !$this->hasBeanByName($beanName)));

        if (!$clsOverWritable && !$nameOverWritable) {
            return;
        }

        $ref = new ReflectionObject($bean);
        foreach ($ref->getProperties() as $prop) {
            $autowired = $prop->getAttributes(Autowired::class);
            if (count($autowired) > 0) {
                $prop->setValue($bean, $this->beanByClass($prop->getType()->getName()));
            }
        }

        try {
            $ref = new RefKlass($beanClass);
        } catch (Throwable $e) {
            throw new ClassNotFoundException(
                'Could not load class "' . $beanClass,
                0,
                $e
            );
        }
        $class = new ClassResource();
        $class->setClass($ref);

        $beanProvider = new BeanProvider($class);
        $beanProvider->setCached($bean);

        if ($clsOverWritable) {
            unset($this->beanClassFactory[$beanClass]);
            $this->beanClassFactory[$beanClass][$beanClass] = $beanProvider;
        }
        if ($nameOverWritable) {
            $this->beanNameFactory[$beanName] = $beanProvider;
        }
    }

    /**
     * Register internal Beans (by Method provider), so that they can be autowired
     *
     * @param string $beanName
     * @param string $beanClassName
     * @param object $provider
     * @param string $methodName
     * @param array $methodArgs
     * @param bool $overwrite
     */
    public function registerInternalBeanMethod(
        string $beanName,
        string $beanClassName,
        object $provider,
        string $methodName,
        array $methodArgs = [],
        bool $overwrite = true
    ): void {

        $ref = new RefKlass($provider);
        $class = new ClassResource();
        $class->setClass($ref);

        $methRes = new MethodResource();
        $methRes->setMethod(RefMethod::getInstance($class->getClass()->getMethod($methodName)));

        $beanProvider = new BeanProvider($class, $methRes);
        $beanProvider->setProviderObject($provider);
        $beanProvider->setMethodArgs($methodArgs);

        if (!empty($beanName)) {
            if (!$overwrite && $this->hasBeanByName($beanName)) {
                return;
            }
            $this->beanNameFactory[$beanName] = $beanProvider;
            $beanProvider->addNames($beanName);
        }

        if (!empty($beanClassName)) {
            if (!$overwrite && $this->hasBeanByClass($beanClassName)) {
                return;
            }

            // Validation here ?
            unset($this->beanClassFactory[$beanClassName]);
            $this->beanClassFactory[$beanClassName][$beanClassName] = $beanProvider;
        }
    }
}
