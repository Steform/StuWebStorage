<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Download;

use App\Service\Download\VirtualZipLayout;
use PHPUnit\Framework\TestCase;

/**
 * @brief Zip64 STORE layout stays correct above 4 GiB without building a binary archive.
 * @date 2026-11-27
 * @author Stephane H.
 */
final class VirtualZipLayoutZip64Test extends TestCase
{
    /**
     * @brief A 5 GiB entry plus a tiny one exceeds 2^32 and carries a Zip64 extra field.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testFiveGigabyteEntryUsesZip64LocalHeader(): void
    {
        if (PHP_INT_SIZE !== 8) {
            self::markTestSkipped('Zip64 sizes above 4 GiB require 64-bit PHP.');
        }

        $big = 5_000_000_000;
        $layout = VirtualZipLayout::fromEntries([
            ['name' => 'big.bin', 'size' => $big, 'mtime' => 1_700_000_000, 'crc32' => 1],
            ['name' => 'tiny.bin', 'size' => 100, 'mtime' => 1_700_000_000, 'crc32' => 2],
        ]);

        self::assertGreaterThan(2 ** 32, $layout->getTotalSize());

        $header = $layout->buildLocalHeader(0);
        self::assertSame(0x04034b50, unpack('V', substr($header, 0, 4))[1]);
        self::assertSame(0xFFFFFFFF, unpack('V', substr($header, 18, 4))[1]);
        self::assertSame(0xFFFFFFFF, unpack('V', substr($header, 22, 4))[1]);

        $extraAt = 30 + strlen('big.bin');
        self::assertSame(0x0001, unpack('v', substr($header, $extraAt, 2))[1]);
        self::assertSame(16, unpack('v', substr($header, $extraAt + 2, 2))[1]);
        self::assertSame($big, unpack('P', substr($header, $extraAt + 4, 8))[1]);
        self::assertSame($big, unpack('P', substr($header, $extraAt + 12, 8))[1]);
    }
}
