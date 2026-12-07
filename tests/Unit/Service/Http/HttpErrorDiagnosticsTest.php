<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Http;

use App\Service\Http\HttpErrorDiagnostics;
use App\Service\Http\SensitiveDataRedactor;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;

/**
 * @brief Unit tests for the administrator HTTP error diagnostic builder.
 * @date 2026-12-06
 * @author Stephane H.
 */
final class HttpErrorDiagnosticsTest extends TestCase
{
    /**
     * @brief Build a chained exception diagnostic with request and environment context.
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function testBuildExportsChainedExceptionsAndRequestContext(): void
    {
        $request = Request::create(
            '/_test/http-error/chain?probe=yes',
            'GET',
            ['probe' => 'yes'],
            [],
            [],
            [
                'HTTP_USER_AGENT' => 'phpunit-http-err',
                'REMOTE_ADDR' => '203.0.113.44',
            ],
        );
        $request->attributes->set('_route', 'test_http_error_chain');
        $request->attributes->set('_controller', 'App\\Tests\\Stub\\HttpErrorProbeController::chained');
        $request->setLocale('en');

        $diagnostic = (new HttpErrorDiagnostics('test', new TokenStorage(), new SensitiveDataRedactor()))->build(
            new HttpException(500, 'http_error.probe.outer_http', new \RuntimeException('http_error.probe.inner_cause')),
            $request,
            500,
            'abcdef0123456789abcdef0123456789',
        );

        self::assertSame('abcdef0123456789abcdef0123456789', $diagnostic['error_id']);
        self::assertSame('GET', $diagnostic['request']['method']);
        self::assertStringContainsString('/_test/http-error/chain', $diagnostic['request']['url']);
        self::assertSame('test_http_error_chain', $diagnostic['routing']['route']);
        self::assertSame('test', $diagnostic['environment']['app_env']);
        self::assertSame(\PHP_VERSION, $diagnostic['environment']['php_version']);
        self::assertCount(2, $diagnostic['exceptions']);
        self::assertSame(HttpException::class, $diagnostic['exceptions'][0]['class']);
        self::assertSame('http_error.probe.outer_http', $diagnostic['exceptions'][0]['message']);
        self::assertSame(\RuntimeException::class, $diagnostic['exceptions'][1]['class']);
        self::assertNotSame([], $diagnostic['exceptions'][0]['frames']);
        self::assertTrue(
            (bool) array_reduce(
                $diagnostic['exceptions'][0]['frames'],
                static fn (bool $carry, array $frame): bool => $carry || ($frame['is_app'] ?? false),
                false,
            ),
            'Expected at least one App\\ stack frame in the export.',
        );
    }
}