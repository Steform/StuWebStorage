<?php

declare(strict_types=1);

namespace App\Tests\Functional\Share;

use App\Entity\DownloadArchive;
use App\Entity\Folder;
use App\Entity\SharedFile;
use App\Repository\DownloadArchiveRepository;
use App\Repository\FolderRepository;
use App\Repository\SharedFileRepository;
use App\Service\Download\ArchiveDownloadResource;
use App\Service\Download\DownloadArchiveService;
use App\Service\Download\DownloadGrantService;
use App\Service\Download\EncryptedRangeReader;
use App\Service\Download\VirtualZipLayout;
use App\Service\File\FileEncryptionService;
use App\Service\File\V2SegmentIndexService;
use App\Service\Infrastructure\DatabaseConnectionGuardian;
use App\Service\Share\FolderTreeService;
use App\Service\Share\FolderZipService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionProperty;
use ZipArchive;

/**
 * @brief Public folder archives are virtual Zip64 STORE streams, not in-memory ZipArchive builds.
 * @date 2026-11-27
 * @author Stephane H.
 */
final class PublicVirtualZipTest extends TestCase
{
    private const ENCRYPTION_KEY = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    /**
     * @brief Three encrypted files stream as one ZIP that unzip accepts.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testThreePublicFilesStreamAsZip64Store(): void
    {
        $encryption = new FileEncryptionService(self::ENCRYPTION_KEY);
        $reader = new EncryptedRangeReader($encryption, new V2SegmentIndexService($encryption));
        $plaintexts = ['a.txt' => 'alpha', 'b.txt' => 'bravo', 'c.txt' => 'charlie'];
        $files = [];
        $entries = [];
        $layoutEntries = [];
        $cleanup = [];

        try {
            $id = 1;
            foreach ($plaintexts as $name => $plain) {
                $plainPath = tempnam(sys_get_temp_dir(), 'pubzip_plain_');
                $storage = tempnam(sys_get_temp_dir(), 'pubzip_enc_');
                self::assertIsString($plainPath);
                self::assertIsString($storage);
                file_put_contents($plainPath, $plain);
                $fingerprints = $encryption->encryptPlainFileToV2Storage($plainPath, $storage);
                $cleanup[] = $plainPath;
                $cleanup[] = $storage;
                $cleanup[] = $storage.'.cvf2idx';

                $file = new SharedFile(1, $storage, 'public', 'token-'.$id, $name, strlen($plain));
                $this->setId($file, $id);
                $file->setContentCrc32((int) $fingerprints['content_crc32']);
                $files[$id] = $file;
                $mtime = $file->getUpdatedAt()->getTimestamp();
                $entries[] = [
                    'fileId' => $id,
                    'entryName' => $name,
                    'size' => strlen($plain),
                    'mtime' => $mtime,
                    'crc32' => (int) $fingerprints['content_crc32'],
                ];
                $layoutEntries[] = [
                    'name' => $name,
                    'size' => strlen($plain),
                    'mtime' => $mtime,
                    'crc32' => (int) $fingerprints['content_crc32'],
                ];
                ++$id;
            }

            $layout = VirtualZipLayout::fromEntries($layoutEntries);
            $archive = new DownloadArchive(
                bin2hex(random_bytes(16)),
                DownloadArchive::KIND_PUBLIC_FOLDER,
                DownloadGrantService::ACTOR_PUBLIC_CHALLENGE,
                '9',
                'docs.zip',
                new \DateTimeImmutable('+1 day'),
            );
            $archive->setEntriesJson($entries);
            $archive->setTotalBytes($layout->getTotalSize());
            $archive->setStatus(DownloadArchive::STATUS_READY);
            $archive->setEtag('"public-zip"');

            $repository = $this->createMock(SharedFileRepository::class);
            $repository->method('find')->willReturnCallback(
                static fn (int $fileId): ?SharedFile => $files[$fileId] ?? null,
            );

            $before = memory_get_peak_usage(true);
            $resource = ArchiveDownloadResource::fromReadyArchive($archive, $repository, $reader);
            $blob = '';
            $written = $resource->readRange(0, $resource->getSize(), static function (string $chunk) use (&$blob): void {
                $blob .= $chunk;
            });
            self::assertSame($resource->getSize(), $written);
            self::assertSame($written, strlen($blob));
            self::assertLessThan(32 * 1024 * 1024, memory_get_peak_usage(true) - $before);

            $zipPath = tempnam(sys_get_temp_dir(), 'pubzip_out_');
            self::assertIsString($zipPath);
            $cleanup[] = $zipPath;
            file_put_contents($zipPath, $blob);

            $zip = new ZipArchive();
            self::assertTrue($zip->open($zipPath) === true);
            self::assertSame('alpha', $zip->getFromName('a.txt'));
            self::assertSame('bravo', $zip->getFromName('b.txt'));
            self::assertSame('charlie', $zip->getFromName('c.txt'));
            $zip->close();

            $unzip = trim((string) shell_exec('command -v unzip'));
            if ($unzip !== '') {
                exec(escapeshellarg($unzip).' -t '.escapeshellarg($zipPath), $output, $code);
                self::assertSame(0, $code, implode("\n", $output));
            }
        } finally {
            foreach ($cleanup as $path) {
                if (is_string($path) && is_file($path)) {
                    @unlink($path);
                }
            }
        }
    }

    /**
     * @brief Public folder creation keeps only active public files and uses archive limits.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testCreateFromPublicFolderKeepsActiveFilesOnly(): void
    {
        $folder = new Folder(4, 'Docs');
        $this->setId($folder, 5);
        $publicFile = new SharedFile(4, '/tmp/a', 'public', 'pub-a', 'a.txt', 3);
        $this->setId($publicFile, 1);
        $publicFile->setFolder($folder);
        $publicFile->setContentCrc32(11);
        $privateFile = new SharedFile(4, '/tmp/b', 'private', 'priv-b', 'b.txt', 3);
        $this->setId($privateFile, 2);
        $privateFile->setFolder($folder);

        $saved = null;
        $archive = $this->service(
            static function (DownloadArchive $archive) use (&$saved): void {
                $saved = $archive;
            },
            0,
            10000,
            $this->treeFor($folder),
            $this->filesFor([$publicFile, $privateFile]),
        )->createFromPublicFolder($folder, '15');
        self::assertSame($saved, $archive);
        self::assertSame(DownloadArchive::KIND_PUBLIC_FOLDER, $archive->getKind());
        self::assertSame(DownloadGrantService::ACTOR_PUBLIC_CHALLENGE, $archive->getActorType());
        self::assertSame('15', $archive->getActorId());
        self::assertSame(DownloadArchive::STATUS_READY, $archive->getStatus());
        self::assertCount(1, $archive->getEntriesJson());
        self::assertSame('Docs/a.txt', $archive->getEntriesJson()[0]['entryName']);
    }

    /**
     * @brief An empty public subtree is rejected before any archive row is stored.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testCreateFromPublicFolderRejectsEmptySubtree(): void
    {
        $folder = new Folder(4, 'Docs');
        $this->setId($folder, 5);
        $service = $this->service(
            static function (): void {
            },
            0,
            10000,
            $this->treeFor($folder),
            $this->filesFor([]),
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('download.public_folder.zip_empty');
        $service->createFromPublicFolder($folder, '15');
    }

    /**
     * @brief Entry and byte caps use the shared archive limits.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testCreateFromPublicFolderMapsArchiveLimits(): void
    {
        $folder = new Folder(4, 'Docs');
        $this->setId($folder, 5);
        $first = new SharedFile(4, '/tmp/a', 'public', 'pub-a', 'a.txt', 8);
        $second = new SharedFile(4, '/tmp/b', 'public', 'pub-b', 'b.txt', 8);
        $this->setId($first, 1);
        $this->setId($second, 2);
        $first->setFolder($folder);
        $second->setFolder($folder);
        $first->setContentCrc32(1);
        $second->setContentCrc32(2);

        $limited = $this->service(
            static function (): void {
            },
            0,
            1,
            $this->treeFor($folder),
            $this->filesFor([$first, $second]),
        );
        try {
            $limited->createFromPublicFolder($folder, '15');
            self::fail('Expected entry limit');
        } catch (\RuntimeException $e) {
            self::assertSame('download.public_folder.zip_limit_files', $e->getMessage());
        }

        $bytes = $this->service(
            static function (): void {
            },
            4,
            10000,
            $this->treeFor($folder),
            $this->filesFor([$first]),
        );
        try {
            $bytes->createFromPublicFolder($folder, '15');
            self::fail('Expected byte limit');
        } catch (\RuntimeException $e) {
            self::assertSame('download.public_folder.zip_limit_bytes', $e->getMessage());
        }
    }

    /**
     * @brief The temp ZIP builder and addFromString path are gone.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testInMemoryZipBuilderIsAbsent(): void
    {
        $root = dirname(__DIR__, 3);
        self::assertFileDoesNotExist($root.'/src/Service/Share/PublicFolderZipService.php');
        $source = (string) file_get_contents($root.'/src/Service/Share/FolderZipService.php');
        self::assertStringNotContainsString('addFromString', $source);
        self::assertStringNotContainsString('ZipArchive', $source);
        self::assertStringNotContainsString('decryptFromStorage', $source);
    }

    /**
     * @param callable(DownloadArchive): void $onSave Save spy.
     * @param int $maxTotalBytes Payload cap.
     * @param int $maxEntries Entry cap.
     * @param FolderTreeService $tree Folder tree collaborator.
     * @param SharedFileRepository $files File collaborator.
     * @return DownloadArchiveService
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function service(
        callable $onSave,
        int $maxTotalBytes,
        int $maxEntries,
        FolderTreeService $tree,
        SharedFileRepository $files,
    ): DownloadArchiveService {
        $archives = $this->createMock(DownloadArchiveRepository::class);
        $archives->method('save')->willReturnCallback($onSave);

        return new DownloadArchiveService(
            $archives,
            $files,
            $this->createMock(FolderRepository::class),
            $tree,
            new FolderZipService(),
            $this->createMock(FileEncryptionService::class),
            $this->createMock(EntityManagerInterface::class),
            new DatabaseConnectionGuardian($this->createMock(ManagerRegistry::class), new NullLogger()),
            3600,
            $maxTotalBytes,
            $maxEntries,
            20,
        );
    }

    /**
     * @param Folder $folder Root folder.
     * @return FolderTreeService
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function treeFor(Folder $folder): FolderTreeService
    {
        $tree = $this->createMock(FolderTreeService::class);
        $tree->method('collectSubtreeFolders')->willReturn([$folder]);

        return $tree;
    }

    /**
     * @param list<SharedFile> $rows Files returned for the folder.
     * @return SharedFileRepository
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function filesFor(array $rows): SharedFileRepository
    {
        $files = $this->createMock(SharedFileRepository::class);
        $files->method('findBy')->willReturn($rows);

        return $files;
    }

    /**
     * @param object $object Entity.
     * @param int $id Identifier.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function setId(object $object, int $id): void
    {
        $property = new ReflectionProperty($object, 'id');
        $property->setValue($object, $id);
    }
}
