<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class BulgarianTranslationsTest extends TestCase
{
    public function test_every_static_english_translation_key_has_a_bulgarian_entry(): void
    {
        $bulgarian = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/lang/bg.json'), true, flags: JSON_THROW_ON_ERROR);
        $missing = [];

        foreach (['app', 'resources/views'] as $directory) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 2).'/'.$directory, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }
                preg_match_all('/(?<![\w>$])__\(\s*(?:\'((?:[^\'\\\\]|\\\\.)*)\'|"((?:[^"\\\\]|\\\\.)*)")/', (string) file_get_contents($file->getPathname()), $matches);
                foreach (array_merge($matches[1], $matches[2]) as $key) {
                    $key = str_replace("\\'", "'", $key);
                    // Skip placeholder-only, interpolated, dotted file keys and keys already written in Bulgarian.
                    if (preg_match('/[A-Za-z]/', preg_replace('/:\w+/', '', $key)) && ! str_contains($key, '$') && ! preg_match('/^[\w.]+$/', $key) && ! preg_match('/\p{Cyrillic}/u', $key) && ! isset($bulgarian[$key])) {
                        $missing[$key] = true;
                    }
                }
            }
        }

        $this->assertSame([], array_keys($missing), 'Add these keys to lang/bg.json.');
    }

    /**
     * Remediation and rate comparison failures are stored in English and translated when the run is shown,
     * so every literal message they throw needs a Bulgarian entry.
     */
    public function test_every_operator_facing_exception_message_has_a_bulgarian_entry(): void
    {
        $bulgarian = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/lang/bg.json'), true, flags: JSON_THROW_ON_ERROR);
        $missing = [];

        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 2).'/app', \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            preg_match_all('/new (?:RemediationUnavailable|RateComparisonUnavailable)\(\s*\'((?:[^\'\\\\]|\\\\.)*)\'\s*\)/', (string) file_get_contents($file->getPathname()), $matches);
            foreach ($matches[1] as $message) {
                $message = str_replace("\\'", "'", $message);
                if (! isset($bulgarian[$message])) {
                    $missing[$message] = true;
                }
            }
        }

        $this->assertSame([], array_keys($missing), 'Add these exception messages to lang/bg.json.');
    }
}
