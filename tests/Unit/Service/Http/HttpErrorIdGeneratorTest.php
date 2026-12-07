<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Http;

use App\Service\Http\HttpErrorIdGenerator;
use PHPUnit\Framework\TestCase;

/**
 * @brief Unit tests for opaque HTTP error references.
 * @date 2026-12-06
 * @author Stephane H.
 */
final class HttpErrorIdGeneratorTest extends TestCase
{
    /**
     * @brief References are unique 32-character hexadecimal strings.
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function testGenerateReturnsOpaqueHexIdentifier(): void
    {
        $generator = new HttpErrorIdGenerator();
        $first = $generator->generate();
        $second = $generator->generate();

        self::assertSame(32, strlen($first));
        self::assertSame(1, preg_match('/^[a-f0-9]{32}$/', $first));
        self::assertNotSame($first, $second);
    }
}
