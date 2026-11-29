<?php

declare(strict_types=1);

namespace App\Tests\Functional\Files;

use PHPUnit\Framework\TestCase;

/**
 * @brief The 100 GiB proof stays opt-in and never pretends to have run.
 * @date 2026-11-27
 * @author Stephane H.
 */
final class DownloadHundredGibOptInTest extends TestCase
{
    private const REQUIRED_FREE_BYTES = 268435456000;

    /**
     * @brief Without DL110_LARGE=1 the protocol exits and writes no report.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testProtocolDoesNotRunWithoutTheOptInVariable(): void
    {
        $report = $this->reportPath('absent');
        $result = $this->runProtocol(['DL110_REPORT' => $report], false);
        self::assertSame(2, $result['code']);
        self::assertStringContainsString('DL110_LARGE=1 is required', $result['stderr']);
        self::assertFileDoesNotExist($report);
    }

    /**
     * @brief A sparse shortcut is rejected before any hash is produced.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testSparseModeIsRejected(): void
    {
        $report = $this->reportPath('sparse');
        $result = $this->runProtocol(['DL110_LARGE' => '1', 'DL110_SPARSE' => '1', 'DL110_REPORT' => $report], true);
        self::assertSame(1, $result['code']);
        self::assertStringContainsString('sparse', strtolower($result['stderr']));
        self::assertStringNotContainsString('sha256', strtolower($result['stderr']));
        self::assertFileDoesNotExist($report);
    }

    /**
     * @brief With the opt-in set, a short disk fails with the required size and no hash.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testOptInFailsClearlyWhenDiskIsShort(): void
    {
        $volume = sys_get_temp_dir();
        $free = disk_free_space($volume);
        if ($free !== false && $free >= self::REQUIRED_FREE_BYTES) {
            self::markTestSkipped('This volume can hold 250 GiB. Run tests/e2e/bin/dl110-large-100gib.php explicitly; this suite will not start it.');
        }

        $work = $volume.'/dl110-short-'.bin2hex(random_bytes(3));
        $report = $this->reportPath('short');
        $result = $this->runProtocol([
            'DL110_LARGE' => '1',
            'DL110_REPORT' => $report,
            'DL110_WORK' => $work,
        ], true);
        self::assertSame(1, $result['code'], $result['stderr']);
        self::assertStringContainsString('268435456000', $result['stderr']);
        self::assertStringContainsString('No hash was computed', $result['stderr']);
        self::assertFileDoesNotExist($report);
        self::assertDirectoryDoesNotExist($work);
    }

    /**
     * @brief Full 100 GiB proof. Skipped unless DL110_LARGE=1, and never marked done here.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testRealHundredGibTransferIsOptIn(): void
    {
        if (getenv('DL110_LARGE') !== '1') {
            self::markTestSkipped('DL110_LARGE=1 is not set. The 100 GiB transfer is not claimed.');
        }

        $work = sys_get_temp_dir();
        $free = disk_free_space($work);
        if ($free === false || $free < self::REQUIRED_FREE_BYTES) {
            self::fail('DL110_LARGE=1 but free disk is '.($free === false ? 'unknown' : (string) $free).' bytes, need at least '.self::REQUIRED_FREE_BYTES.'. No hash was computed.');
        }

        $report = dirname(__DIR__, 3).'/tests/e2e/reports/dl110-100gib.json';
        $result = $this->runProtocol([
            'DL110_LARGE' => '1',
            'DL110_REPORT' => $report,
        ], true);
        self::assertSame(0, $result['code'], $result['stderr']);
        self::assertFileExists($report);
        $payload = json_decode((string) file_get_contents($report), true);
        self::assertIsArray($payload);
        self::assertTrue($payload['validated'] ?? false);
        self::assertSame(107374182400, $payload['plain_bytes'] ?? null);
        self::assertSame(107266808218, $payload['range_start_logged'] ?? null);
        self::assertSame($payload['sha256_plain'] ?? '', $payload['sha256_resumed'] ?? null);
    }

    /**
     * @param array<string, string> $env Extra environment.
     * @param bool $forceOptIn Pass DL110_LARGE=1 when the key is present in $env.
     * @return array{code: int, stderr: string}
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function runProtocol(array $env, bool $forceOptIn): array
    {
        $root = dirname(__DIR__, 3);
        $script = $root.'/tests/e2e/bin/dl110-large-100gib.php';
        $inherited = getenv();
        unset($inherited['DL110_LARGE'], $inherited['DL110_SPARSE'], $inherited['DL110_REPORT'], $inherited['DL110_WORK']);
        if (!$forceOptIn) {
            unset($env['DL110_LARGE']);
        }
        $process = proc_open(
            [PHP_BINARY, $script],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $root,
            array_merge($inherited, $env),
        );
        self::assertIsResource($process);
        fclose($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[2]);

        return ['code' => proc_close($process), 'stderr' => $stderr];
    }

    /**
     * @param string $name File suffix.
     * @return string
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function reportPath(string $name): string
    {
        return sys_get_temp_dir().'/dl110-report-'.$name.'-'.bin2hex(random_bytes(3)).'.json';
    }
}
