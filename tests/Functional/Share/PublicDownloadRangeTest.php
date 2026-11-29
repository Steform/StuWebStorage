<?php

declare(strict_types=1);

namespace App\Tests\Functional\Share;

use PHPUnit\Framework\TestCase;

/**
 * @brief Contract checks for public download range streaming.
 * @date 2026-07-07
 * @author Stephane H.
 */
final class PublicDownloadRangeTest extends TestCase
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
     * @brief Public file download redirects onto /dl without a prepare gate.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testPublicDownloadRedirectsToRangeEngine(): void
    {
        $source = $this->readSource('src/Controller/PublicDownloadController.php');

        self::assertStringContainsString("methods: ['GET', 'HEAD']", $source);
        self::assertStringContainsString('new RedirectResponse(', $source);
        self::assertStringContainsString("'/dl/file/'", $source);
        self::assertStringContainsString('publicDownloadInlineMaxBytes', $source);
        self::assertStringContainsString("'prepareRequired' => false", $source);
        self::assertStringNotContainsString('encryptedStreamDeliveryService', $source);
        self::assertStringNotContainsString('download_public_prepare_tick', $source);

        $landing = $this->readSource('public/js/public-file-landing.js');
        self::assertStringContainsString('contentBase64', $landing);
        self::assertStringContainsString('startNativeDownload', $landing);
        self::assertStringNotContainsString('?key=', $landing);
        self::assertStringNotContainsString('data-download-manager-threshold-bytes', $this->readSource('templates/public_file/landing.html.twig'));
        self::assertStringNotContainsString('files-download-manager.js', $this->readSource('templates/files/index.html.twig'));
    }
}
