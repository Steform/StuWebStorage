<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\File;

use App\Service\File\FileEncryptionKey;
use App\Service\File\FileEncryptionService;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * @brief The file encryption key is 32 bytes, or it is rejected.
 * @date 2026-12-09
 * @author Stephane H.
 */
final class FileEncryptionKeyTest extends TestCase
{
    /**
     * @brief 64 hexadecimal characters are decoded to the 32 bytes they represent.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function testHexadecimalKeyIsDecodedTo32Bytes(): void
    {
        $raw = random_bytes(32);
        $hex = bin2hex($raw);

        self::assertSame($raw, FileEncryptionKey::parse($hex));
        self::assertNotSame(substr($hex, 0, 32), FileEncryptionKey::parse($hex));
    }

    /**
     * @brief A service built from the hex form decrypts what a service built from the raw bytes encrypted.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function testHexAndRawFormsUseTheSameAesKey(): void
    {
        $raw = random_bytes(32);
        $hex = bin2hex($raw);
        $plain = 'platform-file';

        $dir = sys_get_temp_dir().'/cvf3_key_'.bin2hex(random_bytes(4));
        mkdir($dir, 0700, true);
        $plainPath = $dir.'/plain.bin';
        $cipher = $dir.'/cipher.dat';
        file_put_contents($plainPath, $plain);
        try {
            (new FileEncryptionService($hex))->encryptPlainFileToV3Storage($plainPath, $cipher);
            $output = fopen('php://temp', 'rb+');
            self::assertIsResource($output);
            (new FileEncryptionService($raw))->decryptV3StorageToHandle($cipher, $output);
            rewind($output);
            self::assertSame($plain, stream_get_contents($output));
            fclose($output);
        } finally {
            @unlink($plainPath);
            @unlink($cipher);
            @unlink($cipher.'.cvf3idx');
            @rmdir($dir);
        }
    }

    /**
     * @brief A 32-byte string is kept as the key.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function testRaw32ByteKeyIsAccepted(): void
    {
        $raw = str_repeat('k', 32);

        self::assertSame($raw, FileEncryptionKey::parse($raw));
    }

    /**
     * @brief A longer passphrase is rejected instead of being truncated to 32 bytes.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function testLongerStringIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        FileEncryptionKey::parse(str_repeat('x', 40));
    }

    /**
     * @brief The encryption service refuses the same longer string.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function testEncryptionServiceRejectsLongerString(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new FileEncryptionService(str_repeat('x', 40));
    }

    /**
     * @brief An empty value and a short hex string are rejected.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function testEmptyAndShortValuesAreRejected(): void
    {
        try {
            FileEncryptionKey::parse('   ');
            self::fail('An empty key must be rejected.');
        } catch (InvalidArgumentException) {
            self::assertTrue(true);
        }

        $this->expectException(InvalidArgumentException::class);
        FileEncryptionKey::parse(str_repeat('ab', 15));
    }
}
