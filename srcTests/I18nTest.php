<?php
declare(strict_types=1);

namespace winterBootTests;

use dev\winterframework\core\context\WinterPropertyContext;
use dev\winterframework\exception\code\ErrorCodeCatalog;
use dev\winterframework\exception\InvalidSyntaxException;
use dev\winterframework\i18n\AcceptHeaderLocaleResolver;
use dev\winterframework\i18n\BundleLoader;
use dev\winterframework\i18n\BundleMessageSource;
use dev\winterframework\i18n\I18nConfig;
use dev\winterframework\i18n\Locale;
use dev\winterframework\i18n\LocaleContext;
use dev\winterframework\i18n\LocaleResolver;
use dev\winterframework\validation\constraints\Length;
use dev\winterframework\validation\constraints\NotBlank;
use dev\winterframework\validation\constraints\Range;
use dev\winterframework\validation\constraints\Size;
use dev\winterframework\validation\DefaultValidator;
use dev\winterframework\web\http\HttpHeaders;
use dev\winterframework\web\http\HttpRequest;
use dev\winterframework\web\http\InternalHttpRequest;
use winterBootTests\fixtures\i18napp\I18nApp;
use winterBootTests\Support\AppBoot;
use winterBootTests\Support\TestCase;

/** winter.i18n (doc 15 slice B2, 2.4+): locales, bundles and translated error bodies. */
final class I18nTest extends TestCase {

    private const ON = "    i18n:\n        enabled: true\n        supportedLocales: [en, de, fr-CA]\n";

    private const DE = <<<'YML'
WINTER-WEB-0010: 'Pflichtparameter „{name}“ fehlt'
WINTER-WEB-0010.title: 'Ungültige Anfrage'
WINTER-WEB-0011: 'Parameter {name} hat {secret}'
WINTER-WEB-0001: 'Kein Endpunkt für {method} {path}'
WINTER-RETRY-0002: 'Dienst überlastet'
WINTER-WEB-0012: 'Kein gültiges JSON: {reason}'
constraint:
  NotBlank: 'darf nicht leer sein'
  Length: 'Länge muss zwischen {min} und {max} liegen'
  Range:
    max: 'höchstens {max}'
app.city.required: 'Stadt fehlt'
YML;

    private static function get(string $uri, array $headers = []): array {
        return ['method' => 'GET', 'uri' => $uri, 'headers' => $headers, 'ip' => '10.0.0.1'];
    }

    private static function post(string $uri, array $json, array $headers = []): array {
        return ['method' => 'POST', 'uri' => $uri, 'body' => json_encode($json),
            'headers' => $headers + ['Content-Type' => 'application/json'], 'ip' => '10.0.0.1'];
    }

    private static function props(array $values): WinterPropertyContext {
        $dir = sys_get_temp_dir() . '/wb-i18n-' . bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents($dir . '/application.yml', "winter:\n    i18n:\n" . implode('', array_map(
            fn($k, $v) => '        ' . $k . ': ' . $v . "\n", array_keys($values), $values)));
        try {
            return new WinterPropertyContext([$dir], null);
        } finally {
            unlink($dir . '/application.yml');
            rmdir($dir);
        }
    }

    public function testLocaleParsingAndFallbacks(): void {
        $this->assertSame('de-AT', Locale::parse('DE-at')->toTag());
        $this->assertSame('de_AT', Locale::parse('de_at')->toFileSuffix());
        $this->assertSame('zh-Hant-TW', Locale::parse('zh-hant-tw')->toTag());
        $this->assertSame(['de-Latn-AT', 'de-Latn', 'de-AT', 'de'],
            array_map('strval', Locale::parse('de-Latn-AT')->fallbacks()));
        foreach (['', 'x', 'de-CH-1996', 'en-US-x-private', '../etc', 'de/AT', str_repeat('a', 40)] as $bad) {
            $this->assertSame(null, Locale::parse($bad), $bad);
        }
    }

    public function testAcceptLanguageFailsClosed(): void {
        $supported = [Locale::parse('en'), Locale::parse('de'), Locale::parse('fr-CA')];
        $r = new AcceptHeaderLocaleResolver($supported, 256, 3);
        $this->assertSame($supported[1], $r->fromHeader('fr;q=0.5, de-AT;q=0.9, en;q=0.8'), 'highest q, de-AT falls back to de');
        $this->assertSame($supported[2], $r->fromHeader('fr-CA'));
        $this->assertSame(null, $r->fromHeader('fr'), 'fr is not supported (fr-CA is more specific)');
        $this->assertSame($supported[0], $r->fromHeader('de;q=0, *, en'), 'q=0 and * skipped');
        $this->assertSame($supported[0], $r->fromHeader('en, de'), 'equal q keeps header order');
        $this->assertSame(null, $r->fromHeader('xx, yy, zz, de'), 'only the first maxEntries ranges count');
        $this->assertSame(null, $r->fromHeader('de, ' . str_repeat('a', 300)), 'an over-long header is ignored, not cut');
        $this->assertSame(null, $r->fromHeader('de;q=2, <script>'), 'malformed ranges are skipped');
    }

    public function testConfigValidation(): void {
        $c = I18nConfig::fromProperties(self::props(['enabled' => 'true', 'defaultLocale' => 'de', 'supportedLocales' => '[en-us]']));
        $this->assertSame(['de', 'en-US'], array_map('strval', $c->getSupportedLocales()), 'default included, canonical');
        foreach ([
            [['unknown' => '1'], 'WINTER-I18N-0001'],
            [['defaultLocale' => "'de-CH-1996'"], 'WINTER-I18N-0002'],
            [['supportedLocales' => '[en, "x!"]'], 'WINTER-I18N-0002'],
            [['resolvers' => '[cookie]'], 'WINTER-I18N-0001'],
            [['directory' => "'../etc'"], 'WINTER-I18N-0001'],
        ] as [$values, $code]) {
            try {
                I18nConfig::fromProperties(self::props($values));
                $this->fail('accepted ' . json_encode($values));
            } catch (InvalidSyntaxException $e) {
                $this->assertSame($code, $e->getWinterErrorCode()->value, json_encode($values));
            }
        }
    }

    public function testBundlesMergeAndChecks(): void {
        $base = sys_get_temp_dir() . '/wb-bundles-' . bin2hex(random_bytes(4));
        foreach (['a/i18n', 'b/i18n'] as $d) {
            mkdir($base . '/' . $d, 0700, true);
        }
        file_put_contents($base . '/a/i18n/messages.yml', "greeting: 'Hello'\n");
        file_put_contents($base . '/a/i18n/messages_de.yml', self::DE);
        file_put_contents($base . '/b/i18n/messages_de.yml', "app.city.required: 'Ort fehlt'\n");
        try {
            $config = new I18nConfig(true, Locale::parse('en'), [Locale::parse('en'), Locale::parse('de-AT')]);
            $bundles = BundleLoader::load($config, [$base . '/a', $base . '/b'], new ErrorCodeCatalog());
            $this->assertSame('Ort fehlt', $bundles['de']['app.city.required'], 'a later directory overrides');
            $this->assertSame('darf nicht leer sein', $bundles['de']['constraint.NotBlank'], 'nested keys flattened');
            $this->assertFalse(isset($bundles['de']['WINTER-WEB-0011']), 'an extra placeholder drops the translation');
            $this->assertSame('Hello', $bundles['en']['greeting']);

            $m = new BundleMessageSource($config, fn() => $bundles);
            $deAt = Locale::parse('de-AT');
            $this->assertSame(['Pflichtparameter „{x}“ fehlt', 'de'],
                [$m->translate('WINTER-WEB-0010', ['name' => '{x}'], $deAt)[0], (string)$m->translate('WINTER-WEB-0010', [], $deAt)[1]],
                'single pass: an argument is never expanded');
            $this->assertSame('Hello', $m->getMessage('greeting', [], $deAt), 'falls back to the default locale');
            $this->assertSame(null, $m->translate('nope', [], $deAt));
            $this->assertSame('n=2.5 b=true', $m->getMessage('nope', ['n' => 2.5, 'b' => true], $deAt, 'n={n} b={b}'));

            file_put_contents($base . '/b/i18n/messages_de.yml', "'bad key!': x\n");
            try {
                BundleLoader::load($config, [$base . '/b'], null);
                $this->fail('bad key accepted');
            } catch (InvalidSyntaxException $e) {
                $this->assertSame('WINTER-I18N-0003', $e->getWinterErrorCode()->value);
                $this->assertFalse(str_contains($e->getMessage(), $base), 'no directory in the message');
            }
            file_put_contents($base . '/b/i18n/messages_de.yml', "- a\n- b\n");
            try {
                BundleLoader::load($config, [$base . '/b'], null);
                $this->fail('list accepted');
            } catch (InvalidSyntaxException $e) {
                $this->assertSame('WINTER-I18N-0003', $e->getWinterErrorCode()->value);
            }
        } finally {
            exec('rm -rf ' . escapeshellarg($base));
        }
    }

    public function testLocaleContextIsLazyAndCachedOnTheRequest(): void {
        $req = fn(string $lang) => new InternalHttpRequest(new McpStubRequest(), 'GET', '/x', [], [], '', '',
            self::headers(['Accept-Language' => $lang]));
        $off = new LocaleContext(new I18nConfig(false, Locale::parse('en'), [Locale::parse('en'), Locale::parse('de')]));
        $r = $req('de');
        $this->assertSame('en', $off->forRequest($r)->toTag(), 'i18n off: always the default');
        $this->assertSame(null, $r->getAttribute(LocaleContext::REQUEST_ATTRIBUTE), 'nothing resolved or stored');

        $on = new LocaleContext(new I18nConfig(true, Locale::parse('en'), [Locale::parse('en'), Locale::parse('de')]));
        $r = $req('de-CH');
        $this->assertSame('de', $on->forRequest($r)->toTag());
        $this->assertSame($on->forRequest($r), $r->getAttribute(LocaleContext::REQUEST_ATTRIBUTE));
        $this->assertSame('en', $on->current()->toTag(), 'no current request: the default');

        $custom = new LocaleContext(new I18nConfig(true, Locale::parse('en'), [Locale::parse('en')]),
            new class implements LocaleResolver {
                public function resolve(HttpRequest $request): ?Locale {
                    return Locale::parse('ja');
                }
            });
        $this->assertSame('en', $custom->forRequest($req('ja'))->toTag(), 'an unsupported resolver answer means the default');
    }

    public function testViolationMessageKeys(): void {
        $this->assertSame(['constraint.NotBlank', ['name' => 'a']], DefaultValidator::messageKey(new NotBlank(), 'a'));
        $this->assertSame([null, ['name' => 'a']], DefaultValidator::messageKey(new NotBlank(message: 'own'), 'a'));
        $this->assertSame(['app.k', ['name' => 'a']], DefaultValidator::messageKey(new NotBlank(message: '{app.k}'), 'a'));
        $this->assertSame(['constraint.Length', ['name' => 'n', 'min' => 3, 'max' => 8]],
            DefaultValidator::messageKey(new Length(3, 8), 'n'));
        $this->assertSame(null, DefaultValidator::messageKey(new Length(3, 8, 'too short'), 'n')[0]);
        $this->assertSame('length must be between {min} and {max}', (new Length(3, 8))->getMessage(), 'English unchanged');
        // One-sided bounds have their own keys, so "between {min} and {max}" never meets a missing bound.
        $this->assertSame('constraint.Length.min', DefaultValidator::messageKey(new Length(min: 3), 'n')[0]);
        $this->assertSame('constraint.Length.max', DefaultValidator::messageKey(new Length(max: 9), 'n')[0]);
        $this->assertSame('constraint.Range.max', DefaultValidator::messageKey(new Range(max: 5), 'n')[0]);
        $this->assertSame('constraint.Range', DefaultValidator::messageKey(new Range(1, 5), 'n')[0]);
        $this->assertSame('constraint.Size.min', DefaultValidator::messageKey(new Size(min: 1), 'n')[0]);
    }

    public function testTranslatedErrorBodiesInARealBoot(): void {
        $de = ['Accept-Language' => 'de-DE, en;q=0.5'];
        [$missing, $plain, $conflict, $signup, $locale] = AppBoot::run(I18nApp::class, self::ON, [
            self::get('/i18n/q', $de),
            self::get('/i18n/q', ['Accept-Language' => 'ja']),
            self::get('/i18n/conflict', $de),
            self::post('/i18n/signup', ['name' => '', 'nick' => 'ab', 'city' => '', 'street' => ''], $de),
            self::get('/i18n/locale', $de),
        ], '', ['i18n/messages_de.yml' => self::DE]);

        $this->assertSame(400, $missing['status'], json_encode($missing));
        $this->assertSame('Pflichtparameter „n“ fehlt', $missing['body']['error']);
        $this->assertSame('Bad Request', $missing['body']['message'], 'the reason phrase stays English');
        $this->assertSame('WINTER-WEB-0010', $missing['body']['code']);
        $this->assertSame('de', $missing['headers']['Content-Language'] ?? null);
        $this->assertTrue(str_contains($missing['headers']['Vary'] ?? '', 'Accept-Language'));

        $this->assertSame('Bad Request: parameter "n" is required.', $plain['body']['error'], 'no bundle: the old text');
        $this->assertFalse(isset($plain['headers']['Content-Language']));
        $this->assertTrue(str_contains($plain['headers']['Vary'] ?? '', 'Accept-Language'), 'the answer still depended on the header');

        $this->assertSame('Already there', $conflict['body']['error'], 'an uncoded app exception is never translated');

        $byField = array_column($signup['body']['errors'], 'message', 'field');
        $this->assertSame('darf nicht leer sein', $byField['name']);
        $this->assertSame('Länge muss zwischen 3 und 8 liegen', $byField['nick']);
        $this->assertSame('Stadt fehlt', $byField['city']);
        $this->assertSame('own text', $byField['street'], 'an own message is never translated');
        $this->assertSame('de', $signup['headers']['Content-Language'] ?? null);

        $this->assertSame('de', $locale['body']['locale'], 'LocaleContext::current() in a controller');
    }

    public function testRequestArgsAndIncompleteTranslations(): void {
        $de = ['Accept-Language' => 'de'];
        [$notFound, $badJson] = AppBoot::run(I18nApp::class, self::ON, [
            self::get('/i18n/nope%0Ax?q=secret', $de),
            ['method' => 'POST', 'uri' => '/i18n/signup', 'body' => '{bad', 'headers' => $de + ['Content-Type' => 'application/json'], 'ip' => '10.0.0.1'],
        ], '', ['i18n/messages_de.yml' => self::DE]);
        $this->assertSame(404, $notFound['status']);
        $this->assertSame('Kein Endpunkt für GET /i18n/nope%0Ax', $notFound['body']['error'], 'normalized method, percent-encoded path, no query');
        $this->assertSame(400, $badJson['status']);
        $this->assertFalse(str_contains((string)$badJson['body']['error'], '{reason}'), 'a translation missing its args is not used');
        $this->assertFalse(isset($badJson['headers']['Content-Language']));
    }

    public function testProblemModeTranslatesBeforeTheCustomizer(): void {
        $de = ['Accept-Language' => 'de'];
        [$missing, $signup, $authored] = AppBoot::run(I18nApp::class,
            self::ON . "    web:\n        problemdetails:\n            enabled: true\n", [
            self::get('/i18n/q', $de),
            self::post('/i18n/signup', ['name' => '', 'nick' => 'abcdef', 'city' => 'x', 'street' => 'y'], $de),
            self::get('/i18n/authored', $de),
        ], '', ['i18n/messages_de.yml' => self::DE]);
        $this->assertSame('Ungültige Anfrage', $missing['body']['title']);
        $this->assertSame('Pflichtparameter „n“ fehlt', $missing['body']['detail']);
        $this->assertSame('Pflichtparameter „n“ fehlt', $missing['body']['seenDetail'], 'the customizer sees the translation');
        $this->assertSame('de', $missing['headers']['Content-Language'] ?? null);
        $this->assertSame('darf nicht leer sein', array_column($signup['body']['errors'], 'message', 'field')['name']);
        $this->assertSame('Balance too low', $authored['body']['detail'], 'an authored problem is never translated');
        $this->assertSame('Insufficient funds', $authored['body']['title']);
        $this->assertFalse(isset($authored['headers']['Content-Language']));
    }

    public function testDeliberateRejectionIsTranslated(): void {
        $config = new I18nConfig(true, Locale::parse('en'), [Locale::parse('en'), Locale::parse('de')]);
        $messages = new BundleMessageSource($config, fn() => ['de' => ['WINTER-RETRY-0002' => 'Dienst überlastet']]);
        $localizer = new \dev\winterframework\core\web\error\ErrorLocalizer($messages, new LocaleContext($config));
        $t = new \dev\winterframework\resilience\concurrent\ConcurrencyLimitExceededException('orders', 2);
        $coded = \dev\winterframework\core\web\error\ErrorCodeBody::resolve(503, $t);
        $this->assertSame('Dienst überlastet', $localizer->message($coded, $t, Locale::parse('de'))[0]);
        $boom = \dev\winterframework\core\web\error\ErrorCodeBody::resolve(500, new \RuntimeException('x'), null, false);
        $this->assertSame(null, $localizer->message($boom, null, Locale::parse('de')), 'an unexpected 5xx is never translated');
    }

    public function testI18nOffChangesNothing(): void {
        [$missing] = AppBoot::run(I18nApp::class, '', [self::get('/i18n/q', ['Accept-Language' => 'de'])], '',
            ['i18n/messages_de.yml' => self::DE]);
        $this->assertSame('Bad Request: parameter "n" is required.', $missing['body']['error']);
        $this->assertFalse(isset($missing['headers']['Content-Language']) || isset($missing['headers']['Vary']));
    }

    public function testBrokenBundleStopsStartup(): void {
        $f = AppBoot::failure(I18nApp::class, self::ON, '', ['i18n/messages_de.yml' => "'bad key!': x\n"]);
        $this->assertSame('WINTER-I18N-0003', $f['code'], json_encode($f));
    }

    private static function headers(array $h): HttpHeaders {
        $out = new HttpHeaders();
        foreach ($h as $k => $v) {
            $out->add($k, $v);
        }
        return $out;
    }
}
