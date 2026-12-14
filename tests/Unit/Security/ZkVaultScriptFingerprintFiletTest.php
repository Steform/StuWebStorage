<?php

declare(strict_types=1);

namespace App\Tests\Unit\Security;

use App\Command\ZkScriptFingerprintCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * @brief Filet S1–S4 for EPIC-SEC-SCRIPT. A server hash of the vault scripts must not return.
 * @date 2026-12-10
 * @author Stephane H.
 */
final class ZkVaultScriptFingerprintFiletTest extends TestCase
{
    /**
     * @brief Read a repository file.
     * @param string $relativePath Path relative to the repository root.
     * @return string
     * @date 2026-12-10
     * @author Stephane H.
     */
    private function readSource(string $relativePath): string
    {
        $path = dirname(__DIR__, 3).DIRECTORY_SEPARATOR.$relativePath;

        return is_readable($path) ? (string) file_get_contents($path) : '';
    }

    /**
     * @brief S1. The controller does not hash the scripts it would serve.
     * @return void
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function testS1ControllerDoesNotHashTheVaultScripts(): void
    {
        $controller = $this->readSource('src/Controller/ZkVaultController.php');

        self::assertNotSame('', $controller);
        self::assertStringNotContainsString('scriptSha256', $controller);
        self::assertStringNotContainsString('scriptFingerprint', $controller);
        self::assertStringNotContainsString("hash('sha256'", $controller);
        self::assertStringNotContainsString('hash("sha256"', $controller);
        self::assertStringNotContainsString('public/js/', $controller);
    }

    /**
     * @brief S2. The fingerprint node is empty in the template.
     * @return void
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function testS2TemplateDoesNotPrintAServerFingerprint(): void
    {
        $twig = $this->readSource('templates/files/index.html.twig');

        self::assertStringContainsString('<code class="d-block small text-break mb-3" data-zk-fingerprint></code>', $twig);
        self::assertStringNotContainsString('scriptSha256', $twig);
        self::assertDoesNotMatchRegularExpression('/data-zk-fingerprint[^>]*\{\{/', $twig);
    }

    /**
     * @brief S3. The main secret is not disabled until a fingerprint box is checked.
     * @return void
     * @date 2026-12-14
     * @author Stephane H.
     */
    public function testS3MainSecretIsNotGatedByTheFingerprintBox(): void
    {
        $script = $this->readSource('public/js/zk-vault.js');
        $twig = $this->readSource('templates/files/index.html.twig');
        $mainStart = strpos($twig, 'id="zk-vault-modal"');
        $checkStart = strpos($twig, 'id="zk-vault-check-modal"');

        self::assertNotFalse($mainStart);
        self::assertNotFalse($checkStart);
        self::assertGreaterThan($mainStart, $checkStart);
        $main = substr($twig, $mainStart, $checkStart - $mainStart);

        self::assertStringContainsString("crypto.subtle.digest('SHA-256'", $script);
        self::assertStringNotContainsString('secretInput.disabled = !ready', $script);
        self::assertStringNotContainsString('if (!comparisonReady())', $script);
        self::assertStringNotContainsString('function comparisonReady()', $script);
        self::assertStringNotContainsString('data-zk-fingerprint', $main);
        self::assertStringNotContainsString('data-zk-fingerprint-compared', $twig);
        self::assertStringContainsString('data-zk-secret-new', $main);
        self::assertDoesNotMatchRegularExpression('/data-zk-secret-new[^>]*disabled/', $main);
        self::assertStringContainsString('data-zk-verify', $main);
        self::assertStringContainsString('<code class="d-block small text-break mb-3" data-zk-fingerprint></code>', $twig);
        self::assertStringNotContainsString('scriptSha256', $script);
    }

    /**
     * @brief S4. The release command prints 64 hex digits for the three repository scripts.
     * @return void
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function testS4ReleaseCommandPrints64HexDigits(): void
    {
        $root = dirname(__DIR__, 3);
        $tester = new CommandTester(new ZkScriptFingerprintCommand($root));

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertMatchesRegularExpression('/^[0-9a-f]{64} zk-scripts\n$/', $tester->getDisplay());

        $body = '';
        foreach (ZkScriptFingerprintCommand::RELATIVE_PATHS as $relative) {
            $body .= $this->readSource($relative);
        }
        self::assertSame(hash('sha256', $body).' zk-scripts'."\n", $tester->getDisplay());
    }
}
