<?php
declare(strict_types=1);

namespace dev\winterframework\openapi;

/**
 * Security schemes for components.securitySchemes (2.4+); any number of
 * beans. Read when the documents are built: configure from init() or
 * the bean's own config, never from module begin() state, so exported
 * and served documents agree.
 */
interface SecuritySchemeProvider {

    /** @return array<string, array> name => OpenAPI Security Scheme Object */
    public function securitySchemes(): array;

    /**
     * Requirements applied to operations that declare none; [] = public by default.
     * @return array<int, array<string, string[]>> e.g. [['bearer' => []]]
     */
    public function defaultRequirements(): array;
}
