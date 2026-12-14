<?php

declare(strict_types=1);

namespace App\Tests\Unit\Command;

use App\Command\ZkScriptFingerprintCommand;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * @brief The release fingerprint is a pasteable line, computed on a checkout, and absent from the site.
 * @date 2026-12-10
 * @author Stephane H.
 */
final class ZkScriptFingerprintCommandTest extends TestCase
{
    /**
     * @brief The checkout command prints the SHA-256 of the three scripts, in browser order.
     * @return void
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function testCommandPrintsTheLotDigest(): void
    {
        $root = dirname(__DIR__, 3);
        $tester = new CommandTester(new ZkScriptFingerprintCommand($root));

        $status = $tester->execute([]);
        $line = $tester->getDisplay();

        self::assertSame(Command::SUCCESS, $status);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64} zk-scripts\n$/', $line);
        self::assertSame($this->expectedLine($root), $line);
        self::assertFalse(is_file($root.'/zk-scripts.sha256'));
        self::assertFalse(is_file($root.'/public/zk-scripts.sha256'));
    }

    /**
     * @brief The browser hashes the same paths, in the same order, and does not download the release line.
     * @return void
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function testBrowserLotMatchesTheCommand(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 3).'/public/js/zk-vault.js');
        $cursor = 0;
        foreach (ZkScriptFingerprintCommand::RELATIVE_PATHS as $relative) {
            $suffix = "'".substr($relative, strlen('public/'))."'";
            $position = strpos($script, $suffix, $cursor);
            self::assertNotFalse($position, $suffix);
            $cursor = $position + 1;
        }
        self::assertStringNotContainsString('zk-scripts', $script);
    }

    /**
     * @brief A changed script changes the line. The published hex is not stored on the site.
     * @return void
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function testAChangedScriptChangesTheLineAndTheSiteDoesNotCarryIt(): void
    {
        $root = dirname(__DIR__, 3);
        $published = substr($this->expectedLine($root), 0, 64);
        $copy = sys_get_temp_dir().'/zk-script-fp-'.bin2hex(random_bytes(4));
        try {
            foreach (ZkScriptFingerprintCommand::RELATIVE_PATHS as $relative) {
                $target = $copy.'/'.$relative;
                $directory = dirname($target);
                if (!is_dir($directory)) {
                    mkdir($directory, 0775, true);
                }
                copy($root.'/'.$relative, $target);
            }
            file_put_contents($copy.'/public/js/zk01.js', 'changed', FILE_APPEND);

            $tester = new CommandTester(new ZkScriptFingerprintCommand($copy));
            self::assertSame(Command::SUCCESS, $tester->execute([]));
            self::assertDoesNotMatchRegularExpression('/^'.$published.' /', $tester->getDisplay());
        } finally {
            $this->removeTree($copy);
        }

        foreach ($this->textFiles($root.'/public') as $path) {
            self::assertStringNotContainsString($published, (string) file_get_contents($path), $path);
        }
        foreach (['templates', 'translations', 'src/Controller'] as $directory) {
            foreach ($this->textFiles($root.'/'.$directory) as $path) {
                self::assertStringNotContainsString($published, (string) file_get_contents($path), $path);
            }
        }
    }

    /**
     * @brief A missing lot file prints no digest.
     * @return void
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function testMissingLotFilePrintsNoDigest(): void
    {
        $copy = sys_get_temp_dir().'/zk-script-fp-missing-'.bin2hex(random_bytes(4));
        try {
            mkdir($copy.'/public/js/vendor', 0775, true);
            file_put_contents($copy.'/public/js/vendor/hash-wasm-argon2-4.12.0.js', 'only-one');
            $tester = new CommandTester(new ZkScriptFingerprintCommand($copy));

            self::assertSame(Command::FAILURE, $tester->execute([]));
            self::assertDoesNotMatchRegularExpression('/[0-9a-f]{64}/', $tester->getDisplay());
        } finally {
            $this->removeTree($copy);
        }
    }

    /**
     * @brief Independent SHA-256 of the concatenated lot.
     * @param string $root Checkout root.
     * @return string Digest line, including the trailing newline of the command.
     * @date 2026-12-10
     * @author Stephane H.
     */
    private function expectedLine(string $root): string
    {
        $body = '';
        foreach (ZkScriptFingerprintCommand::RELATIVE_PATHS as $relative) {
            $body .= (string) file_get_contents($root.'/'.$relative);
        }

        return hash('sha256', $body).' '.ZkScriptFingerprintCommand::LOT_NAME."\n";
    }

    /**
     * @brief Regular files under a directory.
     * @param string $directory Absolute directory.
     * @return list<string>
     * @date 2026-12-10
     * @author Stephane H.
     */
    private function textFiles(string $directory): array
    {
        $paths = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory));
        foreach ($iterator as $file) {
            if ($file->isFile()) {
                $paths[] = $file->getPathname();
            }
        }

        return $paths;
    }

    /**
     * @brief Delete a temporary checkout copy.
     * @param string $directory Absolute directory.
     * @return void
     * @date 2026-12-10
     * @author Stephane H.
     */
    private function removeTree(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $file) {
            if ($file->isDir()) {
                rmdir($file->getPathname());
            } else {
                unlink($file->getPathname());
            }
        }
        rmdir($directory);
    }
}
