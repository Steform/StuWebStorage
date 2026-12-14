<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\File\LegacyCipherPurgeService;
use App\Service\File\LegacyStorageFormatProbe;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * @brief List or delete every storage ancestor of CVF3 and ZK01.
 * @date 2026-12-10
 * @author Stephane H.
 */
#[AsCommand(
    name: 'app:files:purge-legacy-cipher',
    description: 'Delete SharedFile rows that are not CVF3 or ZK01 (v1 of any size, CVF2, unreadable, missing)',
)]
final class PurgeLegacyCipherCommand extends Command
{
    /**
     * @brief Construct command.
     * @param LegacyCipherPurgeService $purgeService Purge orchestration.
     * @return void
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function __construct(
        private readonly LegacyCipherPurgeService $purgeService,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('execute', null, InputOption::VALUE_NONE, 'Delete legacy files (default is dry-run)')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Report only (default)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $execute = (bool) $input->getOption('execute');
        if (!$execute) {
            $io->note('Dry-run. Read unreadable and missing ids, then pass --execute to delete every ancestor of CVF3 and ZK01.');
        }

        $result = $this->purgeService->run($execute);
        $counts = $result['counts'];
        $io->table(
            ['Class', 'Files'],
            [
                [LegacyStorageFormatProbe::CLASS_CVF3, (string) $counts[LegacyStorageFormatProbe::CLASS_CVF3]],
                [LegacyStorageFormatProbe::CLASS_ZK01, (string) $counts[LegacyStorageFormatProbe::CLASS_ZK01]],
                [LegacyStorageFormatProbe::CLASS_CVF2, (string) $counts[LegacyStorageFormatProbe::CLASS_CVF2]],
                [LegacyStorageFormatProbe::CLASS_V1, (string) $counts[LegacyStorageFormatProbe::CLASS_V1]],
                [LegacyStorageFormatProbe::CLASS_UNREADABLE, (string) $counts[LegacyStorageFormatProbe::CLASS_UNREADABLE]],
                [LegacyStorageFormatProbe::CLASS_MISSING, (string) $counts[LegacyStorageFormatProbe::CLASS_MISSING]],
            ],
        );

        $rows = [];
        foreach ($result['candidates'] as $row) {
            $rows[] = [
                (string) $row['id'],
                $row['class'],
                (string) $row['ownerId'],
                $row['name'],
                $row['path'],
            ];
        }
        if ($rows !== []) {
            $io->section($execute ? 'Deleted (or attempted)' : 'Would delete');
            $io->table(['Id', 'Class', 'Owner', 'Name', 'Path'], $rows);
        } else {
            $io->success('No ancestor storage matched. CVF3 and ZK01 stay.');
        }

        if ($result['errors'] !== []) {
            foreach ($result['errors'] as $message) {
                $io->error($message);
            }

            return Command::FAILURE;
        }

        if ($execute) {
            $io->success(sprintf('Deleted %d ancestor file(s). CVF3 and ZK01 were kept.', $result['deleted']));
        }

        return Command::SUCCESS;
    }
}