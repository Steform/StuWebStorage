<?php

declare(strict_types=1);

namespace App\Tests\Functional\Files;

use PHPUnit\Framework\TestCase;

/**
 * @brief E5.8 HTTP cancel chunk route contracts.
 * @date 2026-11-27
 * @author Stephane H.
 */
final class ChunkUploadCancelContractTest extends TestCase
{
    /**
     * @return string
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function readController(): string
    {
        $path = dirname(__DIR__, 3).'/src/Controller/FilesController.php';

        return is_readable($path) ? (string) file_get_contents($path) : '';
    }

    /**
     * @return string
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function readChunkedService(): string
    {
        $path = dirname(__DIR__, 3).'/src/Service/File/ChunkedUploadService.php';

        return is_readable($path) ? (string) file_get_contents($path) : '';
    }

    /**
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testUploadCancelRouteExists(): void
    {
        $src = $this->readController();
        self::assertStringContainsString("#[Route('/files/upload/cancel'", $src);
        self::assertStringContainsString('function uploadChunkCancel(', $src);
        self::assertStringContainsString('cancelActiveUploadForOwner', $src);
        self::assertStringContainsString("'files.flash.upload_cancelled'", $src);
        self::assertStringContainsString("'chunk_upload.cancelled' => 'files.flash.upload_cancelled'", $src);
    }

    /**
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testChunkedUploadServiceExposesUserCancel(): void
    {
        $src = $this->readChunkedService();
        self::assertStringContainsString('function cancelActiveUploadForOwner', $src);
        self::assertStringContainsString('transitionActiveToCancelled', $src);
    }

    /**
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testUploadCancelI18nInAllLocales(): void
    {
        $root = dirname(__DIR__, 3).'/translations';
        foreach (['fr', 'en', 'de', 'lt', 'no'] as $locale) {
            $path = $root.'/messages.'.$locale.'.yaml';
            self::assertFileExists($path);
            $yaml = (string) file_get_contents($path);
            self::assertStringContainsString('upload_cancelled:', $yaml, $locale);
            self::assertStringContainsString('upload_cancel_failed:', $yaml, $locale);
        }
    }
}