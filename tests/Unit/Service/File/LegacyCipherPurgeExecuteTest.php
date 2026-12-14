<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\File;

use App\Entity\SharedFile;
use App\Service\File\LegacyCipherPurgeService;
use App\Service\File\LegacyStorageFormatProbe;
use App\Service\File\Zk01Framing;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * @brief --execute removes ancestor storage and leaves CVF3 and ZK01.
 * @date 2026-12-10
 * @author Stephane H.
 */
final class LegacyCipherPurgeExecuteTest extends KernelTestCase
{
    private string $dir = '';

    /**
     * @brief Temp ciphertext directory.
     * @return void
     * @date 2026-12-10
     * @author Stephane H.
     */
    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/purge_rest_'.bin2hex(random_bytes(4));
        mkdir($this->dir, 0700, true);
    }

    /**
     * @brief Remove the temp directory when the test leaves files behind.
     * @return void
     * @date 2026-12-10
     * @author Stephane H.
     */
    protected function tearDown(): void
    {
        if (!is_dir($this->dir)) {
            return;
        }
        foreach (scandir($this->dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            @unlink($this->dir.'/'.$entry);
        }
        @rmdir($this->dir);
    }

    /**
     * @brief v1 above 16 MiB, CVF2, unreadable and missing go. CVF3 and ZK01 stay.
     * @return void
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function testExecuteRemovesAncestorsAndKeepsCurrentFormats(): void
    {
        self::bootKernel();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $purge = self::getContainer()->get(LegacyCipherPurgeService::class);
        $files = [];
        $ids = [];
        try {
            $cvf3 = $this->write('current.dat', 'CVF3'.str_repeat("\0", 8));
            $zk = $this->write('vault.dat', Zk01Framing::MAGIC.str_repeat("\0", 8));
            $cvf2 = $this->write('old.dat', 'CVF2'.str_repeat("\0", 8));
            file_put_contents($cvf2.'.cvf2idx', 'idx');
            $v1 = $this->writeLargeBase64('huge.v1');
            $junk = $this->write('junk.dat', "not-a-format\x00");
            $sentinel = $this->write('sentinel.bin', 'keep');
            $missingPath = $this->dir.'/gone.dat';

            $files['cvf3'] = $this->persist($entityManager, $cvf3, 'current.bin');
            $files['zk'] = $this->persist($entityManager, $zk, 'vault.bin', 'zk01');
            $files['cvf2'] = $this->persist($entityManager, $cvf2, 'old.bin');
            $files['v1'] = $this->persist($entityManager, $v1, 'huge.bin');
            $files['junk'] = $this->persist($entityManager, $junk, 'junk.bin');
            $files['missing'] = $this->persist($entityManager, $missingPath, 'gone.bin');
            $ids = array_map(static fn (SharedFile $file): int => (int) $file->getId(), $files);

            $dry = $purge->run(false, array_values($ids));
            self::assertSame([], $dry['errors']);
            self::assertSame(0, $dry['deleted']);
            $dryClasses = [];
            foreach ($dry['candidates'] as $row) {
                $dryClasses[$row['id']] = $row['class'];
            }
            self::assertSame(LegacyStorageFormatProbe::CLASS_CVF2, $dryClasses[$ids['cvf2']]);
            self::assertSame(LegacyStorageFormatProbe::CLASS_V1, $dryClasses[$ids['v1']]);
            self::assertSame(LegacyStorageFormatProbe::CLASS_UNREADABLE, $dryClasses[$ids['junk']]);
            self::assertSame(LegacyStorageFormatProbe::CLASS_MISSING, $dryClasses[$ids['missing']]);
            self::assertArrayNotHasKey($ids['cvf3'], $dryClasses);
            self::assertArrayNotHasKey($ids['zk'], $dryClasses);
            self::assertFileExists($v1);
            self::assertFileExists($junk);

            $application = new Application(self::$kernel);
            $tester = new CommandTester($application->find('app:files:purge-legacy-cipher'));
            $tester->execute(['--dry-run' => true]);
            $display = $tester->getDisplay();
            self::assertStringContainsString((string) $ids['junk'], $display);
            self::assertStringContainsString((string) $ids['missing'], $display);
            self::assertStringContainsString((string) $ids['v1'], $display);
            self::assertFileExists($junk);

            $done = $purge->run(true, array_values($ids));
            self::assertSame([], $done['errors']);
            self::assertSame(4, $done['deleted']);
            $entityManager->clear();
            self::assertInstanceOf(SharedFile::class, $entityManager->find(SharedFile::class, $ids['cvf3']));
            self::assertInstanceOf(SharedFile::class, $entityManager->find(SharedFile::class, $ids['zk']));
            self::assertFileExists($cvf3);
            self::assertFileExists($zk);
            self::assertNull($entityManager->find(SharedFile::class, $ids['cvf2']));
            self::assertNull($entityManager->find(SharedFile::class, $ids['v1']));
            self::assertNull($entityManager->find(SharedFile::class, $ids['junk']));
            self::assertNull($entityManager->find(SharedFile::class, $ids['missing']));
            self::assertFileDoesNotExist($cvf2);
            self::assertFileDoesNotExist($cvf2.'.cvf2idx');
            self::assertFileDoesNotExist($v1);
            self::assertFileDoesNotExist($junk);
            self::assertFileExists($sentinel);
        } finally {
            $entityManager = self::getContainer()->get(EntityManagerInterface::class);
            foreach ($ids as $id) {
                $managed = $entityManager->find(SharedFile::class, $id);
                if ($managed instanceof SharedFile) {
                    $entityManager->remove($managed);
                }
            }
            $entityManager->flush();
        }
    }

    /**
     * @brief Write one small ciphertext.
     * @param string $name File name inside the temp directory.
     * @param string $body Bytes.
     * @return string Absolute path.
     * @date 2026-12-10
     * @author Stephane H.
     */
    private function write(string $name, string $body): string
    {
        $path = $this->dir.'/'.$name;
        file_put_contents($path, $body);

        return $path;
    }

    /**
     * @brief Write a valid base64 blob just over 16 MiB without holding it as one string.
     * @param string $name File name inside the temp directory.
     * @return string Absolute path.
     * @date 2026-12-10
     * @author Stephane H.
     */
    private function writeLargeBase64(string $name): string
    {
        $path = $this->dir.'/'.$name;
        $handle = fopen($path, 'wb');
        self::assertNotFalse($handle);
        $block = str_repeat('A', 1024 * 1024);
        for ($part = 0; $part < 16; ++$part) {
            fwrite($handle, $block);
        }
        fwrite($handle, 'AAAA');
        fclose($handle);

        return $path;
    }

    /**
     * @brief Persist one shared file row.
     * @param EntityManagerInterface $entityManager Doctrine entity manager.
     * @param string $path Storage path.
     * @param string $name Display name.
     * @param string $storageFormat server or zk01.
     * @return SharedFile
     * @date 2026-12-10
     * @author Stephane H.
     */
    private function persist(EntityManagerInterface $entityManager, string $path, string $name, string $storageFormat = 'server'): SharedFile
    {
        $file = new SharedFile(1, $path, 'private', bin2hex(random_bytes(16)), $name, 4);
        if ($storageFormat !== 'server') {
            $file->setStorageFormat($storageFormat);
        }
        $entityManager->persist($file);
        $entityManager->flush();

        return $file;
    }
}
