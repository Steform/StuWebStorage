<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\File;

use App\Service\File\LegacyStorageFormatProbe;
use App\Service\File\Zk01Framing;
use PHPUnit\Framework\TestCase;

/**
 * @brief Magic-byte classification for purge and refusal paths.
 * @date 2026-12-10
 * @author Stephane H.
 */
final class LegacyStorageFormatProbeTest extends TestCase
{
    private string $dir = '';

    /**
     * @brief Temp workspace.
     * @return void
     * @date 2026-12-10
     * @author Stephane H.
     */
    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/probe_'.bin2hex(random_bytes(4));
        mkdir($this->dir, 0700, true);
    }

    /**
     * @brief Remove temp workspace.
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
     * @brief CVF3, ZK01, CVF2 and v1 heuristics are distinct.
     * @return void
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function testClassifiesMagicsAndV1Blob(): void
    {
        $probe = new LegacyStorageFormatProbe();
        $cvf3 = $this->dir.'/cvf3.dat';
        $zk = $this->dir.'/zk.dat';
        $cvf2 = $this->dir.'/cvf2.dat';
        $v1 = $this->dir.'/v1.dat';
        file_put_contents($cvf3, 'CVF3'.str_repeat("\0", 8));
        file_put_contents($zk, Zk01Framing::MAGIC.str_repeat("\0", 8));
        file_put_contents($cvf2, 'CVF2'.str_repeat("\0", 8));
        file_put_contents($v1, base64_encode("x\x00iv".str_repeat('y', 16)));

        self::assertSame(LegacyStorageFormatProbe::CLASS_CVF3, $probe->classifyPath($cvf3));
        self::assertSame(LegacyStorageFormatProbe::CLASS_ZK01, $probe->classifyPath($zk));
        self::assertSame(LegacyStorageFormatProbe::CLASS_CVF2, $probe->classifyPath($cvf2));
        self::assertSame(LegacyStorageFormatProbe::CLASS_V1, $probe->classifyPath($v1));
        self::assertFalse($probe->isPurgeCandidate(LegacyStorageFormatProbe::CLASS_CVF3));
        self::assertFalse($probe->isPurgeCandidate(LegacyStorageFormatProbe::CLASS_ZK01));
        self::assertTrue($probe->isPurgeCandidate(LegacyStorageFormatProbe::CLASS_CVF2));
        self::assertTrue($probe->isPurgeCandidate(LegacyStorageFormatProbe::CLASS_V1));
        self::assertTrue($probe->isPurgeCandidate(LegacyStorageFormatProbe::CLASS_UNREADABLE));
        self::assertTrue($probe->isPurgeCandidate(LegacyStorageFormatProbe::CLASS_MISSING));
    }

    /**
     * @brief A base64 blob larger than 16 MiB is v1. A foreign byte and an empty file are not.
     * @return void
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function testLargeBase64BlobIsV1WithoutLoadingTheWholeFile(): void
    {
        $probe = new LegacyStorageFormatProbe();
        $large = $this->dir.'/large.v1';
        $handle = fopen($large, 'wb');
        self::assertNotFalse($handle);
        $block = str_repeat('A', 1024 * 1024);
        for ($part = 0; $part < 16; ++$part) {
            fwrite($handle, $block);
        }
        fwrite($handle, 'AAAA');
        fclose($handle);
        $source = (string) file_get_contents(\dirname(__DIR__, 4).'/src/Service/File/LegacyStorageFormatProbe.php');
        self::assertStringNotContainsString('file_get_contents', $source);
        self::assertSame(LegacyStorageFormatProbe::CLASS_V1, $probe->classifyPath($large));

        $foreign = $this->dir.'/foreign.dat';
        file_put_contents($foreign, "QQ==\x00");
        self::assertSame(LegacyStorageFormatProbe::CLASS_UNREADABLE, $probe->classifyPath($foreign));

        $empty = $this->dir.'/empty.dat';
        file_put_contents($empty, '');
        self::assertSame(LegacyStorageFormatProbe::CLASS_UNREADABLE, $probe->classifyPath($empty));

        $wrapped = $this->dir.'/wrapped.v1';
        file_put_contents($wrapped, "QQ\n==");
        self::assertSame(LegacyStorageFormatProbe::CLASS_V1, $probe->classifyPath($wrapped));

        $truncated = $this->dir.'/short-cvf3.dat';
        file_put_contents($truncated, 'CVF3');
        self::assertSame(LegacyStorageFormatProbe::CLASS_CVF3, $probe->classifyPath($truncated));
        self::assertFalse($probe->isPurgeCandidate($probe->classifyPath($truncated)));
    }
}