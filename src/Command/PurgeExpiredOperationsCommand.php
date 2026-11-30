<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\File\OperationsExpiredPurgeService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * @brief Remove OPS metadata older than terminal retention (24h after finished_at).
 * @date 2026-11-27
 * @author Stephane H.
 */
#[AsCommand(
    name: 'app:operations:purge-expired',
    description: 'Purge Famille B operation metadata past terminal retention (does not delete SharedFile)',
)]
final class PurgeExpiredOperationsCommand extends Command
{
  /**
     * @brief Construct command.
     * @param OperationsExpiredPurgeService $operationsExpiredPurgeService Global purge service.
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function __construct(
        private readonly OperationsExpiredPurgeService $operationsExpiredPurgeService,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $summary = $this->operationsExpiredPurgeService->purgeAllExpired();

        $io->success(sprintf(
            'Purged %d expired OPS metadata file(s); %d error(s).',
            $summary['total_removed'],
            $summary['total_errors'],
        ));
        $io->table(
            ['Scope', 'Removed', 'Errors'],
            [
                ['Encrypt jobs (var/tasks)', (string) $summary['encrypt_removed'], (string) $summary['encrypt_errors']],
                ['ZIP extract (var/extract)', (string) $summary['extract_removed'], (string) $summary['extract_errors']],
                ['Chunk sessions (var/chunk_upload)', (string) $summary['chunk_removed'], (string) $summary['chunk_errors']],
                ['Upload snapshots (var/ops/chunk_upload)', (string) $summary['snapshot_removed'], (string) $summary['snapshot_errors']],
            ],
        );

        return $summary['total_errors'] > 0 ? Command::FAILURE : Command::SUCCESS;
    }
}