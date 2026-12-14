<?php

declare(strict_types=1);

namespace App\Tests\Unit\Security;

use PHPUnit\Framework\TestCase;

/**
 * @brief The keep box is visible and posts nothing.
 * @date 2026-12-14
 * @author Stephane H.
 */
final class ZkVaultKeepChoiceTest extends TestCase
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
     * @brief Step 1 and the unlock screen show an unchecked keep box and the warning sentence.
     * @return void
     * @date 2026-12-14
     * @author Stephane H.
     */
    public function testKeepBoxIsUncheckedAndPostsNothing(): void
    {
        $twig = $this->readSource('templates/files/index.html.twig');
        $script = $this->readSource('public/js/zk-vault.js');
        $french = $this->readSource('translations/messages.fr.yaml');
        $mainStart = strpos($twig, 'id="zk-vault-modal"');
        $checkStart = strpos($twig, 'id="zk-vault-check-modal"');

        self::assertNotFalse($mainStart);
        self::assertNotFalse($checkStart);
        $main = substr($twig, $mainStart, $checkStart - $mainStart);

        self::assertSame(2, substr_count($main, 'data-zk-keep'));
        self::assertStringContainsString('id="zk-vault-keep-create" data-zk-keep', $main);
        self::assertStringContainsString('id="zk-vault-keep-unlock" data-zk-keep', $main);
        self::assertStringNotContainsString('data-zk-keep checked', $main);
        self::assertDoesNotMatchRegularExpression('/data-zk-keep[^>]*name=/', $main);
        self::assertStringContainsString('zk.vault.keep_hint', $main);
        self::assertStringContainsString('function clearKeepChoice()', $script);
        self::assertStringContainsString("return 'zk-vault-keep.' + userId;", $script);
        self::assertStringContainsString('bytes.byteLength !== 32', $script);
        self::assertStringContainsString('function forgetKeptKey()', $script);
        self::assertDoesNotMatchRegularExpression('/localStorage\.setItem\([\s\S]{0,120}secret(Input|New)\.value/', $script);
        self::assertStringNotContainsString("append('keep'", $script);
        self::assertStringContainsString('Retenir sur cet appareil', $french);
        self::assertStringContainsString("s''ouvrira tout seul", $french);
    }
}
