<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Http;

use App\EventSubscriber\HttpErrorLoggingSubscriber;
use App\Service\Http\HttpErrorCatalog;
use App\Service\Http\HttpErrorDiagnostics;
use App\Service\Http\HttpErrorIdGenerator;
use App\Service\Http\HttpErrorJsonResponder;
use App\Service\Http\SensitiveDataRedactor;
use App\Service\Infrastructure\RuntimePermissionFailure;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @brief Unit tests for the HTTP-ERR JSON responder.
 * @date 2026-12-06
 * @author Stephane H.
 */
final class HttpErrorJsonResponderTest extends TestCase
{
    /**
     * @brief Public JSON payloads expose only the HTTP-ERR contract fields on 4xx.
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function testPublicJsonPayloadHasNoDiagnostic(): void
    {
        $request = Request::create('/missing');
        $request->attributes->set(HttpErrorLoggingSubscriber::REQUEST_ID_ATTRIBUTE, '0123456789abcdef0123456789abcdef');
        $response = $this->responder(false)->createResponse(new HttpException(404, 'hidden'), $request);
        $payload = json_decode((string) $response->getContent(), true);

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('error', $payload['status']);
        self::assertSame(404, $payload['code']);
        self::assertSame('public-404', $payload['message']);
        self::assertArrayNotHasKey('error_id', $payload);
        self::assertArrayNotHasKey('diagnostic', $payload);
        self::assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
    }

    /**
     * @brief Administrator JSON payloads include the masked diagnostic and opaque 5xx id.
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function testAdminJsonPayloadIncludesDiagnostic(): void
    {
        $request = Request::create('/_test/http-error/500?token=secret', 'GET');
        $request->attributes->set(HttpErrorLoggingSubscriber::REQUEST_ID_ATTRIBUTE, 'fedcba9876543210fedcba9876543210');
        $response = $this->responder(true)->createResponse(
            new HttpException(500, 'http_error.probe.http'),
            $request,
        );
        $payload = json_decode((string) $response->getContent(), true);

        self::assertSame('fedcba9876543210fedcba9876543210', $payload['error_id']);
        self::assertIsArray($payload['diagnostic']);
        self::assertSame('fedcba9876543210fedcba9876543210', $payload['diagnostic']['error_id']);
        self::assertStringNotContainsString('secret-token', json_encode($payload['diagnostic']));
    }

    /**
     * @brief Permission failures keep the dedicated runtime public message.
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function testPermissionFailureUsesDedicatedPublicMessage(): void
    {
        $request = Request::create('/files/upload/chunk', 'POST');
        $response = $this->responder(false)->createResponse(
            new \RuntimeException(RuntimePermissionFailure::EXCEPTION),
            $request,
        );
        $payload = json_decode((string) $response->getContent(), true);

        self::assertSame('permission-public', $payload['message']);
        self::assertSame(500, $payload['code']);
    }

    /**
     * @brief Build a responder with a permissive translator stub.
     * @param bool $isAdmin Whether ROLE_ADMIN is granted.
     * @return HttpErrorJsonResponder
     * @date 2026-12-06
     * @author Stephane H.
     */
    private function responder(bool $isAdmin): HttpErrorJsonResponder
    {
        $translator = new class () implements TranslatorInterface {
            public function trans(string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string
            {
                return match ($id) {
                    'http_error.codes.404.message' => 'public-404',
                    'http_error.codes.500.message' => 'public-500',
                    RuntimePermissionFailure::FLASH_KEY => 'permission-public',
                    default => $id,
                };
            }

            public function getLocale(): string
            {
                return 'en';
            }
        };

        $authorizationChecker = $this->createMock(AuthorizationCheckerInterface::class);
        $authorizationChecker->method('isGranted')->willReturn($isAdmin);

        return new HttpErrorJsonResponder(
            new HttpErrorCatalog(),
            new HttpErrorDiagnostics('test', new TokenStorage(), new SensitiveDataRedactor()),
            new HttpErrorIdGenerator(),
            $translator,
            $authorizationChecker,
        );
    }
}