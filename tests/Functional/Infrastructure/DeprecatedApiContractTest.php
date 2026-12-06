<?php

declare(strict_types=1);

namespace App\Tests\Functional\Infrastructure;

use PHPUnit\Framework\TestCase;

/**
 * @brief Contracts: application code and config must not use deprecated PHP/Symfony/Doctrine APIs.
 * @date 2026-12-06
 * @author Stephane H.
 */
final class DeprecatedApiContractTest extends TestCase
{
    /**
     * @brief Read repository source.
     *
     * @param string $relativePath Path from the repository root.
     * @return string File contents, or empty string when unreadable.
     * @date 2026-12-06
     * @author Stephane H.
     */
    private function readSource(string $relativePath): string
    {
        $path = dirname(__DIR__, 3).DIRECTORY_SEPARATOR.$relativePath;

        return is_readable($path) ? (string) file_get_contents($path) : '';
    }

    /**
     * @brief Captcha PNG generation must not call imagedestroy() (no-op since PHP 8.0, deprecated in 8.5).
     *
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function testCaptchaImageGeneratorDoesNotCallImagedestroy(): void
    {
        $source = $this->readSource('src/Service/Security/CaptchaImageGenerator.php');
        self::assertNotSame('', $source);
        self::assertStringNotContainsString('imagedestroy(', $source);
        self::assertStringContainsString('unset($image)', $source);
    }

    /**
     * @brief MariaDB DDL implicitly commits; Doctrine must not wrap migrations in a transaction.
     *
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function testDoctrineMigrationsAreNotTransactional(): void
    {
        $yaml = $this->readSource('config/packages/doctrine_migrations.yaml');
        self::assertNotSame('', $yaml);
        self::assertMatchesRegularExpression('/^\s*transactional:\s*false\s*$/m', $yaml);
    }

    /**
     * @brief framework.profiler.collect_serializer_data is deprecated in Symfony 8.1.
     *
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function testProfilerDoesNotSetDeprecatedCollectSerializerData(): void
    {
        $yaml = $this->readSource('config/packages/web_profiler.yaml');
        self::assertNotSame('', $yaml);
        self::assertStringNotContainsString('collect_serializer_data', $yaml);
    }

    /**
     * @brief Arbitrary QueryBuilder joins must use ON, not the deprecated WITH keyword.
     *
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function testArbitraryQueryJoinsUseOnNotWith(): void
    {
        $root = dirname(__DIR__, 3).'/src';
        $hits = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root));
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            if (preg_match("/->(?:join|leftJoin|innerJoin)\\([^)]*'WITH'/", $source) === 1) {
                $hits[] = substr($file->getPathname(), strlen(dirname(__DIR__, 3)) + 1);
            }
        }

        self::assertSame([], $hits, 'Arbitrary DQL joins must use ON instead of WITH.');
    }

    /**
     * @brief Application PHP must not call PHP 8.5 no-op resource destructors.
     *
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function testApplicationPhpDoesNotCallPhp85DeprecatedDestructors(): void
    {
        $root = dirname(__DIR__, 3).'/src';
        $forbidden = ['imagedestroy(', 'curl_close(', 'curl_share_close(', 'finfo_close(', 'xml_parser_free('];
        $hits = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root));
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            foreach ($forbidden as $call) {
                if (str_contains($source, $call)) {
                    $hits[] = substr($file->getPathname(), strlen(dirname(__DIR__, 3)) + 1).': '.$call;
                }
            }
        }

        self::assertSame([], $hits, 'PHP 8.5 deprecated destructor functions must not appear in src/.');
    }
}
