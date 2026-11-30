<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\File;

use App\Service\File\UploadWorkProgress;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * @brief Shared work-progress vectors for the PHP formula and, when node is present, the JS formula.
 * @date 2026-11-30
 * @author Stephane H.
 */
final class UploadWorkProgressTest extends TestCase
{
    /**
     * @brief Load the shared vector file.
     * @return list<array<string, mixed>>
     * @date 2026-11-30
     * @author Stephane H.
     */
    private function vectors(): array
    {
        $path = dirname(__DIR__, 4).'/tests/Fixtures/upload/work-progress-vectors.json';
        $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        /** @var list<array<string, mixed>> $decoded */
        return $decoded;
    }

    /**
     * @brief PHP matches every shared vector, including cipher projection and a stored percent that must be ignored.
     * @return void
     * @date 2026-11-30
     * @author Stephane H.
     */
    public function testPhpMatchesSharedVectors(): void
    {
        foreach ($this->vectors() as $vector) {
            /** @var list<array<string, mixed>> $items */
            $items = $vector['items'];
            $got = UploadWorkProgress::summarize($items, (string) $vector['status']);
            self::assertSame($vector['workDone'], $got['workDone'], (string) $vector['name']);
            self::assertSame($vector['workTotal'], $got['workTotal'], (string) $vector['name']);
            self::assertSame($vector['percent'], $got['percent'], (string) $vector['name']);
            foreach ($vector['bounded'] ?? [] as $row) {
                self::assertIsArray($row);
                self::assertSame(
                    $row['plain'],
                    UploadWorkProgress::boundedPlain(
                        (int) $row['plainSize'],
                        (int) $row['reported'],
                        (bool) $row['reportedIsCipher'],
                        (int) $row['cipherTotal'],
                    ),
                    (string) $vector['name'],
                );
            }
            foreach ($vector['lines'] ?? [] as $row) {
                self::assertIsArray($row);
                self::assertSame(
                    $row['percent'],
                    UploadWorkProgress::itemPercent((int) $row['plainSize'], (int) $row['uploadBytes'], (int) $row['encryptBytes']),
                    (string) $vector['name'],
                );
                if (isset($row['uploadPercent'])) {
                    $phases = UploadWorkProgress::phasePercents(
                        (int) $row['plainSize'],
                        (int) $row['uploadBytes'],
                        (int) $row['encryptBytes'],
                    );
                    self::assertSame($row['uploadPercent'], $phases['upload'], (string) $vector['name']);
                    self::assertSame($row['encryptPercent'], $phases['encrypt'], (string) $vector['name']);
                }
            }
        }
    }

    /**
     * @brief The JS module runs the same file. Skipped only when this machine has no node binary.
     * @return void
     * @date 2026-11-30
     * @author Stephane H.
     */
    public function testJsMatchesSharedVectorsWhenNodeExists(): void
    {
        $node = null;
        foreach (['node', 'nodejs'] as $binary) {
            $resolved = trim((string) shell_exec('command -v '.escapeshellarg($binary).' 2>/dev/null'));
            if ($resolved !== '') {
                $node = $resolved;
                break;
            }
        }
        if ($node === null) {
            self::markTestSkipped('node is not installed');
        }
        $process = new Process([$node, dirname(__DIR__, 4).'/tests/js/run-upload-work-vectors.js']);
        $process->mustRun();
        self::assertStringContainsString('ok ', $process->getOutput());
    }
}
