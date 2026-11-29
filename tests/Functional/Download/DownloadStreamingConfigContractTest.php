<?php

declare(strict_types=1);

namespace App\Tests\Functional\Download;

use PHPUnit\Framework\TestCase;

/**
 * @brief Contract checks for unbuffered native downloads.
 * @date 2026-11-27
 * @author Stephane H.
 */
final class DownloadStreamingConfigContractTest extends TestCase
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
     * @brief PHP and Apache disable output buffering and gzip on download delivery.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testPhpAndApacheDisableDownloadBuffering(): void
    {
        $userIni = $this->readSource('public/.user.ini');
        $htaccess = $this->readSource('public/.htaccess');

        self::assertStringContainsString('output_buffering = 0', $userIni);
        self::assertStringContainsString('set_time_limit(0)', $userIni);
        self::assertStringContainsString('php_value output_buffering 0', $htaccess);
        self::assertStringContainsString('SetEnvIf Request_URI ^/dl/ no-gzip dont-vary', $htaccess);
        self::assertStringNotContainsString('ignore_user_abort(true)', $this->readSource('src/Service/Download/RangeStreamResponder.php'));
        self::assertStringContainsString("'X-Accel-Buffering', 'no'", $this->readSource('src/Service/Download/RangeStreamResponder.php'));
        $responder = $this->readSource('src/Service/Download/RangeStreamResponder.php');
        self::assertStringContainsString('download.client_aborted', $responder);
        self::assertStringContainsString("\$aborted ? 'stream_abort' : 'stream_end'", $responder);
        self::assertStringContainsString('download.client_aborted', $this->readSource('src/Service/File/FileEncryptionService.php'));
    }

    /**
     * @brief Deploy examples document Nginx, Apache and PHP-FPM for long Range downloads.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testDeployExamplesExist(): void
    {
        $root = dirname(__DIR__, 3);
        self::assertFileExists($root.'/docs/deploy/nginx-download.conf.example');
        self::assertFileExists($root.'/docs/deploy/apache-download.conf.example');
        self::assertFileExists($root.'/docs/deploy/php-fpm-download.conf.example');

        $nginx = $this->readSource('docs/deploy/nginx-download.conf.example');
        self::assertStringContainsString('proxy_buffering off;', $nginx);
        self::assertStringContainsString('proxy_request_buffering off;', $nginx);
        self::assertStringContainsString('gzip off;', $nginx);
        self::assertStringContainsString('proxy_read_timeout 86400s;', $nginx);
        self::assertStringContainsString('proxy_send_timeout 86400s;', $nginx);
        self::assertStringContainsString('send_timeout 86400s;', $nginx);
        self::assertStringContainsString('X-Accel-Buffering', $nginx);

        $apache = $this->readSource('docs/deploy/apache-download.conf.example');
        self::assertStringContainsString('Timeout 86400', $apache);
        self::assertStringContainsString('SetEnvIf Request_URI ^/dl/ no-gzip dont-vary', $apache);
        self::assertStringContainsString('SetEnv no-gzip 1', $apache);
        self::assertStringContainsString('output_buffering 0', $apache);

        $fpm = $this->readSource('docs/deploy/php-fpm-download.conf.example');
        self::assertStringContainsString('request_terminate_timeout = 0', $fpm);
        self::assertStringContainsString('php_admin_value[output_buffering] = 0', $fpm);
        self::assertStringContainsString('pm.max_children = 20', $fpm);
        self::assertStringContainsString('memory_limit', $fpm);
    }

    /**
     * @brief Listing downloads stay on the native browser path.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testNativeDownloadDoesNotUseOpfs(): void
    {
        $space = $this->readSource('public/js/files-space.js');
        $launcher = $this->readSource('public/js/files-download-launcher.js');
        $landing = $this->readSource('public/js/public-file-landing.js');

        self::assertStringNotContainsString('FilesDownloadManager', $space);
        self::assertStringNotContainsString('OPFS', $space);
        self::assertStringNotContainsString('showSaveFilePicker', $launcher);
        self::assertStringContainsString('startNativeDownload', $launcher);
        self::assertStringNotContainsString('?key=', $landing);
    }
}
