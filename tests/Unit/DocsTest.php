<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Keeps api.md and docs/openapi.json in lock-step with the code: every route
 * documented, every documented field/message/error real, generated files fresh.
 * Runs `php bin/gen-docs.php --check` in a separate process (it builds its own router).
 */
final class DocsTest extends TestCase
{
    public function testGeneratedDocsAreUpToDateAndConsistentWithCode(): void
    {
        $root = dirname(__DIR__, 2);
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/gen-docs.php') . ' --check 2>&1';
        exec($cmd, $out, $code);
        $this->assertSame(0, $code, "bin/gen-docs.php --check failed:\n" . implode("\n", $out));
        $this->assertStringContainsString('Docs up to date', implode("\n", $out));
    }

    public function testOpenApiIsValidJsonWithPaths(): void
    {
        $root = dirname(__DIR__, 2);
        $oa = json_decode((string) file_get_contents($root . '/docs/openapi.json'), true);
        $this->assertIsArray($oa);
        $this->assertStringStartsWith('3.', (string) ($oa['openapi'] ?? ''));
        $this->assertNotEmpty($oa['paths'] ?? []);
    }
}
