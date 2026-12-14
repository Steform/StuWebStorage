<?php

declare(strict_types=1);

namespace App\Service\File;

use App\Entity\SharedFile;
use App\Entity\ZkFileGrantKey;
use App\Entity\ZkFileKey;
use App\Repository\PublicDownloadChallengeRepository;
use App\Repository\ShareGrantRepository;
use App\Repository\SharedFileRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * @brief Delete SharedFile rows that are not CVF3 or ZK01.
 * @date 2026-12-10
 * @author Stephane H.
 */
final class LegacyCipherPurgeService
{
    /**
     * @brief Wire repositories used when removing one file aggregate.
     * @param SharedFileRepository $sharedFileRepository File listing.
     * @param LegacyStorageFormatProbe $probe Magic-byte classifier.
     * @param ShareGrantRepository $shareGrantRepository Grants and ZK grant envelopes.
     * @param PublicDownloadChallengeRepository $publicDownloadChallengeRepository Public OTP rows.
     * @param EntityManagerInterface $entityManager Doctrine entity manager.
     * @return void
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function __construct(
        private readonly SharedFileRepository $sharedFileRepository,
        private readonly LegacyStorageFormatProbe $probe,
        private readonly ShareGrantRepository $shareGrantRepository,
        private readonly PublicDownloadChallengeRepository $publicDownloadChallengeRepository,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @brief Scan every shared file and optionally delete legacy storage.
     * @param bool $execute When false, only report.
     * @param list<int>|null $onlyIds When set, scan only these rows. Null scans every shared file.
     * @return array{
     *     counts: array<string, int>,
     *     candidates: list<array{id: int, class: string, path: string, name: string, ownerId: int}>,
     *     deleted: int,
     *     errors: list<string>
     * }
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function run(bool $execute, ?array $onlyIds = null): array
    {
        $counts = [
            LegacyStorageFormatProbe::CLASS_CVF3 => 0,
            LegacyStorageFormatProbe::CLASS_ZK01 => 0,
            LegacyStorageFormatProbe::CLASS_CVF2 => 0,
            LegacyStorageFormatProbe::CLASS_V1 => 0,
            LegacyStorageFormatProbe::CLASS_UNREADABLE => 0,
            LegacyStorageFormatProbe::CLASS_MISSING => 0,
        ];
        $candidates = [];
        $errors = [];
        $deleted = 0;

        /** @var list<SharedFile> $files */
        $files = $this->sharedFileRepository->findAll();
        foreach ($files as $file) {
            $fileId = (int) ($file->getId() ?? 0);
            if ($onlyIds !== null && !in_array($fileId, $onlyIds, true)) {
                continue;
            }
            if ($file->isZk01()) {
                ++$counts[LegacyStorageFormatProbe::CLASS_ZK01];
                continue;
            }
            $path = $file->getStoragePath();
            $class = $this->probe->classifyPath($path);
            if (!isset($counts[$class])) {
                $class = LegacyStorageFormatProbe::CLASS_UNREADABLE;
            }
            ++$counts[$class];
            if (!$this->probe->isPurgeCandidate($class)) {
                continue;
            }
            $candidates[] = [
                'id' => $fileId,
                'class' => $class,
                'path' => $path,
                'name' => $file->getOriginalFileName(),
                'ownerId' => $file->getOwnerUserId(),
            ];
            if (!$execute || $fileId < 1) {
                continue;
            }
            try {
                $this->deleteAggregate($file, $path, $class);
                ++$deleted;
            } catch (\Throwable $e) {
                $errors[] = sprintf('id=%d: %s', $fileId, $e->getMessage());
            }
        }

        return [
            'counts' => $counts,
            'candidates' => $candidates,
            'deleted' => $deleted,
            'errors' => $errors,
        ];
    }

    /**
     * @brief Remove ciphertext, sidecars, grants and the row.
     * @param SharedFile $sharedFile Target file.
     * @param string $path Storage path.
     * @param string $class Probe class. CVF3 and ZK01 are refused.
     * @return void
     * @date 2026-12-10
     * @author Stephane H.
     */
    private function deleteAggregate(SharedFile $sharedFile, string $path, string $class): void
    {
        if ($class === LegacyStorageFormatProbe::CLASS_CVF3 || $class === LegacyStorageFormatProbe::CLASS_ZK01) {
            throw new \RuntimeException('Refusing to delete current storage.');
        }
        if ($path !== '' && $class !== LegacyStorageFormatProbe::CLASS_MISSING && is_file($path)) {
            @unlink($path);
        }
        if ($path !== '') {
            @unlink($path.'.cvf2idx');
            @unlink($path.'.cvf2idx.tmp');
        }
        $fileId = (int) ($sharedFile->getId() ?? 0);
        if ($fileId > 0) {
            $this->entityManager->createQuery('DELETE FROM '.ZkFileKey::class.' zk WHERE zk.sharedFileId = :id')
                ->setParameter('id', $fileId)
                ->execute();
            $this->entityManager->createQuery('DELETE FROM '.ZkFileGrantKey::class.' g WHERE g.sharedFileId = :id')
                ->setParameter('id', $fileId)
                ->execute();
        }
        $this->shareGrantRepository->deleteBySharedFileId($fileId);
        $this->publicDownloadChallengeRepository->deleteByPublicToken($sharedFile->getPublicToken());
        $this->entityManager->remove($sharedFile);
        $this->entityManager->flush();
    }
}