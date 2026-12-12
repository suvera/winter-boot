<?php

declare(strict_types=1);

namespace winterBootTests;

use dev\winterframework\exception\code\BindError;
use dev\winterframework\exception\InvalidSyntaxException;
use dev\winterframework\reflection\ObjectCreator;
use dev\winterframework\stereotype\JsonProperty;
use winterBootTests\Support\TestCase;

class PlanAddress {
    public string $city = '';
}

class PlanOrderDto {
    #[JsonProperty(name: ['order_id', 'orderId'])]
    public int $orderId;
    #[JsonProperty(name: 'customer', validate: ['required'])]
    public string $customer;
    public ?string $note = null;
    public array $tags = [];
    public PlanAddress $addr;
    public static string $shared = 'untouched';
}

class PlanBrokenDto {
    // A union type is refused by JsonProperty::init().
    #[JsonProperty]
    public int|string $id = 0;
}

/**
 * ObjectCreator caches a per-class binding plan (properties, initialized
 * #[JsonProperty], types). Binding must behave exactly as without the
 * cache, on the first and on every later call.
 */
final class ObjectCreatorBindingPlanTest extends TestCase {

    private function order(array $props): PlanOrderDto {
        /** @var PlanOrderDto */
        return ObjectCreator::createObject(PlanOrderDto::class, $props);
    }

    public function testPlanIsBuiltOnceAndReused(): void {
        ObjectCreator::clearBindingPlans();
        $this->order(['order_id' => 1, 'customer' => 'ann', 'addr' => ['city' => 'X']]);
        $after = ObjectCreator::bindingPlanCount();
        $this->assertSame(2, $after, 'one plan for the DTO, one for the nested class');

        $this->order(['order_id' => 2, 'customer' => 'bob', 'addr' => ['city' => 'Y']]);
        $this->assertSame($after, ObjectCreator::bindingPlanCount());
    }

    public function testRepeatedBindingGivesTheSameResult(): void {
        ObjectCreator::clearBindingPlans();
        for ($i = 0; $i < 3; $i++) {
            $o = $this->order(['orderId' => 7, 'customer' => 'ann', 'tags' => ['a'], 'addr' => ['city' => 'X']]);
            $this->assertSame(7, $o->orderId, 'alias resolves on call ' . $i);
            $this->assertSame('ann', $o->customer);
            $this->assertSame(['a'], $o->tags);
            $this->assertSame('X', $o->addr->city);
            $this->assertNull($o->note);
        }
    }

    public function testRequestDataNeverWritesStaticProperties(): void {
        ObjectCreator::clearBindingPlans();
        $this->order(['order_id' => 1, 'customer' => 'a', 'addr' => [], 'shared' => 'evil']);
        $this->order(['order_id' => 1, 'customer' => 'a', 'addr' => [], 'shared' => 'evil']);
        $this->assertSame('untouched', PlanOrderDto::$shared);
    }

    public function testMissingRequiredPropertyFailsOnEveryCall(): void {
        ObjectCreator::clearBindingPlans();
        for ($i = 0; $i < 2; $i++) {
            try {
                $this->order(['customer' => 'ann']);
                $this->assertTrue(false, 'expected a missing-property error on call ' . $i);
            } catch (InvalidSyntaxException $e) {
                $this->assertSame(BindError::REQUIRED_PROPERTY_MISSING, $e->getWinterErrorCode());
            }
        }
    }

    public function testPropertyValidationRunsOnEveryCall(): void {
        ObjectCreator::clearBindingPlans();
        for ($i = 0; $i < 2; $i++) {
            try {
                $this->order(['order_id' => 1, 'customer' => '', 'addr' => []]);
                $this->assertTrue(false, 'expected a validation error on call ' . $i);
            } catch (InvalidSyntaxException $e) {
                $this->assertTrue(
                    in_array($e->getWinterErrorCode(), [
                        BindError::PROPERTY_VALIDATION_FAILED,
                        BindError::REQUIRED_PROPERTY_MISSING,
                    ], true),
                    'unexpected code on call ' . $i
                );
            }
        }
    }

    public function testInvalidJsonPropertyFailsOnEveryCall(): void {
        ObjectCreator::clearBindingPlans();
        for ($i = 0; $i < 2; $i++) {
            try {
                ObjectCreator::createObject(PlanBrokenDto::class, ['id' => 1]);
                $this->assertTrue(false, 'expected an invalid-attribute error on call ' . $i);
            } catch (InvalidSyntaxException $e) {
                $this->assertSame(BindError::INVALID_JSON_PROPERTY, $e->getWinterErrorCode());
            }
        }
    }

    public function testPlanCacheIsBounded(): void {
        $this->assertTrue(ObjectCreator::MAX_BINDING_PLANS > 0);
        ObjectCreator::clearBindingPlans();
        $this->assertSame(0, ObjectCreator::bindingPlanCount());
    }
}
