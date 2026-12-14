<?php

declare(strict_types=1);

namespace App\Tests\Unit\Security;

use PHPUnit\Framework\TestCase;

/**
 * @brief Logout drops kept vault keys. A session restore without RMCLEAR does not.
 * @date 2026-12-14
 * @author Stephane H.
 */
final class ZkVaultKeepLogoutTest extends TestCase
{
    /**
     * @brief Read a repository file.
     * @param string $relativePath Path relative to the repository root.
     * @return string
     * @date 2026-12-14
     * @author Stephane H.
     */
    private function readSource(string $relativePath): string
    {
        $path = dirname(__DIR__, 3).DIRECTORY_SEPARATOR.$relativePath;

        return is_readable($path) ? (string) file_get_contents($path) : '';
    }

    /**
     * @brief RMCLEAR removes every zk-vault-keep entry. The remember-me restore path leaves them.
     * @return void
     * @date 2026-12-14
     * @author Stephane H.
     */
    public function testLogoutClearsKeptVaultKeysAndRememberMeRestoreDoesNot(): void
    {
        $script = $this->readSource('public/js/remember-proof.js');
        $clearAt = strpos($script, "indexOf('RMCLEAR=')");
        $restoreAt = strpos($script, "getAttribute('data-authenticated')");

        self::assertNotFalse($clearAt);
        self::assertNotFalse($restoreAt);
        self::assertGreaterThan($clearAt, $restoreAt);
        self::assertStringContainsString('function forgetKeptVaultKeys()', $script);
        self::assertStringContainsString("var prefix = 'zk-vault-keep.';", $script);
        self::assertStringContainsString('forgetKeptVaultKeys();', substr($script, $clearAt, $restoreAt - $clearAt));
        self::assertStringNotContainsString('zk-vault-keep', substr($script, $restoreAt));
        self::assertStringContainsString("localStorage.removeItem('rm-proof');", $script);
    }
}
