<?php
declare(strict_types=1);

namespace Trademinator\Client\M6;

use JsonException;
use RuntimeException;
use Trademinator\Client\M1\{Backup, Paths};

/** The same keys serve all interfaces. A locale package is data, never code. */
final class Languages
{
    private const MAX_BYTES = 262144;
    private const PREFIX = 'trademinator/client/';
    private readonly string $directory;
    private readonly array $english;

    public function __construct(string $dir)
    {
        $this->directory = $dir.'/languages';
        $this->english = json_decode(file_get_contents(__DIR__.'/lang/en.json'), true, 3, JSON_THROW_ON_ERROR);
    }

    public static function locale(string $locale): string
    {
        if (!preg_match('/^([a-z]{2,3})(?:[-_]([a-z]{2}|[0-9]{3}))?$/iD', $locale, $parts)) {
            throw new RuntimeException('Expected a language or regional locale such as es or es-MX.');
        }
        return strtolower($parts[1]).(isset($parts[2]) ? '-'.strtoupper($parts[2]) : '');
    }

    public function catalog(string $locale = 'en'): array
    {
        $locale = self::locale($locale);
        $base = explode('-', $locale)[0];
        $catalog = $this->english;
        foreach (array_unique([$base, $locale]) as $code) {
            if ($code !== 'en') {
                $catalog = array_replace($catalog, $this->installed($code)['messages'] ?? []);
            }
        }
        return $catalog;
    }

    /** Laravel-style key lookup and named substitutions. */
    public function get(string $key, array $replace = [], string $locale = 'en'): string
    {
        $values = [];
        foreach ($replace as $name => $value) { $values[':'.$name] = (string)$value; }
        return strtr($this->catalog($locale)[$key] ?? $key, $values);
    }

    public function available(): array
    {
        return array_keys($this->versions());
    }

    /** Local CLI only. Never accept paths or package management via the WebSocket. */
    public function manage(array $options): array
    {
        $actions = array_intersect_key($options, array_flip(['install', 'remove', 'template']));
        if (count($actions) > 1 || (isset($options['sha256']) && !isset($actions['install']))) {
            throw new RuntimeException('Choose one language action. Use --sha256 only with --install.');
        }
        if (isset($actions['template'])) {
            $locale = self::locale((string)$actions['template']);
            return ['format' => 1, 'package' => self::PREFIX.$locale, 'version' => '1.0.0', 'messages' => $this->english];
        }

        $result = [];
        if (isset($actions['install'])) {
            $raw = self::readFile((string)$actions['install']);
            $sha = hash('sha256', $raw);
            if (isset($options['sha256']) && !hash_equals($sha, strtolower((string)$options['sha256']))) {
                throw new RuntimeException('Language package SHA-256 mismatch.');
            }
            $package = $this->validate($raw);
            $locale = substr($package['package'], strlen(self::PREFIX));
            $path = $this->path($locale);
            Backup::ensureDirectory($this->directory);
            Paths::atomicWrite($path, $raw);
            $result = ['installed' => $locale, 'sha256' => $sha];
        } elseif (isset($actions['remove'])) {
            $locale = self::locale((string)$actions['remove']);
            $path = $this->path($locale);
            if (is_link($path) || !is_file($path) || !unlink($path)) {
                throw new RuntimeException('Cannot remove this language package.');
            }
            $result = ['removed' => $locale];
        }
        return $result + ['languages' => $this->versions()];
    }

    private function versions(): array
    {
        $versions = [];
        if (is_link($this->directory) || !is_dir($this->directory)) { return ['en' => 'bundled']; }
        foreach (scandir($this->directory) ?: [] as $name) {
            if (!preg_match('/^messages-([a-z]{2,3}(?:-[A-Z]{2}|-[0-9]{3})?)\.json$/D', $name, $m)) { continue; }
            $package = $this->installed($m[1]);
            if ($package !== null) { $versions[$m[1]] = $package['version']; }
        }
        ksort($versions, SORT_STRING);
        return ['en' => 'bundled'] + $versions;
    }

    private function path(string $locale): string
    {
        if ($locale === 'en') { throw new RuntimeException('Bundled neutral English is read-only.'); }
        if (is_link($this->directory)) { throw new RuntimeException('Unsafe language directory.'); }
        return $this->directory.'/messages-'.$locale.'.json';
    }

    private function installed(string $locale): ?array
    {
        try {
            $path = $this->path($locale);
            if (!is_file($path)) { return null; }
            $package = $this->validate(self::readFile($path));
            return $package['package'] === self::PREFIX.$locale ? $package : null;
        } catch (RuntimeException) {
            // A damaged translation must not disable monitoring.
            return null;
        }
    }

    private static function readFile(string $path): string
    {
        if ($path === '' || str_contains($path, "\0") || str_contains($path, '://')
            || !stream_is_local($path) || is_link($path) || !is_file($path)) {
            throw new RuntimeException('Expected a local language package file.');
        }
        $raw = @file_get_contents($path, false, null, 0, self::MAX_BYTES + 1);
        if ($raw === false || strlen($raw) > self::MAX_BYTES) {
            throw new RuntimeException('Cannot read package or package exceeds 256 KiB.');
        }
        return $raw;
    }

    private function validate(string $raw): array
    {
        try { $pack = json_decode($raw, true, 4, JSON_THROW_ON_ERROR); }
        catch (JsonException $e) { throw new RuntimeException('Invalid UTF-8 language package JSON.', 0, $e); }
        if (!is_array($pack) || count($pack) !== 4 || ($pack['format'] ?? null) !== 1
            || !is_string($pack['package'] ?? null) || !str_starts_with($pack['package'], self::PREFIX)
            || !is_string($pack['version'] ?? null) || !preg_match('/^[0-9]{1,6}\.[0-9]{1,6}\.[0-9]{1,6}$/D', $pack['version'])
            || !is_array($pack['messages'] ?? null) || !$pack['messages']) {
            throw new RuntimeException('Expected a versioned Trademinator language package, format 1.');
        }
        $code = substr($pack['package'], strlen(self::PREFIX));
        if ($code !== self::locale($code)) { throw new RuntimeException('Use a canonical package locale such as es-MX.'); }
        foreach ($pack['messages'] as $key => $text) {
            if (!isset($this->english[$key]) || !is_string($text) || trim($text) === '' || strlen($text) > 1024
                || preg_match('/[<>\x00-\x1f\x7f\x{202a}-\x{202e}\x{2066}-\x{2069}]/u', $text)
                || self::tokens($text) !== self::tokens($this->english[$key])) {
                throw new RuntimeException('Check translation keys, plain text and named placeholders against the English template.');
            }
        }
        return $pack;
    }

    private static function tokens(string $text): array
    {
        preg_match_all('/:[a-zA-Z_][a-zA-Z0-9_]*/', $text, $matches);
        sort($matches[0]);
        return $matches[0];
    }
}
