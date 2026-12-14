<?php

declare(strict_types=1);

namespace App\Service\Download;

/**
 * @brief Outcome of one download-grant lease check.
 * @date 2026-11-27
 * @author Stephane H.
 */
final readonly class DownloadLeaseDecision
{
    /**
     * @brief Record whether the request may proceed.
     * @param bool $allowed Whether delivery may start.
     * @param int $httpStatus HTTP status when denied, 200 when allowed.
     * @param string|null $errorCode Machine code when denied.
     * @param bool $persisted Whether the lease row was written.
     * @param string|null $holder Browser secret to set on the response, when binding is on.
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function __construct(
        public bool $allowed,
        public int $httpStatus,
        public ?string $errorCode,
        public bool $persisted,
        public ?string $holder = null,
    ) {
    }
}
