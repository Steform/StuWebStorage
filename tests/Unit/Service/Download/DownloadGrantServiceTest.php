<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Download;

use App\Service\Download\DownloadGrantService;
use PHPUnit\Framework\TestCase;

/**
 * @brief Unit tests for HMAC download grants.
 * @date 2026-11-02
 * @author Stephane H.
 */
final class DownloadGrantServiceTest extends TestCase
{
    /**
     * @brief Minted grant parses back with expected fields.
     * @return void
     * @date 2026-11-02
     * @author Stephane H.
     */
    public function testMintAndParseRoundTrip(): void
    {
        $svc = new DownloadGrantService('test-secret', 3600);
        $token = $svc->mint(
            DownloadGrantService::KIND_FILE,
            '42',
            DownloadGrantService::ACTOR_USER,
            '7',
            '"f-42-abc"',
        );
        $parsed = $svc->parse($token, DownloadGrantService::KIND_FILE, '42');
        self::assertNotNull($parsed);
        self::assertSame('42', $parsed['resourceId']);
        self::assertSame('7', $parsed['actorId']);
        self::assertSame('"f-42-abc"', $parsed['fingerprint']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $parsed['jti']);
        self::assertSame($parsed['issuedAt'] + 1468800, $parsed['hardExpiresAt']);
        self::assertNotNull($svc->parse($token, DownloadGrantService::KIND_FILE, '42'));
    }

    /**
     * @brief Tampered grant is rejected.
     * @return void
     * @date 2026-11-02
     * @author Stephane H.
     */
    public function testTamperedGrantRejected(): void
    {
        $svc = new DownloadGrantService('test-secret', 3600);
        $token = $svc->mint(DownloadGrantService::KIND_FILE, '1', DownloadGrantService::ACTOR_USER, '1');
        $tampered = substr($token, 0, -4).'xxxx';
        self::assertNull($svc->parse($tampered));
    }

    /**
     * @brief Empty grant is rejected.
     * @return void
     * @date 2026-11-02
     * @author Stephane H.
     */
    public function testEmptyGrantRejected(): void
    {
        $svc = new DownloadGrantService('test-secret', 3600);
        self::assertNull($svc->parse(''));
    }

    /**
     * @brief A v1 token is rejected as legacy and a hard cap is enforced.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function testLegacyTokenAndHardCap(): void
    {
        $svc = new DownloadGrantService('test-secret', 604800, 7776000);
        $legacy = rtrim(strtr(base64_encode('file|1|user|1|1|2|etag|sig'), '+/', '-_'), '=');
        $legacyInspection = $svc->inspect($legacy);
        self::assertFalse($legacyInspection['ok']);
        self::assertSame(DownloadGrantService::ERROR_LEGACY, $legacyInspection['errorCode']);

        $issuedAt = 1_700_000_000;
        $svc->pinClock($issuedAt);
        $token = $svc->mint(DownloadGrantService::KIND_FILE, '1', DownloadGrantService::ACTOR_USER, '1', '"etag"');
        $svc->pinClock($issuedAt + 7776000 - 1);
        self::assertNotNull($svc->parse($token));
        $svc->pinClock($issuedAt + 7776000);
        $expired = $svc->inspect($token);
        self::assertFalse($expired['ok']);
        self::assertSame(DownloadGrantService::ERROR_HARD_EXPIRED, $expired['errorCode']);
        self::assertSame(403, $expired['httpStatus']);
    }

    /**
     * @brief A grant built with the constructor defaults lasts 48 hours of idle and 17 days absolute.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function testDefaultWindowsAreFortyEightHoursAndSeventeenDays(): void
    {
        $issuedAt = 1_700_000_000;
        $svc = new DownloadGrantService('test-secret');
        self::assertSame(172800, $svc->getSlideSeconds());
        self::assertSame(1468800, $svc->getHardCapSeconds());
        $svc->pinClock($issuedAt);
        $token = $svc->mint(DownloadGrantService::KIND_FILE, '1', DownloadGrantService::ACTOR_USER, '1', '"etag"');
        $svc->pinClock($issuedAt + 1468800 - 1);
        self::assertNotNull($svc->parse($token));
        $svc->pinClock($issuedAt + 1468800);
        $expired = $svc->inspect($token);
        self::assertFalse($expired['ok']);
        self::assertSame(DownloadGrantService::ERROR_HARD_EXPIRED, $expired['errorCode']);
        self::assertSame(403, $expired['httpStatus']);
    }
}
