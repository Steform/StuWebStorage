<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Download;

use App\Entity\SharedFile;
use App\Entity\User;
use App\Repository\DownloadArchiveRepository;
use App\Repository\FolderRepository;
use App\Repository\SharedFileRepository;
use App\Service\Download\ClientZipRequiredException;
use App\Service\Download\DownloadArchiveService;
use App\Service\File\FileEncryptionService;
use App\Service\Infrastructure\DatabaseConnectionGuardian;
use App\Service\Share\FolderTreeService;
use App\Service\Share\FolderZipService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * @brief Selection ZIP with ZK01 files must not 409; the browser builds the archive.
 * @date 2026-12-10
 * @author Stephane H.
 */
final class DownloadArchiveClientZipTest extends TestCase
{
    /**
     * @brief A zk01 file in the selection raises ClientZipRequiredException with the entry list.
     * @return void
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function testSelectionWithZk01AsksTheBrowserToZip(): void
    {
        $file = new SharedFile(1, __FILE__, 'private', 'tok', 'secret.txt', 12);
        $file->setStorageFormat('zk01');
        $files = $this->createMock(SharedFileRepository::class);
        $files->method('find')->willReturn($file);
        $actor = $this->createMock(User::class);
        $actor->method('getId')->willReturn(4);
        $service = new DownloadArchiveService(
            $this->createMock(DownloadArchiveRepository::class),
            $files,
            $this->createMock(FolderRepository::class),
            $this->createMock(FolderTreeService::class),
            $this->createMock(FolderZipService::class),
            $this->createMock(FileEncryptionService::class),
            $this->createMock(EntityManagerInterface::class),
            new DatabaseConnectionGuardian($this->createMock(ManagerRegistry::class), new NullLogger()),
        );

        try {
            $service->createFromSelection($actor, static fn (): bool => true, [9], [], 1);
            self::fail('Expected ClientZipRequiredException');
        } catch (ClientZipRequiredException $e) {
            self::assertSame('zk.client_zip', $e->getMessage());
            self::assertSame(12, $e->totalBytes);
            self::assertCount(1, $e->entries);
            self::assertSame('zk01', $e->entries[0]['storageFormat']);
            self::assertSame('secret.txt', $e->entries[0]['entryName']);
        }
    }
}
