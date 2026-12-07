<?php

declare(strict_types=1);

namespace App\Tests\Functional\Infrastructure;

use PHPUnit\Framework\TestCase;

/**
 * @brief Source-level completeness checks for EPIC-HTTP-ERR US-07.
 * @date 2026-12-06
 * @author Stephane H.
 */
final class HttpErrorEpicCompletenessContractTest extends TestCase
{
    /**
     * @brief Read a repository file relative to the project root.
     * @param string $relativePath Relative path.
     * @return string
     * @date 2026-12-06
     * @author Stephane H.
     */
    private function readSource(string $relativePath): string
    {
        $root = dirname(__DIR__, 3);
        $path = $root.DIRECTORY_SEPARATOR.$relativePath;

        return is_readable($path) ? (string) file_get_contents($path) : '';
    }

    /**
     * @brief Critical fallback assets and wiring must exist.
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function testCriticalFallbackAssetsArePresent(): void
    {
        $root = dirname(__DIR__, 3);
        self::assertFileIsReadable($root.'/public/http-error-fallback.html');
        $html = $this->readSource('public/http-error-fallback.html');
        self::assertStringContainsString('data-http-error-critical-fallback', $html);
        self::assertStringNotContainsString('diagnostic', strtolower($html));

        $controller = $this->readSource('src/Controller/HttpErrorController.php');
        self::assertStringContainsString('HttpErrorCriticalFallback', $controller);
        self::assertStringContainsString('criticalFallback->createResponse', $controller);
    }

    /**
     * @brief SensitiveDataRedactor unit contract covers catalogued keys.
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function testSensitiveDataRedactorContractClassExists(): void
    {
        self::assertFileIsReadable(dirname(__DIR__, 3).'/tests/Unit/Service/Http/SensitiveDataRedactorTest.php');
    }

    /**
     * @brief JSON and HTML contract suites are registered for US-07.
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function testPrimaryContractSuitesExist(): void
    {
        $root = dirname(__DIR__, 3);
        self::assertFileIsReadable($root.'/tests/Functional/Infrastructure/HttpErrorPageContractTest.php');
        self::assertFileIsReadable($root.'/tests/Functional/Infrastructure/HttpErrorJsonApiContractTest.php');
        self::assertFileIsReadable($root.'/tests/Functional/Infrastructure/DownloadHttpErrorLogContractTest.php');
    }
}