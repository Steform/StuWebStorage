<?php

declare(strict_types=1);

namespace App\Tests\Functional\Files;

use PHPUnit\Framework\TestCase;

/**
 * @brief E5.7 frontend contracts for file_encrypt OPS types.
 * @date 2026-11-27
 * @author Stephane H.
 */
final class OperationsCenterFileEncryptContractTest extends TestCase
{
    /**
     * @param string $relativePath Relative file path from project root.
     * @return string
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function readSource(string $relativePath): string
    {
        $root = dirname(__DIR__, 3);

        return is_readable($root.'/'.$relativePath)
            ? (string) file_get_contents($root.'/'.$relativePath)
            : '';
    }

    /**
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testBusNormalizesLegacyEncryptType(): void
    {
        $bus = $this->readSource('public/js/files-operations.js');
        self::assertStringContainsString("var CANONICAL_ENCRYPT_TYPE = 'file_encrypt'", $bus);
        self::assertStringContainsString('function normalizeTaskType', $bus);
        self::assertStringContainsString('normalizeTaskType(task.type)', $bus);
    }

    /**
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testUploadModalRegistersCanonicalEncryptAndChunkTypes(): void
    {
        $space = $this->readSource('public/js/files-space.js');
        self::assertStringContainsString("register('file_encrypt'", $space);
        self::assertStringContainsString("register('chunk_upload'", $space);
        self::assertStringContainsString("register('upload_encrypt'", $space);
        self::assertStringContainsString("type: 'chunk_upload'", $space);
        self::assertStringContainsString("type: inEncryptPhase ? 'file_encrypt' : 'chunk_upload'", $space);
    }

    /**
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testOperationsCenterPollNormalizesEncryptType(): void
    {
        $center = $this->readSource('public/js/files-operations-center.js');
        self::assertStringContainsString('function normalizeTaskType', $center);
        self::assertStringContainsString("fetch(listUrl", $center);
        self::assertStringContainsString('function isFailedEncryptRetry', $center);
        self::assertStringContainsString('data-msg-retry', $center);
        self::assertStringContainsString('retryTask', $center);
    }

    /**
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testNavExposesFileEncryptAndChunkUploadTypeLabels(): void
    {
        $nav = $this->readSource('templates/components/_operations_center_nav.html.twig');
        self::assertStringContainsString('data-type-file_encrypt', $nav);
        self::assertStringContainsString('data-type-chunk_upload', $nav);
        self::assertStringContainsString('data-type-upload_encrypt', $nav);
    }

    /**
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testAllLocalesDefineFileEncryptAndChunkUploadTypes(): void
    {
        foreach (['fr', 'en', 'de', 'lt', 'no'] as $locale) {
            $yaml = $this->readSource('translations/messages.'.$locale.'.yaml');
            self::assertStringContainsString('file_encrypt:', $yaml, $locale);
            self::assertStringContainsString('chunk_upload:', $yaml, $locale);
            self::assertStringContainsString('upload_encrypt:', $yaml, $locale);
            self::assertStringContainsString('retry:', $yaml, $locale);
            self::assertStringContainsString('encrypt_retry_unavailable:', $yaml, $locale);
        }
    }
}