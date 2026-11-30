<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\File;

use App\Service\File\ChunkedUploadService;
use App\Service\File\UploadBatchCancelService;
use App\Service\File\UploadBatchService;
use App\Service\File\UploadEncryptJobService;
use App\Service\File\UploadWorkProgress;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @brief US-10: purge follows the cancel sequence, finalize refuses a cancelling batch, and the shared vectors still match.
 * @date 2026-11-30
 * @author Stephane H.
 */
final class UploadBatchUs10Test extends TestCase
{
    private string $tmpRoot = '';

    protected function setUp(): void
    {
        $this->tmpRoot = sys_get_temp_dir().'/stu_upload_us10_'.bin2hex(random_bytes(4));
        mkdir($this->tmpRoot, 0777, true);
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->tmpRoot)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->tmpRoot, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->tmpRoot);
    }

    /**
     * @brief Set a private property on a service built without its constructor.
     * @param object $object Target instance.
     * @param string $name Property name.
     * @param mixed $value Property value.
     * @return void
     * @date 2026-11-30
     * @author Stephane H.
     */
    private function setProp(object $object, string $name, mixed $value): void
    {
        $property = new \ReflectionProperty($object, $name);
        $property->setValue($object, $value);
    }

    /**
     * @brief Read a repository file.
     * @param string $relativePath Path from the project root.
     * @return string
     * @date 2026-11-30
     * @author Stephane H.
     */
    private function readSource(string $relativePath): string
    {
        $path = dirname(__DIR__, 4).DIRECTORY_SEPARATOR.$relativePath;

        return is_readable($path) ? (string) file_get_contents($path) : '';
    }

    /**
     * @brief The open-batch cancel used by purge freezes the manifest and keeps the history row.
     * @return void
     * @date 2026-11-30
     * @author Stephane H.
     */
    public function testPurgeSequenceCancelsARunningBatchInsteadOfDeletingIt(): void
    {
        $batches = new UploadBatchService($this->tmpRoot);
        $created = $batches->create(9, [
            ['clientKey' => '0', 'displayName' => 'done.bin', 'relativePath' => 'a/done.bin', 'expectedBytes' => 100],
            ['clientKey' => '1', 'displayName' => 'wait.bin', 'relativePath' => '', 'expectedBytes' => 40],
        ], '2 fichiers', 1000);
        $batchId = (string) $created['taskId'];
        $path = $this->tmpRoot.'/var/ops/upload_batch/9/'.$batchId.'.json';
        /** @var array<string, mixed> $raw */
        $raw = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        $raw['items'][0]['phase'] = 'done';
        $raw['items'][0]['uploadBytes'] = 100;
        $raw['items'][0]['encryptBytes'] = 100;
        $raw['items'][1]['phase'] = 'pending';
        file_put_contents($path, json_encode($raw, JSON_THROW_ON_ERROR));

        $encrypt = (new \ReflectionClass(UploadEncryptJobService::class))->newInstanceWithoutConstructor();
        $this->setProp($encrypt, 'projectDir', $this->tmpRoot);
        $chunks = (new \ReflectionClass(ChunkedUploadService::class))->newInstanceWithoutConstructor();
        $this->setProp($chunks, 'projectDir', $this->tmpRoot);
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturn('1 livrés, 1 annulés, 0 en échec');
        $cancel = new UploadBatchCancelService($batches, $chunks, $encrypt, $translator);

        self::assertSame(1, $cancel->cancelOpenBatches(9));
        self::assertFileExists($path);
        $listed = $batches->listForOwner(9);
        self::assertCount(1, $listed);
        self::assertSame($batchId, $listed[0]['taskId']);
        self::assertSame(UploadBatchService::STATUS_CANCELLED, $listed[0]['status']);
        self::assertNotNull($listed[0]['finishedAt']);
        self::assertSame(280, $listed[0]['payload']['workTotal']);
        $page = $batches->detail(9, $batchId, 0, 10);
        self::assertNotNull($page);
        self::assertSame('done', $page['items'][0]['phase']);
        self::assertSame(100, $page['items'][0]['encryptBytes']);
        self::assertSame('a/done.bin', $page['items'][0]['relativePath']);
        self::assertSame('cancelled', $page['items'][1]['phase']);

        $body = $this->readSource('src/Service/File/OperationsPurgeService.php');
        $batchCall = strpos($body, 'cancelOpenBatches');
        $encryptCall = strpos($body, 'purgeNonDoneForOwner');
        self::assertNotFalse($batchCall);
        self::assertNotFalse($encryptCall);
        self::assertLessThan($encryptCall, $batchCall);
        self::assertStringContainsString('listForOwner', $body);
    }

    /**
     * @brief createFromUploadSession throws before any encrypt job file exists when the batch is cancelling.
     * @return void
     * @date 2026-11-30
     * @author Stephane H.
     */
    public function testFinalizeDoesNotCreateAJobWhenTheBatchIsCancelling(): void
    {
        $batches = new UploadBatchService($this->tmpRoot);
        $created = $batches->create(9, [[
            'clientKey' => '0',
            'displayName' => 'a.bin',
            'relativePath' => '',
            'expectedBytes' => 10,
        ]], '1 fichier', 1000);
        $batchId = (string) $created['taskId'];
        $snapPath = $this->tmpRoot.'/var/ops/upload_batch/9/'.$batchId.'.json';
        /** @var array<string, mixed> $snap */
        $snap = json_decode((string) file_get_contents($snapPath), true, 512, JSON_THROW_ON_ERROR);
        $snap['status'] = UploadBatchService::STATUS_CANCELLING;
        file_put_contents($snapPath, json_encode($snap, JSON_THROW_ON_ERROR));

        $uploadId = str_repeat('c', 32);
        $sessionDir = $this->tmpRoot.'/var/chunk_upload/9';
        mkdir($sessionDir, 0777, true);
        file_put_contents($sessionDir.'/'.$uploadId.'.json', json_encode([
            'batch_id' => $batchId,
            'expected_bytes' => 10,
            'received_bytes' => 10,
        ], JSON_THROW_ON_ERROR));

        $chunks = (new \ReflectionClass(ChunkedUploadService::class))->newInstanceWithoutConstructor();
        $this->setProp($chunks, 'projectDir', $this->tmpRoot);
        $encrypt = (new \ReflectionClass(UploadEncryptJobService::class))->newInstanceWithoutConstructor();
        $this->setProp($encrypt, 'projectDir', $this->tmpRoot);
        $this->setProp($encrypt, 'chunkedUploadService', $chunks);
        $this->setProp($encrypt, 'uploadBatchService', $batches);

        try {
            $encrypt->createFromUploadSession(9, $uploadId, 1000);
            self::fail('Expected finalize to refuse a cancelling batch.');
        } catch (\RuntimeException $e) {
            self::assertSame(UploadBatchService::EXCEPTION_ENCRYPT_REFUSED, $e->getMessage());
        }
        self::assertSame([], glob($this->tmpRoot.'/var/tasks/9/*.json') ?: []);
    }

    /**
     * @brief Details on a batch history row opens inspect. resume of a cancelled batch returns before the upload modal.
     * @return void
     * @date 2026-11-30
     * @author Stephane H.
     */
    public function testCancelledBatchDetailsDoNotCallResume(): void
    {
        $center = $this->readSource('public/js/files-operations-center.js');
        $ops = $this->readSource('public/js/files-operations.js');
        $branchStart = strpos($center, "} else if (String((task && task.type) || '') === 'upload_batch')");
        self::assertNotFalse($branchStart);
        $branch = substr($center, $branchStart, 700);
        self::assertStringContainsString('FilesBatchInspect.open', $branch);
        self::assertStringNotContainsString('resume', $branch);

        $resumeStart = strpos($ops, 'function resume(taskId)');
        $reduceCall = strpos($ops, 'reduceOthers(String(taskId))', $resumeStart === false ? 0 : $resumeStart);
        self::assertNotFalse($resumeStart);
        self::assertNotFalse($reduceCall);
        $guard = substr($ops, $resumeStart, $reduceCall - $resumeStart);
        self::assertStringContainsString("batchStatus === 'cancelled'", $guard);
        self::assertStringContainsString('FilesBatchInspect.open', $guard);
        self::assertStringContainsString('return;', $guard);
    }

    /**
     * @brief The 1 MiB + 2 GiB vector is the same number in PHP and, when node exists, in the JS module.
     * @return void
     * @date 2026-11-30
     * @author Stephane H.
     */
    public function testSharedWorkVectorsMatchInPhpAndJs(): void
    {
        $path = dirname(__DIR__, 4).'/tests/Fixtures/upload/work-progress-vectors.json';
        /** @var list<array<string, mixed>> $vectors */
        $vectors = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        $found = false;
        foreach ($vectors as $vector) {
            if (($vector['name'] ?? '') !== 'one_mebibyte_uploaded_beside_two_gibibytes') {
                continue;
            }
            $found = true;
            /** @var list<array<string, mixed>> $items */
            $items = $vector['items'];
            $got = UploadWorkProgress::summarize($items, (string) $vector['status']);
            self::assertSame(1048576, $got['workDone']);
            self::assertSame(4297064448, $got['workTotal']);
            self::assertSame(0, $got['percent']);
            self::assertSame(99, $items[0]['percent'] ?? null);
        }
        self::assertTrue($found);

        $node = null;
        foreach (['node', 'nodejs'] as $binary) {
            $resolved = trim((string) shell_exec('command -v '.escapeshellarg($binary).' 2>/dev/null'));
            if ($resolved !== '') {
                $node = $resolved;
                break;
            }
        }
        if ($node === null) {
            self::markTestSkipped('node is not installed; PHP vector already matched.');
        }
        $process = new Process([$node, dirname(__DIR__, 4).'/tests/js/run-upload-work-vectors.js']);
        $process->mustRun();
        self::assertStringContainsString('ok ', $process->getOutput());
    }

    /**
     * @brief The operations-center rule names the product row and the child engines, including the batch ack.
     * @return void
     * @date 2026-11-30
     * @author Stephane H.
     */
    public function testOperationsCenterRuleSeparatesTheProductRowFromChildEngines(): void
    {
        $rule = $this->readSource('.cursor/rules/operations-center.mdc');
        self::assertStringContainsString('upload_batch', $rule);
        self::assertStringContainsString('chunk_upload', $rule);
        self::assertStringContainsString('file_encrypt', $rule);
        self::assertStringContainsString('product row', $rule);
        self::assertStringContainsString('hidden from the center while the parent', $rule);
        self::assertStringContainsString('cancelOpenBatches', $rule);
        self::assertStringContainsString('FilesBatchInspect', $rule);
        self::assertStringNotContainsString('only for normalized type `file_encrypt`', $rule);
    }
}
