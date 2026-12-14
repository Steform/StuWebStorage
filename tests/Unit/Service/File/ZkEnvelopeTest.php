<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\File;

use App\Service\File\ZkEnvelope;
use PHPUnit\Framework\TestCase;

/**
 * @brief Envelope length and Argon2id floor.
 * @date 2026-12-10
 * @author Stephane H.
 */
final class ZkEnvelopeTest extends TestCase
{
    /**
     * @brief A 61-byte version-1 wrap is accepted and a short one is refused.
     * @return void
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function testWrapLength(): void
    {
        $raw = "\x01".str_repeat('k', 60);
        ZkEnvelope::assertWrap($raw);
        $this->expectException(\InvalidArgumentException::class);
        ZkEnvelope::assertWrap("\x01".str_repeat('k', 10));
    }

    /**
     * @brief Memory, iterations, parallelism and salt length are enforced.
     * @return void
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function testKdfFloor(): void
    {
        ZkEnvelope::assertKdf(19456, 2, 1, str_repeat('s', 16));
        $this->expectException(\InvalidArgumentException::class);
        ZkEnvelope::assertKdf(1024, 2, 1, str_repeat('s', 16));
    }

    /**
     * @brief Parallelism other than 1 is refused.
     * @return void
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function testParallelism(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ZkEnvelope::assertKdf(19456, 2, 4, str_repeat('s', 16));
    }

    /**
     * @brief A recipient envelope is 92 bytes.
     * @return void
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function testGrantEnvelope(): void
    {
        ZkEnvelope::assertGrantEnvelope(str_repeat('e', 92));
        $this->expectException(\InvalidArgumentException::class);
        ZkEnvelope::assertGrantEnvelope(str_repeat('e', 61));
    }
}
