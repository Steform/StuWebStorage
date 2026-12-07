<?php

declare(strict_types=1);

namespace App\Tests\Functional\Infrastructure;

use App\Entity\User;
use App\Tests\Stub\TestUserProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * @brief JSON API contract for centralized HTTP errors (EPIC-HTTP-ERR US-05).
 * @date 2026-12-06
 * @author Stephane H.
 */
final class HttpErrorJsonApiContractTest extends WebTestCase
{
    /**
     * @brief Reset in-memory users between scenarios.
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    protected function tearDown(): void
    {
        TestUserProvider::reset();
        parent::tearDown();
    }

    /**
     * @brief Anonymous JSON clients receive the public payload without technical keys.
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function testAnonymousJsonClientReceivesPublicPayloadOnly(): void
    {
        $client = static::createClient();
        $client->request('GET', '/_test/http-error/404?lang=en', [], [], [
            'HTTP_ACCEPT' => 'application/json',
        ]);
        $response = $client->getResponse();
        $payload = json_decode((string) $response->getContent(), true);

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        self::assertIsArray($payload);
        self::assertSame('error', $payload['status']);
        self::assertSame(404, $payload['code']);
        self::assertSame('This page does not exist, or it is no longer available.', $payload['message']);
        self::assertArrayNotHasKey('diagnostic', $payload);
        self::assertArrayNotHasKey('error_id', $payload);
        self::assertArrayNotHasKey('exception', $payload);
        self::assertArrayNotHasKey('message_key', $payload);
        self::assertStringContainsString('application/json', (string) $response->headers->get('Content-Type'));
    }

    /**
     * @brief A JSON 5xx exposes only the opaque identifier on the public payload.
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function testAnonymousJsonFiveHundredIncludesOpaqueErrorIdOnly(): void
    {
        $client = static::createClient();
        $client->request('GET', '/_test/http-error/500?lang=en', [], [], [
            'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
        ]);
        $payload = json_decode((string) $client->getResponse()->getContent(), true);

        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $client->getResponse()->getStatusCode());
        self::assertSame('An unexpected problem occurred. You can try again in a moment.', $payload['message']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', (string) ($payload['error_id'] ?? ''));
        self::assertArrayNotHasKey('diagnostic', $payload);
        self::assertStringNotContainsString('HttpException', (string) $client->getResponse()->getContent());
    }

    /**
     * @brief ROLE_ADMIN JSON clients receive the diagnostic object server-side.
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function testAdminJsonClientReceivesDiagnosticPayload(): void
    {
        $user = (new User())
            ->setEmail('http-err-json-admin@example.com')
            ->setPseudonym('http-err-json-admin')
            ->setPassword('test')
            ->setRoles(['ROLE_ADMIN'])
            ->setActive(true)
            ->setSetupConfirmed(true);
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, 4410);
        TestUserProvider::register($user);

        $client = static::createClient();
        $client->loginUser($user, 'main');
        $client->request(
            'GET',
            '/_test/http-error/500?lang=en&token=json-secret',
            [],
            [],
            [
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_AUTHORIZATION' => 'Bearer json-secret',
            ],
        );
        $response = $client->getResponse();
        $payload = json_decode((string) $response->getContent(), true);

        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
        self::assertIsArray($payload['diagnostic']);
        self::assertSame($payload['error_id'], $payload['diagnostic']['error_id']);
        self::assertStringContainsString('HttpException', (string) $response->getContent());
        self::assertStringContainsString('http_error.probe.http', (string) $response->getContent());
        self::assertStringNotContainsString('json-secret', (string) $response->getContent());
        self::assertStringNotContainsString('Bearer json-secret', (string) $response->getContent());
    }

    /**
     * @brief JsonApiExceptionSubscriber delegates to the shared HTTP-ERR responder.
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function testJsonApiSubscriberUsesSharedResponder(): void
    {
        $root = dirname(__DIR__, 3);
        $subscriber = (string) file_get_contents($root.'/src/EventSubscriber/JsonApiExceptionSubscriber.php');
        self::assertStringContainsString('HttpErrorJsonResponder', $subscriber);
        self::assertStringContainsString('createResponse', $subscriber);
        self::assertStringNotContainsString("'message_key'", $subscriber);
    }
}