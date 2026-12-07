<?php

declare(strict_types=1);

namespace winterBootTests\Support;

/**
 * Boots a fixture app in a subprocess (boot mutates process statics) with
 * a temporary application.yml, dispatches requests in-process and returns
 * the results, or the startup failure.
 */
final class AppBoot {
    private function __construct() {
    }

    /** @return array<int, array{status: int, body: mixed, headers: array<string, string>, events: string[]}> */
    /** @param string $serverYml lines inside "server:", indented 4 spaces */
    /** @param array<string, string> $files extra files of the config directory: relative path => content */
    public static function run(string $appClass, string $yml, array $requests, string $serverYml = '', array $files = []): array {
        $out = self::exec($appClass, $yml, $requests, $serverYml, $files);
        if (preg_match('/^RESULT (.*)$/m', $out, $m) !== 1) {
            throw new AssertionFailed('boot failed: ' . substr($out, -3000));
        }
        return json_decode($m[1], true);
    }

    /** @return array{class: string, message: string, code: string} */
    public static function failure(string $appClass, string $yml, string $serverYml = '', array $files = []): array {
        $out = self::exec($appClass, $yml, [], $serverYml, $files);
        if (preg_match('/^BOOTFAIL (.*)$/m', $out, $m) !== 1) {
            throw new AssertionFailed('boot did not fail: ' . substr($out, -3000));
        }
        return json_decode($m[1], true);
    }

    public static function exec(string $appClass, string $yml, array $requests, string $serverYml = '', array $files = []): string {
        $dir = sys_get_temp_dir() . '/wb-app-' . getmypid() . '-' . bin2hex(random_bytes(4));
        mkdir($dir, 0700);
        file_put_contents($dir . '/application.yml', "server:\n    port: 0\n" . $serverYml . "winter:\n    application:\n"
            . "        name: fixture\n        id: fixture\n        version: 1.0.0\n" . $yml);
        file_put_contents($dir . '/logger.yml', "loggers:\n    f:\n        handlers: [ nul ]\nhandlers:\n    nul:\n"
            . "        class: Monolog\\Handler\\NullHandler\n");
        file_put_contents($dir . '/requests.json', json_encode($requests));
        foreach ($files as $rel => $content) {
            if (!is_dir(dirname($dir . '/' . $rel))) {
                mkdir(dirname($dir . '/' . $rel), 0700, true);
            }
            file_put_contents($dir . '/' . $rel, $content);
        }
        try {
            $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/fixtures/boot-app.php') . ' '
                . escapeshellarg($appClass) . ' ' . escapeshellarg($dir . '/requests.json')
                . ' -c ' . escapeshellarg($dir) . ' 2>&1';
            return (string)shell_exec($cmd);
        } finally {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $f) {
                $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
            }
            rmdir($dir);
        }
    }
}
