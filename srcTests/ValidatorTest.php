<?php

declare(strict_types=1);

namespace winterBootTests;

require_once __DIR__ . '/fixtures/validation/ValidationFixtures.php';
require_once __DIR__ . '/McpInvokerTest.php';

use dev\winterframework\validation\ConstraintViolation;
use dev\winterframework\validation\ConstraintViolationException;
use dev\winterframework\validation\DefaultValidator;
use winterBootTests\Fixtures\Validation\VAddress;
use winterBootTests\Fixtures\Validation\VChildDto;
use winterBootTests\Fixtures\Validation\VCreateUser;
use winterBootTests\Fixtures\Validation\VGroupDto;
use winterBootTests\Fixtures\Validation\VItem;
use winterBootTests\Fixtures\Validation\VManyErrors;
use winterBootTests\Fixtures\Validation\VNode;
use winterBootTests\Fixtures\Validation\VOrder;
use winterBootTests\Fixtures\Validation\VSignup;
use winterBootTests\Fixtures\Validation\VUsernameAvailable;
use winterBootTests\Support\TestCase;

/**
 * DefaultValidator: collects every violation, cascades only through
 * #[Valid], reports our own indices, and stays bounded.
 */
final class ValidatorTest extends TestCase {

    /** @param ConstraintViolation[] $v */
    private static function pairs(array $v): array {
        return array_map(fn(ConstraintViolation $x) => $x->field . ':' . $x->code, $v);
    }

    private function badUser(): VCreateUser {
        $u = new VCreateUser();
        $u->username = 'A';
        $u->email = 'nope';
        $u->age = 7;
        $a = new VAddress();
        $a->street = '  ';
        $a->zipCode = '1234x';
        $u->addresses = [$a];
        return $u;
    }

    public function testCollectsAllViolationsInDeclarationOrder(): void {
        $v = (new DefaultValidator())->validate($this->badUser());
        $this->assertSame([
            'username:Length', 'username:Pattern', 'email:Email', 'age:Range',
            'addresses[0].street:NotBlank', 'addresses[0].zip:Pattern',
        ], self::pairs($v));
        $this->assertSame('body', $v[0]->in);
        $this->assertSame('length must be between 3 and 32', $v[0]->message);
        $this->assertSame('must be 5 digits', $v[5]->message);
    }

    public function testNestedValidCascadeAndListIndices(): void {
        $o = new VOrder();
        $o->items = [new VItem('a'), new VItem(''), new VItem(null)];
        $o->main = new VItem(' ');
        $this->assertSame(['items[1].sku:NotBlank', 'items[2].sku:NotBlank', 'main.sku:NotBlank'],
            self::pairs((new DefaultValidator())->validate($o)));

        $run = (new DefaultValidator())->validateParameters(
            [new \dev\winterframework\validation\meta\ParameterConstraints('list', 'list', 0, 'param', [], true)],
            ['list' => new \ArrayObject([new VItem('x'), new VItem('')])],
            [],
            DefaultValidator::PHASE_ALL
        );
        $this->assertSame(['list[1].sku:NotBlank'], self::pairs($run->getViolations()), 'Traversable lists cascade too');
    }

    public function testNoCascadeWithoutValid(): void {
        $o = new VOrder();
        $o->plain = new VItem('');
        $this->assertSame([], (new DefaultValidator())->validate($o));
    }

    public function testMapKeysReportedAsWildcard(): void {
        $o = new VOrder();
        $o->items = ['secret-client-key' => new VItem(''), 'other' => new VItem('ok')];
        $v = (new DefaultValidator())->validate($o);
        $this->assertSame(['items[*].sku:NotBlank'], self::pairs($v));
        $this->assertFalse(str_contains(json_encode($v), 'secret-client-key'));
    }

    public function testCycleDoesNotLoop(): void {
        $a = new VNode();
        $b = new VNode();
        $b->label = '';
        $a->next = $b;
        $b->next = $a;
        $this->assertSame(['next.label:NotBlank'], self::pairs((new DefaultValidator())->validate($a)));
    }

    public function testMaxErrorsTruncates(): void {
        $m = new VManyErrors();
        for ($i = 0; $i < 10; $i++) {
            $m->items[] = new VItem('');
        }
        $run = (new DefaultValidator(null, 3))->validateObjectRun($m, [], 'body', DefaultValidator::PHASE_ALL);
        $this->assertSame(3, count($run->getViolations()));
        $this->assertTrue($run->isTruncated());
        $this->assertTrue($run->exception()->isTruncated());

        $exact = new VManyErrors();
        $exact->items = [new VItem(''), new VItem('')];
        $run = (new DefaultValidator(null, 2))->validateObjectRun($exact, [], 'body', DefaultValidator::PHASE_ALL);
        $this->assertFalse($run->isTruncated(), 'exactly maxErrors is not truncated');
    }

    public function testMaxDepthViolation(): void {
        $head = new VNode();
        $cur = $head;
        for ($i = 0; $i < 5; $i++) {
            $cur->next = new VNode();
            $cur = $cur->next;
        }
        $v = (new DefaultValidator(null, 50, 2))->validate($head);
        $this->assertSame(['next.next.next:Valid.depth'], self::pairs($v));
        $this->assertSame([], (new DefaultValidator(null, 50, 16))->validate($head));
    }

    public function testMaxElementsViolation(): void {
        $o = new VOrder();
        for ($i = 0; $i < 5; $i++) {
            $o->items[] = new VItem('ok');
        }
        $v = (new DefaultValidator(null, 50, 16, 3))->validate($o);
        $this->assertSame(['items:Valid.size'], self::pairs($v));
        $this->assertSame([], (new DefaultValidator(null, 50, 16, 5))->validate($o));
    }

    public function testGroupsSelectConstraints(): void {
        $g = new VGroupDto();
        $validator = new DefaultValidator();
        $this->assertSame(['always:NotBlank'], self::pairs($validator->validate($g)));
        $this->assertSame(['onCreate:NotBlank'], self::pairs($validator->validate($g, ['create'])));
        $this->assertSame(['always:NotBlank', 'onCreate:NotBlank'], self::pairs($validator->validate($g, ['Default', 'create'])));
    }

    public function testExternalJsonNameUsedAsField(): void {
        $a = new VAddress();
        $a->street = 'x';
        $a->zipCode = 'bad';
        $this->assertSame(['zip:Pattern'], self::pairs((new DefaultValidator())->validate($a)));
    }

    public function testMessagesNeverContainValue(): void {
        $sentinel = 'SENTINEL_9f3a';
        $u = new VCreateUser();
        $u->username = $sentinel . '!';
        $u->email = $sentinel;
        $a = new VAddress();
        $a->zipCode = $sentinel;
        $u->addresses = [$a];
        $v = (new DefaultValidator())->validate($u);
        $this->assertTrue(count($v) >= 3);
        foreach ($v as $x) {
            foreach ([$x->field, $x->code, $x->message, $x->in] as $s) {
                $this->assertFalse(str_contains($s, $sentinel), $s);
            }
        }
        $this->assertFalse(str_contains(DefaultValidator::summarize($v), $sentinel));
    }

    public function testCustomConstraintGetsApplicationContext(): void {
        VUsernameAvailable::$calls = [];
        VUsernameAvailable::$seenAppCtx = null;
        $ctx = new McpTestCtx();
        $s = new VSignup();
        $s->username = 'taken';
        $v = (new DefaultValidator($ctx))->validate($s);
        $this->assertSame(['username:UsernameAvailable'], self::pairs($v));
        $this->assertSame('is already taken', $v[0]->message);
        $this->assertTrue(VUsernameAvailable::$seenAppCtx === $ctx);
        $this->assertSame(['username'], VUsernameAvailable::$calls);
    }

    public function testInheritedAndTraitProperties(): void {
        $c = new VChildDto();
        $this->assertSame(['own:Length', 'fromTrait:NotBlank', 'inherited:NotNull', 'secret:NotBlank'],
            self::pairs((new DefaultValidator())->validate($c)));
    }

    public function testPhaseSplit(): void {
        VUsernameAvailable::$calls = [];
        $s = new VSignup();
        $s->username = 'taken';
        $validator = new DefaultValidator();
        $this->assertSame([], $validator->validateObjectRun($s, [], 'body', DefaultValidator::PHASE_BUILTIN)->getViolations());
        $this->assertSame([], VUsernameAvailable::$calls, 'built-in phase never runs custom constraints');
        $s->username = '';
        $this->assertSame(['username:NotBlank'],
            self::pairs($validator->validateObjectRun($s, [], 'body', DefaultValidator::PHASE_BUILTIN)->getViolations()));
        $this->assertSame([], VUsernameAvailable::$calls);
    }

    public function testAssertValidThrows(): void {
        $this->assertThrows(ConstraintViolationException::class, fn() => (new DefaultValidator())->assertValid($this->badUser()));
    }
}
