<?php

declare(strict_types=1);

namespace App\Service\Download;

use RuntimeException;

/**
 * @brief The selection contains ZK01 files; the browser must assemble the ZIP.
 * @date 2026-12-10
 * @author Stephane H.
 */
final class ClientZipRequiredException extends RuntimeException
{
    /**
     * @brief Store the entry list the browser needs.
     * @param list<array{fileId: int, entryName: string, size: int, storageFormat: string}> $entries Zip entries.
     * @param int $totalBytes Sum of plaintext sizes.
     * @param string $fileName Suggested ZIP name.
     * @return void
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function __construct(
        public readonly array $entries,
        public readonly int $totalBytes,
        public readonly string $fileName,
    ) {
        parent::__construct('zk.client_zip');
    }
}
