<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Audit;

use App\Service\Audit\DownloadDiagnosticLogger;

/**
 * @brief In-memory diagnostic logger for correlation assertions.
 * @date 2026-11-27
 * @author Stephane H.
 */
final class CapturingDiagnosticLogger extends DownloadDiagnosticLogger
{
    /** @var list<array{downloadId: string, phase: string, status: string, context: array<string, mixed>}> */
    public array $events = [];

    /**
     * @brief Record one event instead of writing a row.
     * @param string $downloadId Correlation identifier.
     * @param string $phase Lifecycle phase.
     * @param string $status Event status.
     * @param array<string, mixed> $context Optional context payload.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function log(string $downloadId, string $phase, string $status, array $context = []): void
    {
        $this->events[] = [
            'downloadId' => $downloadId,
            'phase' => $phase,
            'status' => $status,
            'context' => $context,
        ];
    }
}
