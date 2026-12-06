<?php

declare(strict_types=1);

namespace winterBootTests;

require_once __DIR__ . '/fixtures/validation/ValidationFixtures.php';

use ArrayObject;
use dev\winterframework\exception\InvalidSyntaxException;
use dev\winterframework\validation\Constraint;
use dev\winterframework\validation\ConstraintContext;
use dev\winterframework\validation\ConstraintViolationException;
use dev\winterframework\validation\constraints\Email;
use dev\winterframework\validation\constraints\Length;
use dev\winterframework\validation\constraints\NotBlank;
use dev\winterframework\validation\constraints\NotEmpty;
use dev\winterframework\validation\constraints\NotNull;
use dev\winterframework\validation\constraints\Pattern;
use dev\winterframework\validation\constraints\Range;
use dev\winterframework\validation\constraints\Size;
use dev\winterframework\validation\DefaultValidator;
use dev\winterframework\validation\meta\ConstraintMetadataRegistry;
use dev\winterframework\type\StringList;
use winterBootTests\Fixtures\Validation\VBadCodeDto;
use winterBootTests\Fixtures\Validation\VReusedCodeDto;
use winterBootTests\Fixtures\Validation\VUninit;
use winterBootTests\Support\TestCase;

/**
 * The built-in constraint attributes (2.4+): null rules, UTF-8 lengths,
 * numeric ranges, and Pattern's whole-value matching.
 */
final class ValidationConstraintsTest extends TestCase {

    private function ctx(): ConstraintContext {
        return new ConstraintContext(null, null, null, 'f');
    }

    private function ok(Constraint $c, mixed $value): bool {
        return $c->isValid($value, $this->ctx());
    }

    public function testExceptionIs400WithConstantMessage(): void {
        $e = new ConstraintViolationException([]);
        $this->assertSame(400, $e->getStatus()->getValue());
        $this->assertSame('Validation failed', $e->getMessage());
        $this->assertFalse($e->isTruncated());
    }

    public function testNotNullRejectsNullAndUninitialized(): void {
        $this->assertFalse($this->ok(new NotNull(), null));
        $this->assertTrue($this->ok(new NotNull(), ''));
        $this->assertTrue($this->ok(new NotNull(), 0));
        $v = (new DefaultValidator())->validate(new VUninit());
        $this->assertSame(1, count($v));
        $this->assertSame('name', $v[0]->field);
        $this->assertSame('NotNull', $v[0]->code);
    }

    public function testNotBlankRejectsWhitespaceOnlyUnicode(): void {
        $c = new NotBlank();
        $this->assertFalse($this->ok($c, null));
        $this->assertFalse($this->ok($c, ''));
        $this->assertFalse($this->ok($c, " \t\n"));
        $this->assertFalse($this->ok($c, "\u{00A0}\u{2003}"), 'Unicode spaces are blank');
        $this->assertFalse($this->ok($c, "\xC3\x28"), 'invalid UTF-8 is a violation');
        $this->assertTrue($this->ok($c, ' a '));
        $this->assertTrue($this->ok($c, 0), 'non-strings pass when not null');
    }

    public function testNotEmptyCountable(): void {
        $c = new NotEmpty();
        $this->assertFalse($this->ok($c, null));
        $this->assertFalse($this->ok($c, ''));
        $this->assertFalse($this->ok($c, []));
        $this->assertFalse($this->ok($c, new ArrayObject([])));
        $this->assertTrue($this->ok($c, new ArrayObject([1])));
        $this->assertTrue($this->ok($c, ' '));
        $this->assertTrue($this->ok($c, [0]));
    }

    public function testLengthCountsCharactersNotBytes(): void {
        $c = new Length(min: 2, max: 3);
        $this->assertTrue($this->ok($c, 'äöü'), '3 characters, 6 bytes');
        $this->assertFalse($this->ok($c, 'äöüß'));
        $this->assertFalse($this->ok($c, 'a'));
        $this->assertTrue($this->ok($c, null));
        $this->assertFalse($this->ok($c, 12), 'non-strings are a violation');
        $this->assertSame('length must be between {min} and {max}', $c->getMessage());
        $this->assertSame('length must be between 2 and 3', $c->renderMessage('x'));
        $this->assertSame('length must be at most 5', (new Length(max: 5))->renderMessage('x'));
        $this->assertSame('length must be at least 1', (new Length(min: 1))->renderMessage('x'));
        $this->assertThrows(InvalidSyntaxException::class, fn() => new Length(min: 3, max: 2));
    }

    public function testLengthRejectsInvalidUtf8(): void {
        $this->assertFalse($this->ok(new Length(max: 10), "ab\xFF"));
    }

    public function testSizeOnArrayListAndArray(): void {
        $c = new Size(min: 1, max: 2);
        $this->assertTrue($this->ok($c, [1]));
        $this->assertFalse($this->ok($c, []));
        $this->assertFalse($this->ok($c, [1, 2, 3]));
        $this->assertTrue($this->ok($c, StringList::ofValues('a', 'b')));
        $this->assertFalse($this->ok($c, StringList::ofValues('a', 'b', 'c')));
        $this->assertFalse($this->ok($c, 'ab'), 'strings are not counted');
        $this->assertTrue($this->ok($c, null));
    }

    public function testRangeAcceptsNumericStringRejectsNonNumeric(): void {
        $c = new Range(min: 1, max: 10);
        $this->assertTrue($this->ok($c, 5));
        $this->assertTrue($this->ok($c, '5'));
        $this->assertTrue($this->ok($c, '10'));
        $this->assertFalse($this->ok($c, '11'));
        $this->assertFalse($this->ok($c, 'abc'));
        $this->assertFalse($this->ok($c, ' 5'));
        $this->assertFalse($this->ok($c, true));
        $this->assertFalse($this->ok($c, NAN));
        $this->assertFalse($this->ok($c, INF));
        $this->assertTrue($this->ok($c, null));
        $this->assertSame('must be between 1 and 10', $c->renderMessage('x'));
        $this->assertSame('must be greater than or equal to 1', (new Range(min: 1))->renderMessage('x'));
    }

    public function testRangeFloatBounds(): void {
        $c = new Range(min: 0.01);
        $this->assertTrue($this->ok($c, 0.01));
        $this->assertFalse($this->ok($c, 0.009));
        $this->assertFalse($this->ok($c, 0));
        $this->assertSame('must be greater than or equal to 0.01', $c->renderMessage('x'));
    }

    public function testEmailRejectsOver254Bytes(): void {
        $c = new Email();
        $this->assertTrue($this->ok($c, 'a@example.com'));
        $this->assertFalse($this->ok($c, 'not-an-email'));
        $this->assertFalse($this->ok($c, ''));
        $long = str_repeat('a', 60) . '@' . str_repeat('b', 60) . '.' . str_repeat('c', 60) . '.' . str_repeat('d', 60) . '.' . str_repeat('e', 20) . '.com';
        $this->assertTrue(strlen($long) > 254);
        $this->assertFalse($this->ok($c, $long));
        $this->assertTrue($this->ok($c, null));
    }

    public function testPatternFullMatchAndRepeatable(): void {
        $c = new Pattern('/[A-Z]{3}-\d{4}/');
        $this->assertTrue($this->ok($c, 'ABC-1234'));
        $this->assertFalse($this->ok($c, 'xABC-1234'), 'no partial match without developer anchors');
        $this->assertFalse($this->ok($c, 'ABC-12345'));
        $flags = (new \ReflectionClass(Pattern::class))->getAttributes(\Attribute::class)[0]->newInstance()->flags;
        $this->assertTrue(($flags & \Attribute::IS_REPEATABLE) !== 0);
        $this->assertSame('has an invalid format', $c->getMessage());
        $this->assertFalse(str_contains($c->renderMessage('x'), 'A-Z'), 'regex never shown');
    }

    public function testPatternRejectsTrailingNewline(): void {
        $this->assertSame(1, preg_match('/^\d{5}$/', "12345\n"), 'plain preg_match accepts it');
        $c = new Pattern('/^\d{5}$/');
        $this->assertFalse($this->ok($c, "12345\n"));
        $this->assertTrue($this->ok($c, '12345'));
    }

    public function testPatternAlternationNeedsWholeValue(): void {
        $c = new Pattern('/a|ab/');
        $this->assertTrue($this->ok($c, 'ab'));
        $this->assertTrue($this->ok($c, 'a'));
        $this->assertFalse($this->ok($c, 'abc'));
    }

    public function testPatternExtendedModeTrailingComment(): void {
        $c = new Pattern("/ \\d{3}  # three digits/x");
        $this->assertTrue($this->ok($c, '123'));
        $this->assertFalse($this->ok($c, '1234'));
    }

    public function testPatternBracketDelimiters(): void {
        $this->assertTrue($this->ok(new Pattern('{a{2}}'), 'aa'));
        $this->assertFalse($this->ok(new Pattern('{a{2}}'), 'aaa'));
        $this->assertTrue($this->ok(new Pattern('((a)b)'), 'ab'));
        $this->assertTrue($this->ok(new Pattern('<a>i'), 'A'));
        $this->assertSame('{\A(?:a{2})\z}', Pattern::anchor('{a{2}}'));
        $this->assertSame('/\A(?:a\/b)\z/', Pattern::anchor('/a\/b/'));
        $this->assertTrue($this->ok(new Pattern('/a\/b/'), 'a/b'));
    }

    public function testPatternLeadingVerbsHoisted(): void {
        $this->assertSame('/(*UTF)\A(?:abc)\z/', Pattern::anchor('/(*UTF)abc/'));
        $this->assertSame('/(*UTF)(*LIMIT_MATCH=1000)\A(?:abc)\z/u', Pattern::anchor('/(*UTF)(*LIMIT_MATCH=1000)abc/u'));
        $this->assertTrue($this->ok(new Pattern('/(*UTF)(*UCP)\w+/u'), 'äbc'));
    }

    public function testPatternRejectsNonString(): void {
        $c = new Pattern('/\d+/');
        $this->assertFalse($this->ok($c, 123));
        $this->assertTrue($this->ok($c, null));
    }

    public function testPatternBacktrackLimitIsViolationNotError(): void {
        $c = new Pattern('/(a+)+b/');
        $old = ini_get('pcre.backtrack_limit');
        $oldJit = ini_get('pcre.jit');
        ini_set('pcre.backtrack_limit', '100');
        ini_set('pcre.jit', '0');
        try {
            $this->assertFalse($this->ok($c, str_repeat('a', 40) . 'c'));
            $this->assertFalse($this->ok(new Pattern('/./u'), "\xFF"), 'invalid UTF-8 under /u');
        } finally {
            ini_set('pcre.backtrack_limit', (string)$old);
            ini_set('pcre.jit', (string)$oldJit);
        }
    }

    public function testNullPassesNonNullConstraints(): void {
        foreach ([new Length(max: 1), new Size(max: 1), new Range(max: 1), new Email(), new Pattern('/x/')] as $c) {
            $this->assertTrue($this->ok($c, null), $c::class);
        }
    }

    public function testInvalidPatternFailsAtInit(): void {
        $this->assertThrows(InvalidSyntaxException::class, fn() => new Pattern('/(unclosed/'));
        $this->assertThrows(InvalidSyntaxException::class, fn() => new Pattern('abc'));
        $this->assertThrows(InvalidSyntaxException::class, fn() => new Pattern('/abc/e'));
        $this->assertThrows(InvalidSyntaxException::class, fn() => new Pattern('/abc'));
        $this->assertThrows(InvalidSyntaxException::class, fn() => new Pattern(''));
    }

    public function testCodesMatchDocumentedSet(): void {
        $codes = [];
        foreach ([new NotNull(), new NotBlank(), new NotEmpty(), new Length(), new Size(), new Range(), new Email(), new Pattern('/x/')] as $c) {
            $this->assertTrue(in_array($c->getCode(), DefaultValidator::BUILTIN_CODES, true), $c->getCode());
            $this->assertTrue(DefaultValidator::isBuiltin($c));
            $this->assertTrue((new \ReflectionClass($c))->isFinal(), $c::class . ' must be final');
            $codes[] = $c->getCode();
        }
        $this->assertSame(['NotNull', 'NotBlank', 'NotEmpty', 'Length', 'Size', 'Range', 'Email', 'Pattern'], $codes);
    }

    public function testCustomCodeValidatedAtBoot(): void {
        ConstraintMetadataRegistry::clear();
        $this->assertThrows(InvalidSyntaxException::class, fn() => ConstraintMetadataRegistry::forClass(VBadCodeDto::class));
        $this->assertThrows(InvalidSyntaxException::class, fn() => ConstraintMetadataRegistry::forClass(VReusedCodeDto::class));
        ConstraintMetadataRegistry::clear();
    }

    public function testContractHasNoValueParameter(): void {
        $ref = new \ReflectionClass(Constraint::class);
        $this->assertSame(0, $ref->getMethod('getCode')->getNumberOfParameters());
        $this->assertSame(0, $ref->getMethod('getMessage')->getNumberOfParameters());
        $this->assertSame(0, $ref->getMethod('getGroups')->getNumberOfParameters());
    }

    public function testValueIsNeverAPlaceholder(): void {
        $c = new Length(max: 1, message: '{value} {name} {min}-{max}');
        $this->assertSame('{value} f 0-1', $c->renderMessage('f'));
    }
}
