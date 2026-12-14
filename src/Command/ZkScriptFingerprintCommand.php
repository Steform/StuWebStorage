<?php

declare(strict_types=1);

namespace App\Command;

use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * @brief Print the release fingerprint of the vault scripts.
 * Run this on the tag checkout and paste the line into the forge release notes.
 * The running instance is not a place to read this value.
 * @date 2026-12-10
 * @author Stephane H.
 */
#[AsCommand(
    name: 'app:release:zk-script-fingerprint',
    description: 'Print the vault-script fingerprint line for the forge release notes',
)]
final class ZkScriptFingerprintCommand extends Command
{
    public const LOT_NAME = 'zk-scripts';

    /**
     * Same order as the concatenation in public/js/zk-vault.js.
     *
     * @var list<string>
     */
    public const RELATIVE_PATHS = [
        'public/js/vendor/hash-wasm-argon2-4.12.0.js',
        'public/js/zk01.js',
        'public/js/zk-vault.js',
    ];

    /**
     * @brief Wire the checkout root. The digest is of these files, not of an HTTP response.
     * @param string $projectDir Checkout root that contains the three scripts.
     * @return void
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function __construct(
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
        parent::__construct();
    }

    /**
     * @brief Print one line: 64 lowercase hex digits, a space, then the lot name.
     * @param InputInterface $input Console input. This command takes no options.
     * @param OutputInterface $output Stdout receives the fingerprint line.
     * @return int Command::SUCCESS, or Command::FAILURE when a lot file is missing or empty.
     * @date 2026-12-10
     * @author Stephane H.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $output->writeln($this->fingerprintLine());
        } catch (RuntimeException $exception) {
            $output->writeln('<error>'.$exception->getMessage().'</error>');

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }

    /**
     * @brief SHA-256 of the three vault scripts, concatenated in lot order.
     * @return string Lowercase hex, one space, and the lot name.
     * @date 2026-12-10
     * @author Stephane H.
     */
    private function fingerprintLine(): string
    {
        $body = '';
        foreach (self::RELATIVE_PATHS as $relative) {
            $path = $this->projectDir.'/'.$relative;
            $bytes = is_file($path) ? file_get_contents($path) : false;
            if (!is_string($bytes) || $bytes === '') {
                throw new RuntimeException('Unreadable vault script: '.$relative);
            }
            $body .= $bytes;
        }

        return hash('sha256', $body).' '.self::LOT_NAME;
    }
}
