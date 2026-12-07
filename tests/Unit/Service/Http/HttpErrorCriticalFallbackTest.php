<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Http;

use App\Service\Http\HttpErrorCriticalFallback;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * @brief Unit tests for the static critical HTTP error fallback page.
 * @date 2026-12-06
 * @author Stephane H.
 */
final class HttpErrorCriticalFallbackTest extends TestCase
{
    /**
     * @brief The static file is served with the resolved status code.
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function testCreateResponseUsesStaticTemplateAndStatus(): void
    {
        $projectDir = dirname(__DIR__, 4);
        $fallback = new HttpErrorCriticalFallback($projectDir);

        $response = $fallback->createResponse(503);
        $html = (string) $response->getContent();

        self::assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $response->getStatusCode());
        self::assertStringContainsString('data-http-error-critical-fallback', $html);
        self::assertStringContainsString('data-http-error-status="503"', $html);
        self::assertStringContainsString('>503<', $html);
        self::assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
    }

    /**
     * @brief Invalid statuses fall back to HTTP 500.
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function testInvalidStatusBecomesFiveHundred(): void
    {
        $fallback = new HttpErrorCriticalFallback(dirname(__DIR__, 4));

        $response = $fallback->createResponse(200);

        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
    }
}