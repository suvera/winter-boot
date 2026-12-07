<?php
declare(strict_types=1);

namespace winterBootTests\swoole;

use winterBootTests\fixtures\i18napp\I18nApp;
use winterBootTests\swoole\support\FixtureServer;

/**
 * winter.i18n in a real two-worker server (doc 15 slice B2): bundles are
 * read once in the master before the fork, and the locale is per request.
 */
class I18nSwooleTest {

    private function check(bool $ok, string $message): void {
        if (!$ok) {
            throw new \Exception($message);
        }
    }

    public function testWorkersAnswerFromBundlesLoadedBeforeTheFork(): void {
        $s = new FixtureServer('', "    i18n:\n        enabled: true\n        supportedLocales: [en, de]", 2, I18nApp::class);
        $s->withFile('i18n/messages_de.yml', "WINTER-WEB-0010: 'Pflichtparameter „{name}“ fehlt'\n");
        $s->start();
        try {
            // Gone after startup: workers must not read bundles themselves.
            unlink(sys_get_temp_dir() . '/wb-fixture-' . getmypid() . '-' . $s->port . '/i18n/messages_de.yml');
            for ($i = 0; $i < 8; $i++) {
                $german = $i % 2 === 0;
                $r = $s->http('GET', '/i18n/q', ['Accept-Language' => $german ? 'de-AT' : 'en']);
                $body = json_decode($r['body'], true);
                $this->check($r['status'] === 400, 'status ' . $r['status'] . "\n" . $s->log());
                $want = $german ? 'Pflichtparameter „n“ fehlt' : 'Bad Request: parameter "n" is required.';
                $this->check(($body['error'] ?? null) === $want, "request $i: " . $r['body']);
                $lang = $r['headers']['content-language'] ?? $r['headers']['Content-Language'] ?? null;
                $this->check($lang === ($german ? 'de' : null), "request $i Content-Language " . var_export($lang, true));
            }
        } finally {
            $s->stop();
        }
    }
}
