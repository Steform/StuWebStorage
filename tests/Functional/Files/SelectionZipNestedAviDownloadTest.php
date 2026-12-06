<?php

declare(strict_types=1);

namespace App\Tests\Functional\Files;

use App\Entity\DownloadArchive;
use App\Entity\DownloadTransferLease;
use App\Entity\Folder;
use App\Entity\SharedFile;
use App\Entity\User;
use App\Repository\DownloadArchiveRepository;
use App\Repository\DownloadTransferLeaseRepository;
use App\Repository\FolderAncestorRepository;
use App\Repository\FolderRepository;
use App\Repository\SharedFileRepository;
use App\Service\Download\ArchiveDownloadResource;
use App\Service\Download\EncryptedRangeReader;
use App\Tests\Stub\TestUserProvider;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;
use ZipArchive;

/**
 * @brief HTTP flow: nested folders, 2 MiB AVI uploads, then selection ZIP of /test/.
 * @date 2026-12-04
 * @author Stephane H.
 */
final class SelectionZipNestedAviDownloadTest extends WebTestCase
{
    private const FILE_BYTES = 2 * 1024 * 1024;

    private const ROOT_FOLDER_NAME = 'test';

    private const NESTED_FOLDER_NAME = 'test2';

    /** @var list<string> */
    private array $tempFiles = [];

    private ?int $ownerId = null;

    private string $csrfUpload = '';

    private string $csrfFolderCreate = '';

    /**
     * @brief Reset in-memory test users after each scenario.
     * @return void
     * @date 2026-12-04
     * @author Stephane H.
     */
    protected function tearDown(): void
    {
        $this->cleanupOwnerArtifacts();
        foreach ($this->tempFiles as $path) {
            if (is_string($path) && is_file($path)) {
                @unlink($path);
            }
        }
        $this->tempFiles = [];
        TestUserProvider::reset();
        parent::tearDown();
    }

    /**
     * @brief An uploader builds /test/test.avi plus /test/test2/*.avi, then the selection ZIP matches that tree.
     * @return void
     * @date 2026-12-04
     * @author Stephane H.
     */
    public function testUploaderDownloadsSelectedTestFolderTreeAsZip(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $user = $this->persistUploader();
        $this->ownerId = (int) $user->getId();
        $this->login($client, $user);
        $this->refreshCsrfTokens($client);

        $testFolder = $this->createFolder($client, self::ROOT_FOLDER_NAME, null);
        $rootAvi = $this->createAviFixture('test.avi');
        $this->uploadAvi($client, $testFolder, $rootAvi);

        $nestedFolder = $this->createFolder($client, self::NESTED_FOLDER_NAME, $testFolder);
        $nestedAvis = [
            $this->createAviFixture('test1.avi'),
            $this->createAviFixture('test2.avi'),
            $this->createAviFixture('test3.avi'),
        ];
        foreach ($nestedAvis as $fixture) {
            $this->uploadAvi($client, $nestedFolder, $fixture);
        }

        $rootFile = $this->requireOwnedFile($testFolder, 'test.avi');
        $zipPath = $this->downloadSelectionZip($client, [(int) $rootFile->getId()], [(int) $nestedFolder->getId()]);

        $expected = [
            'test.avi' => $rootAvi['sha256'],
            'test2/test1.avi' => $nestedAvis[0]['sha256'],
            'test2/test2.avi' => $nestedAvis[1]['sha256'],
            'test2/test3.avi' => $nestedAvis[2]['sha256'],
        ];
        $this->assertZipMatchesExpectedTree($zipPath, $expected);
    }

    /**
     * @brief Persist a dedicated user that is allowed to upload and create folders.
     * @return User
     * @date 2026-12-04
     * @author Stephane H.
     */
    private function persistUploader(): User
    {
        $suffix = bin2hex(random_bytes(8));
        $user = (new User())
            ->setEmail(sprintf('selzip-%s@example.test', $suffix))
            ->setPseudonym(sprintf('selzip-%s', $suffix))
            ->setPassword('test')
            ->setRoles(['ROLE_USER', 'ROLE_SHARE', 'ROLE_SHARE_SEND'])
            ->setActive(true)
            ->setSetupConfirmed(true)
            ->setTotpEnabled(false)
            ->setStorageQuotaBytes(0);

        $entityManager = $this->entityManager();
        $entityManager->persist($user);
        $entityManager->flush();
        self::assertNotNull($user->getId());

        return $user;
    }

    /**
     * @brief Authenticate a detached copy of a persisted user through the test firewall.
     * @param KernelBrowser $client HTTP client.
     * @param User $persisted Persisted account.
     * @return void
     * @date 2026-12-04
     * @author Stephane H.
     */
    private function login(KernelBrowser $client, User $persisted): void
    {
        $user = (new User())
            ->setEmail($persisted->getEmail())
            ->setPseudonym($persisted->getPseudonym())
            ->setPassword('test')
            ->setRoles($persisted->getRoles())
            ->setActive(true)
            ->setSetupConfirmed(true)
            ->setTotpEnabled(false)
            ->setStorageQuotaBytes(0);
        $id = new \ReflectionProperty(User::class, 'id');
        $id->setValue($user, $persisted->getId());
        TestUserProvider::register($user);
        $client->loginUser($user, 'main');
    }

    /**
     * @brief Create one owned folder through the HTTP endpoint.
     * @param KernelBrowser $client Authenticated client.
     * @param string $name Folder display name.
     * @param Folder|null $parent Parent folder or null for the owner root.
     * @return Folder
     * @date 2026-12-04
     * @author Stephane H.
     */
    private function createFolder(KernelBrowser $client, string $name, ?Folder $parent): Folder
    {
        $client->request('POST', '/files/folders/create', [
            '_csrf_token' => $this->csrfFolderCreate,
            'folder_name' => $name,
            'parent_folder_id' => $parent instanceof Folder ? (string) $parent->getId() : '0',
        ]);
        $status = $client->getResponse()->getStatusCode();
        self::assertContains(
            $status,
            [Response::HTTP_FOUND, Response::HTTP_SEE_OTHER, Response::HTTP_OK],
            'Folder create failed with HTTP '.$status.': '.substr((string) $client->getResponse()->getContent(), 0, 500),
        );

        $this->entityManager()->clear();
        $folder = $this->folderRepository()->findOneByOwnerParentAndNormalizedName(
            (int) $this->ownerId,
            $parent instanceof Folder ? $this->folderRepository()->find($parent->getId()) : null,
            Folder::normalizeName($name),
        );
        self::assertInstanceOf(Folder::class, $folder, sprintf('Folder "%s" was not persisted.', $name));

        return $folder;
    }

    /**
     * @brief Upload one AVI into the given folder through the JSON upload endpoint.
     * @param KernelBrowser $client Authenticated client.
     * @param Folder $folder Destination folder.
     * @param array{name: string, path: string, sha256: string, size: int} $fixture Generated AVI payload.
     * @return void
     * @date 2026-12-04
     * @author Stephane H.
     */
    private function uploadAvi(KernelBrowser $client, Folder $folder, array $fixture): void
    {
        $client->request(
            'POST',
            '/files/upload',
            [
                '_csrf_token' => $this->csrfUpload,
                'target_folder_id' => (string) $folder->getId(),
            ],
            [
                'file' => new UploadedFile($fixture['path'], $fixture['name'], 'video/x-msvideo', null, true),
            ],
            $this->jsonHeaders(),
        );
        $response = $client->getResponse();
        self::assertSame(
            Response::HTTP_OK,
            $response->getStatusCode(),
            'Upload of '.$fixture['name'].' failed: '.substr((string) $response->getContent(), 0, 500),
        );
        $payload = $this->decodeJson($response->getContent());
        self::assertSame('ok', $payload['status'] ?? null, 'Upload JSON was not ok: '.json_encode($payload));
    }

    /**
     * @brief Prepare the selection ZIP over HTTP, authorize delivery, then materialize the virtual archive.
     *
     * PHPUnit cannot capture GET /dl/archive because RangeStreamResponder flushes every output buffer.
     * HEAD validates the grant; ArchiveDownloadResource is the same stream the GET delivery uses.
     *
     * @param KernelBrowser $client Authenticated client.
     * @param list<int> $fileIds Selected file identifiers (items in /test/).
     * @param list<int> $folderIds Selected folder identifiers (the test2 subdirectory).
     * @return string Absolute path of the downloaded ZIP.
     * @date 2026-12-04
     * @author Stephane H.
     */
    private function downloadSelectionZip(KernelBrowser $client, array $fileIds, array $folderIds): string
    {
        $client->request(
            'GET',
            '/files/download-selection-zip',
            [
                'ids' => $fileIds,
                'folder_ids' => $folderIds,
            ],
            [],
            $this->jsonHeaders(),
        );
        $prepare = $client->getResponse();
        self::assertSame(
            Response::HTTP_OK,
            $prepare->getStatusCode(),
            'Selection ZIP prepare failed: '.substr((string) $prepare->getContent(), 0, 800),
        );
        $payload = $this->decodeJson($prepare->getContent());
        self::assertSame('ok', $payload['status'] ?? null, 'Selection ZIP JSON was not ok: '.json_encode($payload));
        $token = (string) ($payload['token'] ?? '');
        $grant = (string) ($payload['download_grant'] ?? '');
        $downloadUrl = (string) ($payload['download_url'] ?? '');
        self::assertNotSame('', $token);
        self::assertNotSame('', $grant);
        self::assertNotSame('', $downloadUrl);

        $client->request('HEAD', $downloadUrl, ['g' => $grant]);
        $head = $client->getResponse();
        self::assertSame(
            Response::HTTP_OK,
            $head->getStatusCode(),
            'Archive delivery HEAD failed with HTTP '.$head->getStatusCode(),
        );

        $this->entityManager()->clear();
        $archive = $this->downloadArchiveRepository()->findOneByToken($token);
        self::assertInstanceOf(DownloadArchive::class, $archive);
        self::assertTrue($archive->isReady(), 'Selection archive is not ready.');

        $resource = ArchiveDownloadResource::fromReadyArchive(
            $archive,
            $this->sharedFileRepository(),
            static::getContainer()->get(EncryptedRangeReader::class),
        );
        $blob = '';
        $written = $resource->readRange(0, $resource->getSize(), static function (string $chunk) use (&$blob): void {
            $blob .= $chunk;
        });
        self::assertSame($resource->getSize(), $written);
        self::assertSame($written, strlen($blob));
        self::assertGreaterThan(0, strlen($blob), 'Downloaded ZIP body was empty.');

        $zipPath = tempnam(sys_get_temp_dir(), 'selzip_');
        self::assertIsString($zipPath);
        $this->tempFiles[] = $zipPath;
        file_put_contents($zipPath, $blob);

        return $zipPath;
    }

    /**
     * @brief Assert the ZIP contains test.avi and the test2/ subtree with matching SHA-256 payloads.
     * @param string $zipPath Downloaded archive path.
     * @param array<string, string> $expected Map of ZIP entry path to SHA-256.
     * @return void
     * @date 2026-12-04
     * @author Stephane H.
     */
    private function assertZipMatchesExpectedTree(string $zipPath, array $expected): void
    {
        $zip = new ZipArchive();
        self::assertTrue($zip->open($zipPath) === true, 'Downloaded payload is not a readable ZIP.');

        $names = [];
        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $name = $zip->getNameIndex($i);
            if (!is_string($name) || str_ends_with($name, '/')) {
                continue;
            }
            $names[] = $name;
        }
        sort($names);
        $expectedNames = array_keys($expected);
        sort($expectedNames);
        self::assertSame($expectedNames, $names, 'ZIP entry paths do not match the /test/ selection.');
        self::assertContains('test.avi', $names);
        self::assertContains('test2/test1.avi', $names);
        self::assertContains('test2/test2.avi', $names);
        self::assertContains('test2/test3.avi', $names);

        foreach ($expected as $entryName => $sha256) {
            $contents = $zip->getFromName($entryName);
            self::assertIsString($contents, 'Missing ZIP entry '.$entryName);
            self::assertSame(self::FILE_BYTES, strlen($contents), $entryName.' is not 2 MiB.');
            self::assertSame($sha256, hash('sha256', $contents), 'ZIP payload mismatch for '.$entryName);
        }
        $zip->close();
    }

    /**
     * @brief Build a 2 MiB AVI-like file on disk with a known SHA-256.
     * @param string $name File display name.
     * @return array{name: string, path: string, sha256: string, size: int}
     * @date 2026-12-04
     * @author Stephane H.
     */
    private function createAviFixture(string $name): array
    {
        $path = tempnam(sys_get_temp_dir(), 'avi_');
        self::assertIsString($path);
        $this->tempFiles[] = $path;
        $payload = random_bytes(self::FILE_BYTES);
        file_put_contents($path, $payload);

        return [
            'name' => $name,
            'path' => $path,
            'sha256' => hash('sha256', $payload),
            'size' => self::FILE_BYTES,
        ];
    }

    /**
     * @brief Load one owned file by original name inside a folder.
     * @param Folder $folder Parent folder.
     * @param string $originalName Display name.
     * @return SharedFile
     * @date 2026-12-04
     * @author Stephane H.
     */
    private function requireOwnedFile(Folder $folder, string $originalName): SharedFile
    {
        $this->entityManager()->clear();
        $managedFolder = $this->folderRepository()->find($folder->getId());
        self::assertInstanceOf(Folder::class, $managedFolder);
        $rows = $this->sharedFileRepository()->findBy([
            'ownerUserId' => (int) $this->ownerId,
            'folder' => $managedFolder,
        ]);
        foreach ($rows as $row) {
            if ($row instanceof SharedFile && $row->getOriginalFileName() === $originalName) {
                return $row;
            }
        }

        self::fail(sprintf('Owned file "%s" was not found in folder %d.', $originalName, (int) $folder->getId()));
    }

    /**
     * @brief Load CSRF tokens from the files page after login.
     * @param KernelBrowser $client Authenticated client.
     * @return void
     * @date 2026-12-04
     * @author Stephane H.
     */
    private function refreshCsrfTokens(KernelBrowser $client): void
    {
        $crawler = $client->request('GET', '/files');
        self::assertSame(
            Response::HTTP_OK,
            $client->getResponse()->getStatusCode(),
            'Files index must be reachable for the uploader. Body: '.substr((string) $client->getResponse()->getContent(), 0, 500),
        );
        $this->csrfUpload = (string) $crawler->filterXPath('//form[@id="files-upload-form"]//input[@name="_csrf_token"]')->attr('value');
        $this->csrfFolderCreate = (string) $crawler->filterXPath('//*[@id="filesCreateFolderModal"]//input[@name="_csrf_token"]')->attr('value');
        self::assertNotSame('', $this->csrfUpload, 'Upload CSRF token is missing from /files.');
        self::assertNotSame('', $this->csrfFolderCreate, 'Folder-create CSRF token is missing from /files.');
    }

    /**
     * @brief Headers used by JSON upload and archive-prepare clients.
     * @return array<string, string>
     * @date 2026-12-04
     * @author Stephane H.
     */
    private function jsonHeaders(): array
    {
        return [
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
        ];
    }

    /**
     * @brief Decode a JSON HTTP body or fail the test.
     * @param string|false $raw Raw response body.
     * @return array<string, mixed>
     * @date 2026-12-04
     * @author Stephane H.
     */
    private function decodeJson(string|false $raw): array
    {
        $decoded = json_decode((string) $raw, true);
        self::assertIsArray($decoded, 'Response is not JSON: '.substr((string) $raw, 0, 500));

        return $decoded;
    }

    /**
     * @brief Remove folders, files, archives, leases and the dedicated user created by this test.
     * @return void
     * @date 2026-12-04
     * @author Stephane H.
     */
    private function cleanupOwnerArtifacts(): void
    {
        if ($this->ownerId === null || $this->ownerId < 1) {
            return;
        }
        if (!self::$booted) {
            return;
        }

        $entityManager = $this->entityManager();
        $ownerId = $this->ownerId;

        $archives = $this->downloadArchiveRepository()->findBy(['ownerUserId' => $ownerId]);
        foreach ($archives as $archive) {
            if ($archive instanceof DownloadArchive) {
                $this->downloadArchiveRepository()->remove($archive, false);
            }
        }

        $leases = $this->downloadTransferLeaseRepository()->findBy(['actorId' => (string) $ownerId]);
        foreach ($leases as $lease) {
            if ($lease instanceof DownloadTransferLease) {
                $entityManager->remove($lease);
            }
        }

        $files = $this->sharedFileRepository()->findBy(['ownerUserId' => $ownerId]);
        foreach ($files as $file) {
            if (!$file instanceof SharedFile) {
                continue;
            }
            $storagePath = $file->getStoragePath();
            $entityManager->remove($file);
            if (is_string($storagePath) && $storagePath !== '' && is_file($storagePath)) {
                @unlink($storagePath);
            }
            $indexPath = $storagePath.'.cvf2idx';
            if (is_string($storagePath) && is_file($indexPath)) {
                @unlink($indexPath);
            }
        }

        $folders = $this->folderRepository()->findBy(['ownerUserId' => $ownerId], ['id' => 'DESC']);
        $ancestorRepository = static::getContainer()->get(FolderAncestorRepository::class);
        foreach ($folders as $folder) {
            if ($folder instanceof Folder && $folder->getId() !== null) {
                $ancestorRepository->deleteByFolderId((int) $folder->getId());
            }
        }
        foreach ($folders as $folder) {
            if ($folder instanceof Folder) {
                $entityManager->remove($folder);
            }
        }

        $user = $entityManager->find(User::class, $ownerId);
        if ($user instanceof User) {
            $entityManager->remove($user);
        }

        $entityManager->flush();
        $sharedDir = static::getContainer()->getParameter('kernel.project_dir').'/var/shared/'.$ownerId;
        if (is_dir($sharedDir)) {
            @rmdir($sharedDir);
        }
        $this->ownerId = null;
    }

    /**
     * @brief Doctrine entity manager from the booted test container.
     * @return EntityManagerInterface
     * @date 2026-12-04
     * @author Stephane H.
     */
    private function entityManager(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    /**
     * @brief Folder repository from the booted test container.
     * @return FolderRepository
     * @date 2026-12-04
     * @author Stephane H.
     */
    private function folderRepository(): FolderRepository
    {
        return static::getContainer()->get(FolderRepository::class);
    }

    /**
     * @brief Shared file repository from the booted test container.
     * @return SharedFileRepository
     * @date 2026-12-04
     * @author Stephane H.
     */
    private function sharedFileRepository(): SharedFileRepository
    {
        return static::getContainer()->get(SharedFileRepository::class);
    }

    /**
     * @brief Download archive repository from the booted test container.
     * @return DownloadArchiveRepository
     * @date 2026-12-04
     * @author Stephane H.
     */
    private function downloadArchiveRepository(): DownloadArchiveRepository
    {
        return static::getContainer()->get(DownloadArchiveRepository::class);
    }

    /**
     * @brief Download lease repository from the booted test container.
     * @return DownloadTransferLeaseRepository
     * @date 2026-12-04
     * @author Stephane H.
     */
    private function downloadTransferLeaseRepository(): DownloadTransferLeaseRepository
    {
        return static::getContainer()->get(DownloadTransferLeaseRepository::class);
    }
}
