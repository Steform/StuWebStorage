<?php

declare(strict_types=1);

namespace App\Tests\Functional\Files;

use PHPUnit\Framework\TestCase;

/**
 * @brief Contract checks for authenticated download range streaming.
 * @date 2026-07-07
 * @author Stephane H.
 */
final class FilesDownloadRangeHttpTest extends TestCase
{
    /**
     * @brief Read repository source for static assertions.
     * @param string $relativePath Relative path from repository root.
     * @return string
     * @date 2026-07-07
     * @author Stephane H.
     */
    private function readSource(string $relativePath): string
    {
        $root = dirname(__DIR__, 3);
        $path = $root.DIRECTORY_SEPARATOR.$relativePath;

        return is_readable($path) ? (string) file_get_contents($path) : '';
    }

    /**
     * @brief Authenticated download redirects onto the unique /dl byte engine.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testDownloadControllerRedirectsToRangeEngine(): void
    {
        $files = $this->readSource('src/Controller/FilesController.php');
        $delivery = $this->readSource('src/Controller/DownloadDeliveryController.php');

        self::assertStringContainsString("methods: ['GET', 'HEAD']", $files);
        self::assertStringContainsString("redirectToRoute('download_delivery_file'", $files);
        self::assertStringContainsString('files_download_token', $files);
        self::assertStringNotContainsString('files_download_progress', $files);
        self::assertStringNotContainsString('download_prepare_page.html.twig', $files);
        self::assertStringNotContainsString('encryptedStreamDeliveryService', $files);
        self::assertStringContainsString('rangeStreamResponder->respond', $delivery);
        self::assertStringContainsString('download.legacy_unsupported', $delivery);
        self::assertStringContainsString('HTTP_UNSUPPORTED_MEDIA_TYPE', $delivery);
        self::assertMatchesRegularExpression(
            '/function issueDownloadToken.*?is_readable\(\$storagePath\).*?downloadGrantService->mint/s',
            $files,
        );
        self::assertStringContainsString("return new Response('storage_unreadable', Response::HTTP_NOT_FOUND)", $delivery);
    }
}
