<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\File;

use App\Service\File\FileEncryptionService;
use App\Service\File\Zk01Framing;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * @brief ZK01 framing is checked without a key, and the server decryptor refuses it.
 * @date 2026-12-10
 * @author Stephane H.
 */
final class Zk01FramingTest extends TestCase
{
    /**
     * @brief An empty plaintext is a 32-byte header. One byte adds the segment overhead.
     * @return void
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function testExpectedLength(): void
    {
        $framing = new Zk01Framing();
        self::assertSame(32, $framing->expectedLength(0));
        self::assertSame(32 + 1 + 28, $framing->expectedLength(1));
        self::assertSame(32 + 4194304 + 28, $framing->expectedLength(4194304));
        self::assertSame(32 + 4194304 + 28 + 1 + 28, $framing->expectedLength(4194305));
    }

    /**
     * @brief A truncated body is rejected. A matching length is accepted.
     * @return void
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function testAssertFileChecksTheFrame(): void
    {
        $framing = new Zk01Framing();
        $path = tempnam(sys_get_temp_dir(), 'zk01');
        self::assertIsString($path);
        try {
            file_put_contents($path, $this->header(0));
            self::assertSame(0, $framing->assertFile($path));
            file_put_contents($path, $this->header(1));
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage(Zk01Framing::EXCEPTION_INVALID);
            $framing->assertFile($path);
        } finally {
            @unlink($path);
        }
    }

    /**
     * @brief FileEncryptionService does not decrypt a ZK01 file.
     * @return void
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function testServerDecryptRefusesZk01(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'zk01');
        self::assertIsString($path);
        file_put_contents($path, $this->header(0));
        $service = new FileEncryptionService(str_repeat('k', 32));
        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage(Zk01Framing::EXCEPTION_BLIND);
            $service->decryptFromStorage($path);
        } finally {
            @unlink($path);
        }
    }

    /**
     * @brief Build a version-1 header for a plaintext length.
     * @param int $plainTotal Plaintext length.
     * @return string
     * @date 2026-12-10
     * @author Stephane H.
     */
    private function header(int $plainTotal): string
    {
        return 'ZK01'.chr(1)."\0"."\0\0".pack('J', $plainTotal).str_repeat("\0", 16);
    }
}
