#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * @brief Opt-in 100 GiB CVF2 proof. Refuses to run unless DL110_LARGE=1 and 250 GiB are free.
 * @date 2026-11-27
 * @author Stephane H.
 *
 * A sparse file is not accepted. Success writes tests/e2e/reports/dl110-100gib.json and nothing else counts as proof.
 *
 * Usage: DL110_LARGE=1 php tests/e2e/bin/dl110-large-100gib.php
 */

use App\Service\File\FileEncryptionService;

require dirname(__DIR__, 3).'/vendor/autoload.php';

const DL110_PLAIN_BYTES = 107374182400;
const DL110_CUT_OFFSET = 107266808218;
const DL110_REQUIRED_FREE_BYTES = 268435456000;

/**
 * @brief Run the opt-in proof or refuse with a non-zero status and no report.
 * @return int Process status.
 * @date 2026-11-27
 * @author Stephane H.
 */
function dl110Main(): int
{
    if (in_array('--sparse', $_SERVER['argv'] ?? [], true) || getenv('DL110_SPARSE') === '1') {
        fwrite(STDERR, "A sparse file is not accepted as a 100 GiB decryption proof.\n");

        return 1;
    }
    if (getenv('DL110_LARGE') !== '1') {
        fwrite(STDERR, "DL110_LARGE=1 is required. The 100 GiB transfer is not claimed and no report was written.\n");

        return 2;
    }

    $project = dirname(__DIR__, 3);
    $work = getenv('DL110_WORK');
    if (!is_string($work) || $work === '') {
        $work = $project.'/var/test/dl110-100gib';
    }
    $report = getenv('DL110_REPORT');
    if (!is_string($report) || $report === '') {
        $report = $project.'/tests/e2e/reports/dl110-100gib.json';
    }
    $createdWork = !is_dir($work);
    if (!is_dir($work) && !mkdir($work, 0775, true) && !is_dir($work)) {
        fwrite(STDERR, "Cannot create work directory {$work}\n");

        return 1;
    }

    $free = disk_free_space($work);
    if ($free === false || $free < DL110_REQUIRED_FREE_BYTES) {
        $seen = $free === false ? 'unknown' : (string) $free;
        fwrite(STDERR, 'DL110_LARGE=1 but free disk is '.$seen.' bytes on '.$work.', need at least '.DL110_REQUIRED_FREE_BYTES." bytes (250 GiB). No hash was computed.\n");
        if ($createdWork) {
            @rmdir($work);
        }

        return 1;
    }

    $curl = trim((string) shell_exec('command -v curl'));
    if ($curl === '') {
        fwrite(STDERR, "curl is required for the 100 GiB proof. No hash was computed.\n");

        return 1;
    }

    $key = getenv('DL110_KEY');
    if (!is_string($key) || strlen($key) < 16) {
        $key = getenv('APP_FILE_ENCRYPTION_KEY') ?: '';
    }
    if ($key === '') {
        fwrite(STDERR, "APP_FILE_ENCRYPTION_KEY or DL110_KEY is required. No hash was computed.\n");

        return 1;
    }

    $plain = $work.'/plain.bin';
    $cipher = $work.'/cipher.dat';
    $downloaded = $work.'/downloaded.bin';
    $rangeLog = $work.'/ranges.json';
    register_shutdown_function(static function () use ($plain, $cipher, $downloaded, $rangeLog): void {
        foreach ([$plain, $cipher, $cipher.'.cvf2idx', $downloaded, $rangeLog] as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
    });

    fwrite(STDERR, "Writing ".DL110_PLAIN_BYTES." plaintext bytes...\n");
    $sha = dl110WritePlain($plain, DL110_PLAIN_BYTES);
    $encryption = new FileEncryptionService($key);
    fwrite(STDERR, "Encrypting with encryptPlainFileToV2Storage...\n");
    $encryption->encryptPlainFileToV2Storage($plain, $cipher);

    $port = (int) (getenv('DL110_PORT') ?: 18091);
    $server = dl110StartRouter($port, $cipher, $key, DL110_PLAIN_BYTES, $rangeLog);
    try {
        $url = 'http://127.0.0.1:'.$port.'/hundred.bin';
        $first = DL110_CUT_OFFSET - 1;
        dl110Run([$curl, '-fsS', '-o', $downloaded, '-r', '0-'.$first, $url]);
        dl110Run([$curl, '-fsS', '-C', '-', '-o', $downloaded, $url]);
    } finally {
        dl110StopRouter($server);
    }

    $got = hash_file('sha256', $downloaded);
    if ($got !== $sha) {
        fwrite(STDERR, "SHA-256 mismatch after curl -C -. No success report was written.\n");

        return 1;
    }
    $events = is_file($rangeLog) ? json_decode((string) file_get_contents($rangeLog), true) : [];
    $resumeLogged = false;
    if (is_array($events)) {
        foreach ($events as $event) {
            if (is_array($event) && (int) ($event['context']['extra']['range_start'] ?? -1) === DL110_CUT_OFFSET) {
                $resumeLogged = true;
            }
        }
    }
    if (!$resumeLogged) {
        fwrite(STDERR, "extra.range_start ".DL110_CUT_OFFSET." was not logged. No success report was written.\n");

        return 1;
    }

    $payload = [
        'protocol' => 'DL110-US-06',
        'validated' => true,
        'plain_bytes' => DL110_PLAIN_BYTES,
        'cut_offset' => DL110_CUT_OFFSET,
        'sha256_plain' => $sha,
        'sha256_resumed' => $got,
        'encrypt_engine' => 'encryptPlainFileToV2Storage',
        'range_start_logged' => DL110_CUT_OFFSET,
        'sparse_accepted' => false,
        'finished_at' => gmdate('c'),
    ];
    $dir = dirname($report);
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        fwrite(STDERR, "Cannot create report directory {$dir}\n");

        return 1;
    }
    file_put_contents($report, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
    fwrite(STDERR, "Report written to {$report}\n");

    return 0;
}

/**
 * @brief Write a real cyclic plaintext and return its SHA-256.
 * @param string $path Destination path.
 * @param int $size Byte count.
 * @return string
 * @date 2026-11-27
 * @author Stephane H.
 */
function dl110WritePlain(string $path, int $size): string
{
    $handle = fopen($path, 'wb');
    if ($handle === false) {
        throw new RuntimeException('Cannot write '.$path);
    }
    $hash = hash_init('sha256');
    $block = str_repeat('ABCDEFGHIJKLMNOPQRSTUVWXYZ', 16384);
    $left = $size;
    while ($left > 0) {
        $piece = substr($block, 0, min(strlen($block), $left));
        if (fwrite($handle, $piece) !== strlen($piece)) {
            fclose($handle);
            throw new RuntimeException('Short write on '.$path);
        }
        hash_update($hash, $piece);
        $left -= strlen($piece);
    }
    fclose($handle);
    if (filesize($path) !== $size) {
        throw new RuntimeException('Plaintext size mismatch. A short or sparse file is not a proof.');
    }

    return hash_final($hash);
}

/**
 * @brief Start the one-shot range router.
 * @param int $port Listen port.
 * @param string $cipher Cipher path.
 * @param string $key Encryption key.
 * @param int $plainBytes Plaintext size.
 * @param string $rangeLog Diagnostic log path.
 * @return array{process: resource, pipes: array<int, resource>}
 * @date 2026-11-27
 * @author Stephane H.
 */
function dl110StartRouter(int $port, string $cipher, string $key, int $plainBytes, string $rangeLog): array
{
    $router = __DIR__.'/dl110-large-router.php';
    $process = proc_open(
        [PHP_BINARY, '-S', '127.0.0.1:'.$port, $router],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        dirname(__DIR__, 3),
        [
            'DL110_CIPHER' => $cipher,
            'DL110_KEY' => $key,
            'DL110_PLAIN_BYTES' => (string) $plainBytes,
            'DL110_RANGE_LOG' => $rangeLog,
        ],
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot start the range router.');
    }
    usleep(200000);

    return ['process' => $process, 'pipes' => $pipes];
}

/**
 * @brief Stop the range router.
 * @param array{process: resource, pipes: array<int, resource>} $server Server handle.
 * @return void
 * @date 2026-11-27
 * @author Stephane H.
 */
function dl110StopRouter(array $server): void
{
    foreach ($server['pipes'] as $pipe) {
        if (is_resource($pipe)) {
            fclose($pipe);
        }
    }
    proc_terminate($server['process']);
    proc_close($server['process']);
}

/**
 * @brief Run a command and fail when it exits non-zero.
 * @param list<string> $command Command and arguments.
 * @return void
 * @date 2026-11-27
 * @author Stephane H.
 */
function dl110Run(array $command): void
{
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot run '.implode(' ', $command));
    }
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($process);
    if ($code !== 0) {
        throw new RuntimeException(trim($stdout."\n".$stderr)."\nCommand failed: ".implode(' ', $command));
    }
}

try {
    exit(dl110Main());
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage()."\nNo success report was written.\n");
    exit(1);
}
