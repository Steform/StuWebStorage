<?php

declare(strict_types=1);

namespace App\Tests\Unit\Security;

use PHPUnit\Framework\TestCase;

/**
 * @brief Create step asks for a repeated secret and does not store the vault yet.
 * @date 2026-12-14
 * @author Stephane H.
 */
final class ZkVaultCreateStepTest extends TestCase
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
     * @brief Step 1 has two fields, a help link, and Continuer stays off until 12 matching characters.
     * @return void
     * @date 2026-12-14
     * @author Stephane H.
     */
    public function testCreateStepRepeatsTheSecretBeforeTheNextStep(): void
    {
        $twig = $this->readSource('templates/files/index.html.twig');
        $script = $this->readSource('public/js/zk-vault.js');

        self::assertStringContainsString('data-zk-create-step="1"', $twig);
        self::assertStringContainsString('data-zk-secret-new', $twig);
        self::assertStringContainsString('data-zk-secret-confirm', $twig);
        self::assertStringContainsString('target="_blank"', $twig);
        self::assertStringContainsString('zk_vault_help_secret', $twig);
        self::assertStringContainsString('first.length >= 12 && first === second', $script);
        self::assertStringContainsString('function showCreateNext()', $script);
        self::assertStringNotContainsString("fetch('/account/zk-vault'", $this->sliceFunction($script, 'function showCreateNext()'));
        self::assertStringContainsString('data-zk-create-step="2"', $twig);
        self::assertStringContainsString('data-zk-finish', $twig);
        self::assertStringContainsString('data-zk-cancel', $twig);
        self::assertStringContainsString('zk_vault_help_recovery', $twig);
        self::assertStringContainsString('function syncFinish()', $script);
        self::assertStringContainsString("finishButton.disabled = key === '' || !(recoveryCheck && recoveryCheck.checked)", $script);
        self::assertStringContainsString("postVault('/account/zk-vault/cancel'", $script);
        self::assertStringContainsString("postVault('/account/zk-vault/confirm'", $script);
    }

    /**
     * @brief Body of one function, up to the next top-level function.
     * @param string $script Script source.
     * @param string $start Function header.
     * @return string
     * @date 2026-12-14
     * @author Stephane H.
     */
    private function sliceFunction(string $script, string $start): string
    {
        $from = strpos($script, $start);
        self::assertNotFalse($from);
        $next = strpos($script, "\n        function ", $from + strlen($start));
        self::assertNotFalse($next);

        return substr($script, $from, $next - $from);
    }
}
