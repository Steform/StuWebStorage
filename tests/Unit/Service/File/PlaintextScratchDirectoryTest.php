<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\File;

use App\Entity\SharedFile;
use App\Service\File\FileEncryptionService;
use App\Service\File\PlaintextScratchDirectory;
use App\Service\File\SharedFileContentUpdateService;
use App\Service\File\ZipExtractService;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

/**
 * @brief Extraction and text-edit plaintext stays under var/plain and is removed with the request.
 * @date 2026-12-10
 * @author Stephane H.
 */
final class PlaintextScratchDirectoryTest extends TestCase
{
    /**
     * @brief var/plain is mode 0700 and a scratch file is created inside it.
     * @return void
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function testDirectoryIsOwnerOnly(): void
    {
        $root = $this->root();
        try {
            $scratch = new PlaintextScratchDirectory($root);
            $path = $scratch->createFile('zex_');
            self::assertStringStartsWith($root.'/var/plain/', $path);
            self::assertStringContainsString('/zex_', $path);
            self::assertSame(0700, fileperms($scratch->directory()) & 0777);
            self::assertFileExists($path);
        } finally {
            $this->remove($root);
        }
    }

    /**
     * @brief A successful text edit writes under var/plain and leaves no scratch file.
     * @return void
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function testTextEditRemovesScratchAfterSuccess(): void
    {
        $root = $this->root();
        $box = new stdClass();
        $box->path = null;
        try {
            $encryption = new class(str_repeat('k', 32), $box) extends FileEncryptionService {
                public function __construct(string $encryptionKey, private stdClass $box)
                {
                    parent::__construct($encryptionKey);
                }

                public function encryptPlainFileToV3Storage(string $plainSourcePath, string $outputEncryptedPath): array
                {
                    $this->box->path = $plainSourcePath;

                    return parent::encryptPlainFileToV3Storage($plainSourcePath, $outputEncryptedPath);
                }
            };
            $storage = $root.'/store.dat';
            file_put_contents($root.'/seed.txt', 'old');
            $encryption->encryptPlainFileToV3Storage($root.'/seed.txt', $storage);
            $service = new SharedFileContentUpdateService(
                $encryption,
                $this->quota(),
                new PlaintextScratchDirectory($root),
                1024 * 1024,
            );
            $shared = new SharedFile(7, $storage, 'private', 'token-notes-txt', 'notes.txt', 3);
            $service->saveContent($shared, "new\n", 7);

            self::assertIsString($box->path);
            self::assertStringStartsWith($root.'/var/plain/', $box->path);
            self::assertStringContainsString('/sws_txt_edit_', $box->path);
            self::assertFileDoesNotExist($box->path);
        } finally {
            $this->remove($root);
        }
    }

    /**
     * @brief A failed encryption still deletes the scratch file.
     * @return void
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function testTextEditRemovesScratchAfterFailure(): void
    {
        $root = $this->root();
        $box = new stdClass();
        $box->path = null;
        try {
            $encryption = $this->createMock(FileEncryptionService::class);
            $encryption->method('encryptPlainFileToV3Storage')->willReturnCallback(
                static function (string $plainSourcePath) use ($box): array {
                    $box->path = $plainSourcePath;
                    throw new RuntimeException('content_edit.storage_failed');
                },
            );
            $storage = $root.'/store.dat';
            file_put_contents($storage, 'cipher');
            $service = new SharedFileContentUpdateService(
                $encryption,
                $this->quota(),
                new PlaintextScratchDirectory($root),
                1024 * 1024,
            );
            $shared = new SharedFile(7, $storage, 'private', 'token-notes-txt', 'notes.txt', 3);
            try {
                $service->saveContent($shared, "new\n", 7);
                self::fail('Encryption failure must surface.');
            } catch (RuntimeException $exception) {
                self::assertSame('content_edit.storage_failed', $exception->getMessage());
            }
            self::assertIsString($box->path);
            self::assertFileDoesNotExist($box->path);
        } finally {
            $this->remove($root);
        }
    }

    /**
     * @brief ZIP extraction asks the scratch directory for zex_ files and no longer uses the system temp dir.
     * @return void
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function testZipExtractSourceUsesTheScratchDirectory(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 4).'/src/Service/File/ZipExtractService.php');
        $edit = (string) file_get_contents(dirname(__DIR__, 4).'/src/Service/File/SharedFileContentUpdateService.php');
        $readme = (string) file_get_contents(dirname(__DIR__, 4).'/README.md');
        self::assertStringContainsString("createFile('zex_')", $source);
        self::assertStringNotContainsString('sys_get_temp_dir()', $source);
        self::assertStringContainsString("createFile('sws_txt_edit_')", $edit);
        self::assertStringNotContainsString('sys_get_temp_dir()', $edit);
        self::assertStringContainsString('var/shared', $readme);
        self::assertStringContainsString('.env', $readme);
        self::assertStringContainsString('var/plain', $readme);
        self::assertStringContainsString('var/tasks', $readme);
        self::assertTrue(class_exists(ZipExtractService::class));
    }

    /**
     * @brief Create an empty project root.
     * @return string Absolute path.
     * @date 2026-12-10
     * @author Stephane H.
     */
    private function root(): string
    {
        $root = sys_get_temp_dir().'/plain-scratch-'.bin2hex(random_bytes(4));
        mkdir($root, 0700, true);

        return $root;
    }

    /**
     * @brief Build a quota service that accepts the edit.
     * @return \App\Service\File\UserStorageQuotaService
     * @date 2026-12-10
     * @author Stephane H.
     */
    private function quota(): \App\Service\File\UserStorageQuotaService
    {
        $files = $this->createMock(\App\Repository\SharedFileRepository::class);
        $query = $this->createMock(\Doctrine\ORM\Query::class);
        $query->method('getSingleScalarResult')->willReturn(0);
        $qb = $this->createMock(\Doctrine\ORM\QueryBuilder::class);
        $qb->method('select')->willReturnSelf();
        $qb->method('andWhere')->willReturnSelf();
        $qb->method('setParameter')->willReturnSelf();
        $qb->method('getQuery')->willReturn($query);
        $files->method('createQueryBuilder')->willReturn($qb);
        $users = $this->createMock(\App\Repository\UserRepository::class);
        $user = $this->createMock(\App\Entity\User::class);
        $user->method('getStorageQuotaBytes')->willReturn(10000);
        $users->method('find')->willReturn($user);

        return new \App\Service\File\UserStorageQuotaService($files, $users, 0);
    }

    /**
     * @brief Remove a temporary project root.
     * @param string $root Absolute path.
     * @return void
     * @date 2026-12-10
     * @author Stephane H.
     */
    private function remove(string $root): void
    {
        if (!is_dir($root)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $entry) {
            $path = $entry->getPathname();
            if ($entry->isDir()) {
                @rmdir($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($root);
    }
}
