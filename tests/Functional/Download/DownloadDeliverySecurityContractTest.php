<?php

declare(strict_types=1);

namespace App\Tests\Functional\Download;

use PHPUnit\Framework\TestCase;

/**
 * @brief Contract checks for /dl access control and session release.
 * @date 2026-11-27
 * @author Stephane H.
 */
final class DownloadDeliverySecurityContractTest extends TestCase
{
    /**
     * @brief Read a repository file.
     * @param string $relativePath Path from the repository root.
     * @return string
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function readSource(string $relativePath): string
    {
        $path = dirname(__DIR__, 3).DIRECTORY_SEPARATOR.$relativePath;

        return is_readable($path) ? (string) file_get_contents($path) : '';
    }

    /**
     * @brief /dl is public and listed before the authenticated files rule.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testDlAccessControlIsPublicBeforeFiles(): void
    {
        $source = $this->readSource('config/packages/security.yaml');
        $dl = strpos($source, 'path: ^/dl, roles: PUBLIC_ACCESS');
        $files = strpos($source, 'path: ^/files, roles: ROLE_USER');

        self::assertIsInt($dl);
        self::assertIsInt($files);
        self::assertLessThan($files, $dl);
    }

    /**
     * @brief Delivery actions release the session lock before loading resources.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testDeliveryReleasesSessionBeforeDoctrine(): void
    {
        $source = $this->readSource('src/Controller/DownloadDeliveryController.php');
        $release = strpos($source, 'function releaseSessionLock');
        $file = strpos($source, 'function deliverFile');
        $archive = strpos($source, 'function deliverArchive');
        $close = strpos($source, 'session_write_close()');

        self::assertIsInt($release);
        self::assertIsInt($file);
        self::assertIsInt($archive);
        self::assertIsInt($close);
        self::assertLessThan($archive, $file);
        self::assertStringContainsString('$this->releaseSessionLock();', $source);
        self::assertStringContainsString('authorizeRequest(', $source);
        self::assertStringContainsString('authorizeFileGrant($grant, $sharedFile)', $source);

        $fileBody = substr($source, $file, $archive - $file);
        self::assertLessThan(
            strpos($fileBody, 'sharedFileRepository->find'),
            strpos($fileBody, 'releaseSessionLock()'),
        );
    }
}
