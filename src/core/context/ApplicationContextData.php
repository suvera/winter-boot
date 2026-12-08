<?php
declare(strict_types=1);

namespace dev\winterframework\core\context;

use dev\winterframework\core\aop\AopInterceptorRegistry;
use dev\winterframework\core\web\config\InterceptorRegistry;
use dev\winterframework\reflection\ClassResource;
use dev\winterframework\reflection\ClassResources;
use dev\winterframework\reflection\ClassResourceScanner;
use dev\winterframework\stereotype\WinterBootApplication;
use dev\winterframework\type\StringSet;

final class ApplicationContextData {
    private BeanProviderContext $beanProvider;
    private ClassResources $resources;
    private PropertyContext $propertyContext;
    private WinterBootApplication $bootConfig;
    private ClassResource $bootApp;
    private ClassResourceScanner $scanner;
    private StringSet $attributesToScan;
    private ShutDownRegistry $shutDownRegistry;
    private InterceptorRegistry $interceptorRegistry;
    private AopInterceptorRegistry $aopRegistry;
    private bool $headless = false;
    private bool $testDoubles = false;
    /** @var array<string, object> */
    private array $testBeanOverrides = [];

    /**
     * 2.4+: a headless boot (WinterHeadlessWebApplication in headless mode)
     * builds the context for a tool: modules are not begun, beans stay lazy,
     * nothing connects and no server starts.
     */
    public function isHeadless(): bool {
        return $this->headless;
    }

    public function setHeadless(bool $headless): void {
        $this->headless = $headless;
    }

    /**
     * 2.4+: the test-doubles gate. Opened only by WinterTestApplication's
     * runner; while closed, #[TestBean] classes and bean overrides stop
     * startup, so a fake can never run in a normal application.
     */
    public function testDoublesEnabled(): bool {
        return $this->testDoubles;
    }

    public function enableTestDoubles(): void {
        $this->testDoubles = true;
    }

    /** @return array<string, object> bean overrides by class/interface or bean name */
    public function getTestBeanOverrides(): array {
        return $this->testBeanOverrides;
    }

    /** @param array<string, object> $overrides */
    public function setTestBeanOverrides(array $overrides): void {
        $this->testBeanOverrides = $overrides;
    }

    /** @return WinterBeanProviderContext */
    public function getBeanProvider(): BeanProviderContext {
        return $this->beanProvider;
    }

    public function setBeanProvider(BeanProviderContext $beanProvider): void {
        $this->beanProvider = $beanProvider;
    }

    public function getResources(): ClassResources {
        return $this->resources;
    }

    public function setResources(ClassResources $resources): void {
        $this->resources = $resources;
    }

    public function getPropertyContext(): PropertyContext {
        return $this->propertyContext;
    }

    public function setPropertyContext(PropertyContext $propertyContext): void {
        $this->propertyContext = $propertyContext;
    }

    public function getBootConfig(): WinterBootApplication {
        return $this->bootConfig;
    }

    public function setBootConfig(WinterBootApplication $bootConfig): void {
        $this->bootConfig = $bootConfig;
    }

    public function getScanner(): ClassResourceScanner {
        return $this->scanner;
    }

    public function setScanner(ClassResourceScanner $scanner): void {
        $this->scanner = $scanner;
    }

    public function getBootApp(): ClassResource {
        return $this->bootApp;
    }

    public function setBootApp(ClassResource $bootApp): void {
        $this->bootApp = $bootApp;
    }

    public function getAopRegistry(): AopInterceptorRegistry {
        return $this->aopRegistry;
    }

    public function setAopRegistry(AopInterceptorRegistry $aopRegistry): void {
        $this->aopRegistry = $aopRegistry;
    }

    public function getAttributesToScan(): StringSet {
        return $this->attributesToScan;
    }

    public function setAttributesToScan(StringSet $attributesToScan): void {
        $this->attributesToScan = $attributesToScan;
    }

    public function getShutDownRegistry(): ShutDownRegistry {
        return $this->shutDownRegistry;
    }

    public function setShutDownRegistry(ShutDownRegistry $shutDownRegistry): void {
        $this->shutDownRegistry = $shutDownRegistry;
    }

    public function getInterceptorRegistry(): InterceptorRegistry {
        return $this->interceptorRegistry;
    }

    public function setInterceptorRegistry(InterceptorRegistry $interceptorRegistry): void {
        $this->interceptorRegistry = $interceptorRegistry;
    }
    
}