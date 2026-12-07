<?php

declare(strict_types=1);

namespace App\Tests\Functional\Files;

use PHPUnit\Framework\TestCase;

/**
 * @brief Contracts for E4 OPS metadata retention and purge command.
 * @date 2026-11-27
 * @author Stephane H.
 */
final class OperationsExpiredPurgeContractTest extends TestCase
{
    /**
     * @param string $relativePath Relative path.
     * @return string
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function readSource(string $relativePath): string
    {
        $root = dirname(__DIR__, 3);
        $path = $root.DIRECTORY_SEPARATOR.$relativePath;

        return is_readable($path) ? (string) file_get_contents($path) : '';
    }

    /**
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testPurgeExpiredCommandAndServicesExist(): void
    {
        $root = dirname(__DIR__, 3);
        self::assertFileExists($root.'/src/Command/PurgeExpiredOperationsCommand.php');
        self::assertFileExists($root.'/src/Service/File/OpsRetention.php');
        self::assertFileExists($root.'/src/Service/File/OperationsExpiredPurgeService.php');
        self::assertFileExists($root.'/src/Service/File/ChunkUploadOpsService.php');

        $cmd = $this->readSource('src/Command/PurgeExpiredOperationsCommand.php');
        self::assertStringContainsString("name: 'app:operations:purge-expired'", $cmd);
        self::assertStringContainsString('OperationsExpiredPurgeService', $cmd);

        $retention = $this->readSource('src/Service/File/OpsRetention.php');
        self::assertStringContainsString('TERMINAL_SECONDS = 86400', $retention);

        $extract = $this->readSource('src/Service/File/ZipExtractService.php');
        self::assertStringContainsString('finished_at', $extract);
        self::assertStringContainsString('purgeExpiredGlobally', $extract);
        self::assertStringContainsString('OpsRetention::TERMINAL_SECONDS', $extract);

        $encrypt = $this->readSource('src/Service/File/UploadEncryptJobService.php');
        self::assertStringContainsString('purgeExpiredGlobally', $encrypt);
        self::assertStringContainsString('keepLiveCipher = $status === self::STATUS_DONE', $encrypt);

        $center = $this->readSource('public/js/files-operations-center.js');
        self::assertStringContainsString('pruneLocalTasksAbsentFromServer', $center);
        self::assertStringContainsString('dropAbsentFromServer', $this->readSource('public/js/files-operations.js'));

        $list = $this->readSource('src/Service/File/OperationsListService.php');
        self::assertStringContainsString('isArchiveWithinOpsRetention', $list);
        self::assertStringContainsString('filterOpsTasksWithKnownStatus', $list);
        self::assertStringContainsString('filterOpsTasksByRetention', $list);
        self::assertStringContainsString('purgeExpiredForOwnerOpportunistic', $list);
        self::assertStringNotContainsString('purgeAllExpired', $list);

        $purge = $this->readSource('src/Service/File/OperationsExpiredPurgeService.php');
        self::assertStringContainsString('isOpsTaskVisible', $this->readSource('src/Service/File/OpsRetention.php'));
        self::assertStringContainsString('purgeExpiredForOwnerOpportunistic', $purge);
        self::assertStringContainsString('OWNER_PURGE_THROTTLE_SECONDS = 300', $purge);
    }
}