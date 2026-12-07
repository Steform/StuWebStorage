<?php

declare(strict_types=1);

namespace App\Tests\Functional\Infrastructure;

use App\Entity\User;
use App\Service\Http\HttpErrorCatalog;
use App\Service\Http\HttpErrorRenderGuard;
use App\Tests\Stub\TestUserProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * @brief HTTP contract for public error pages (EPIC-HTTP-ERR US-01).
 * @date 2026-12-06
 * @author Stephane H.
 */
final class HttpErrorPageContractTest extends WebTestCase
{
    /**
     * @var array<int, list<string>>
     */
    private const EXPECTED_ACTIONS = [
        400 => ['home', 'back'],
        401 => ['login', 'home'],
        403 => ['home', 'back'],
        404 => ['home', 'back'],
        405 => ['home', 'back'],
        408 => ['retry', 'home'],
        409 => ['back', 'home'],
        413 => ['back', 'home'],
        418 => ['home'],
        422 => ['back', 'home'],
        429 => ['home'],
        500 => ['retry', 'home'],
        501 => ['home', 'back'],
        502 => ['retry', 'home'],
        503 => ['retry', 'home'],
        504 => ['retry', 'home'],
    ];

    /**
     * @var array<int, string>
     */
    private const ENGLISH_TITLE = [
        400 => 'This request could not be processed',
        401 => 'Sign-in required',
        403 => 'Access not allowed',
        404 => 'Page not found',
        405 => 'This action is not available',
        408 => 'The request took too long',
        409 => 'This action could not be completed',
        413 => 'This content is too large',
        418 => 'Nothing to show here',
        422 => 'Information not accepted',
        429 => 'Too many attempts',
        500 => 'Something went wrong',
        501 => 'This feature is not available',
        502 => 'The service cannot be reached',
        503 => 'The service is temporarily unavailable',
        504 => 'The wait was too long',
    ];

    /**
     * @brief Drop in-memory users between scenarios.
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
     * @brief Every catalogued code renders its public page, actions, and cache header.
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function testHttpErrorIdMatchesDedicatedLogFile(): void
    {
        $logFile = dirname(__DIR__, 3).'/var/log/http_error_test.log';
        if (is_file($logFile)) {
            unlink($logFile);
        }

        $client = static::createClient();
        $client->request('GET', '/_test/http-error/500?lang=en', [], [], [
            'HTTP_ACCEPT' => 'text/html',
        ]);
        $html = (string) $client->getResponse()->getContent();
        self::assertSame(1, preg_match('/data-http-error-reference>([a-f0-9]{32})</', $html, $reference));
        self::assertArrayHasKey(1, $reference);

        self::assertFileExists($logFile);
        $log = (string) file_get_contents($logFile);
        self::assertStringContainsString('error_id='.$reference[1], $log);
        self::assertStringContainsString('http_error.probe.http', $log);
        self::assertStringContainsString('HttpException', $log);
    }

    /**
     * @brief Every catalogued code renders its public page, actions, and cache header.
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function testDedicatedCodesRenderPublicPages(): void
    {
        $client = static::createClient();

        foreach (self::EXPECTED_ACTIONS as $statusCode => $actions) {
            $client->request('GET', '/_test/http-error/'.$statusCode.'?lang=en', [], [], [
                'HTTP_ACCEPT' => 'text/html',
            ]);
            $response = $client->getResponse();
            $html = (string) $response->getContent();

            self::assertSame($statusCode, $response->getStatusCode(), 'Status '.$statusCode);
            $this->assertPublicShell($response, $html, $statusCode);
            self::assertStringContainsString(self::ENGLISH_TITLE[$statusCode], $html);
            $this->assertActions($html, $actions);
            if ($statusCode >= 500) {
                $this->assertOpaqueReference($html);
            } else {
                self::assertStringNotContainsString('data-http-error-reference', $html);
            }
            if ($statusCode === 429) {
                self::assertStringNotContainsString('data-http-error-action="retry"', $html);
            }
        }
    }

    /**
     * @brief French copy is used when the request locale is French.
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function testFrenchCopyIsUsedForTheRequestLocale(): void
    {
        $client = static::createClient();
        $client->request('GET', '/_test/http-error/404?lang=fr', [], [], [
            'HTTP_ACCEPT' => 'text/html',
        ]);
        $html = (string) $client->getResponse()->getContent();

        self::assertStringContainsString('Page introuvable', $html);
        self::assertStringContainsString('Retour à l&#039;accueil', $html);
        self::assertStringContainsString('lang="fr"', $html);
    }

    /**
     * @brief An unlisted client status keeps its code and the generic safe message.
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function testUnlistedClientStatusUsesFallbackPage(): void
    {
        $client = static::createClient();
        $client->request('GET', '/_test/http-error/415?lang=en', [], [], [
            'HTTP_ACCEPT' => 'text/html',
        ]);
        $response = $client->getResponse();
        $html = (string) $response->getContent();

        self::assertSame(415, $response->getStatusCode());
        self::assertStringContainsString('This request was not accepted', $html);
        self::assertStringContainsString('The request could not be completed.', $html);
        $this->assertActions($html, ['home', 'back']);
        self::assertStringNotContainsString('data-http-error-reference', $html);
        $this->assertNoTechnicalLeak($html);
    }

    /**
     * @brief A throwable without an HTTP status becomes the public 500 page.
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function testUnexpectedExceptionBecomesPublicServerError(): void
    {
        $client = static::createClient();
        $client->request('GET', '/_test/http-error/0?lang=en', [], [], [
            'HTTP_ACCEPT' => 'text/html',
        ]);
        $response = $client->getResponse();
        $html = (string) $response->getContent();

        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
        self::assertStringContainsString('An unexpected problem occurred.', $html);
        $this->assertActions($html, ['retry', 'home']);
        $this->assertOpaqueReference($html);
        $this->assertNoTechnicalLeak($html);
        self::assertStringNotContainsString('http_error.probe.runtime', $html);
        self::assertStringNotContainsString('HttpErrorProbeController', $html);
    }

    /**
     * @brief A missing route uses the same 404 page, including its cache header.
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function testUnknownRouteRendersNotFoundPage(): void
    {
        $client = static::createClient();
        $client->getCookieJar()->set(new Cookie('site_theme', 'dark', null, '/', 'localhost'));
        $client->request('GET', '/this-page-is-not-routed-http-err?lang=fr', [], [], [
            'HTTP_ACCEPT' => 'text/html',
        ]);
        $response = $client->getResponse();
        $html = (string) $response->getContent();

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        self::assertStringContainsString('Page introuvable', $html);
        self::assertStringContainsString('data-bs-theme="dark"', $html);
        $this->assertPublicShell($response, $html, 404);
        self::assertStringNotContainsString('No route found', $html);
        $this->assertNoTechnicalLeak($html);
    }

    /**
     * @brief A signed-in user without ROLE_ADMIN still receives the public page only.
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function testSignedInAdminReceivesFullDiagnosticPanel(): void
    {
        $user = $this->buildUser(['ROLE_ADMIN'], 4402);
        TestUserProvider::register($user);

        $client = static::createClient();
        $client->loginUser($user, 'main');
        $client->request('GET', '/_test/http-error/500?lang=en', [], [], [
            'HTTP_ACCEPT' => 'text/html',
            'HTTP_USER_AGENT' => 'phpunit-admin-http-err',
        ]);
        $html = (string) $client->getResponse()->getContent();

        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $client->getResponse()->getStatusCode());
        self::assertStringContainsString('data-http-error-diagnostic', $html);
        self::assertStringContainsString('Administrator diagnostic', $html);
        self::assertStringContainsString('http_error.probe.http', $html);
        self::assertStringContainsString('Symfony\\Component\\HttpKernel\\Exception\\HttpException', $html);
        self::assertStringContainsString('test_http_error_probe', $html);
        self::assertStringContainsString('HttpErrorProbeController', $html);
        self::assertStringContainsString('GET', $html);
        self::assertStringContainsString('/_test/http-error/500', $html);
        self::assertStringContainsString('phpunit-admin-http-err', $html);
        self::assertStringContainsString('ROLE_ADMIN', $html);
        self::assertStringContainsString(\PHP_VERSION, $html);
        self::assertSame(1, preg_match('/data-http-error-reference>([a-f0-9]{32})</', $html));
        self::assertSame(1, preg_match('/Error ID<\/dt>\s*<dd class="col-sm-9"><code>([a-f0-9]{32})<\/code>/', $html, $adminReference));
        self::assertArrayHasKey(1, $adminReference);
    }

    /**
     * @brief A chained exception keeps both links and both traces in the administrator panel.
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function testSignedInAdminDiagnosticMasksSensitiveRequestData(): void
    {
        $user = $this->buildUser(['ROLE_ADMIN'], 4404);
        TestUserProvider::register($user);

        $client = static::createClient();
        $client->loginUser($user, 'main');
        $client->request(
            'GET',
            '/_test/http-error/500?lang=en&token=probe-token-value&safe=yes',
            [],
            [],
            [
                'HTTP_ACCEPT' => 'text/html',
                'HTTP_AUTHORIZATION' => 'Bearer probe-bearer-token',
                'HTTP_COOKIE' => 'PHPSESSID=probe-session-id',
            ],
        );
        $html = (string) $client->getResponse()->getContent();

        self::assertStringContainsString('data-http-error-diagnostic', $html);
        self::assertStringContainsString('&quot;safe&quot;: &quot;yes&quot;', $html);
        self::assertStringContainsString('[redacted]', $html);
        self::assertStringContainsString('token=[redacted]', $html);
        self::assertStringNotContainsString('probe-token-value', $html);
        self::assertStringNotContainsString('probe-bearer-token', $html);
        self::assertStringNotContainsString('probe-session-id', $html);
    }

    /**
     * @brief Embedded DSN material inside exception messages is scrubbed for admins.
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function testSignedInAdminDiagnosticMasksDsnInsideExceptionMessage(): void
    {
        $user = $this->buildUser(['ROLE_ADMIN'], 4405);
        TestUserProvider::register($user);

        $client = static::createClient();
        $client->loginUser($user, 'main');
        $client->request('GET', '/_test/http-error/secret-message?lang=en', [], [], [
            'HTTP_ACCEPT' => 'text/html',
        ]);
        $html = (string) $client->getResponse()->getContent();

        self::assertStringContainsString('mysql://[redacted]@127.0.0.1/main', $html);
        self::assertStringNotContainsString('db_pass', $html);
        self::assertStringNotContainsString('db_user:db_pass', $html);
    }

    /**
     * @brief A chained exception keeps both links and both traces in the administrator panel.
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function testSignedInAdminReceivesChainedExceptionDiagnostic(): void
    {
        $user = $this->buildUser(['ROLE_ADMIN'], 4403);
        TestUserProvider::register($user);

        $client = static::createClient();
        $client->loginUser($user, 'main');
        $client->request('GET', '/_test/http-error/chain?lang=en', [], [], [
            'HTTP_ACCEPT' => 'text/html',
        ]);
        $html = (string) $client->getResponse()->getContent();

        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $client->getResponse()->getStatusCode());
        self::assertStringContainsString('http_error.probe.outer_http', $html);
        self::assertStringContainsString('http_error.probe.inner_cause', $html);
        self::assertStringContainsString('Previous cause', $html);
        self::assertStringContainsString('RuntimeException', $html);
    }

    /**
     * @brief A signed-in user without ROLE_ADMIN still receives the public page only.
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function testSignedInNonAdminDoesNotReceiveTechnicalDetails(): void
    {
        $user = $this->buildUser(['ROLE_USER', 'ROLE_SHARE'], 4401);
        TestUserProvider::register($user);

        $client = static::createClient();
        $client->loginUser($user, 'main');
        $client->request('GET', '/_test/http-error/500?lang=en', [], [], [
            'HTTP_ACCEPT' => 'text/html',
        ]);
        $html = (string) $client->getResponse()->getContent();

        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $client->getResponse()->getStatusCode());
        self::assertStringContainsString('Something went wrong', $html);
        self::assertStringNotContainsString('http-err-user@example.com', $html);
        self::assertStringNotContainsString('ROLE_USER', $html);
        self::assertStringNotContainsString('data-http-error-diagnostic', $html);
        self::assertStringNotContainsString('Administrator diagnostic', $html);
        $this->assertNoTechnicalLeak($html);
    }

    /**
     * @brief The dark theme already stored on the request is applied to the error page.
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function testCriticalFallbackServesAutonomousPageWithoutSecondaryLeak(): void
    {
        $client = static::createClient();
        /** @var HttpErrorRenderGuard $renderGuard */
        $renderGuard = static::getContainer()->get(HttpErrorRenderGuard::class);
        $renderGuard->forceRenderFailure = true;

        $client->request('GET', '/_test/http-error/502?lang=en&token=forbidden-probe-token', [], [], [
            'HTTP_ACCEPT' => 'text/html',
        ]);
        $response = $client->getResponse();
        $html = (string) $response->getContent();

        self::assertSame(Response::HTTP_BAD_GATEWAY, $response->getStatusCode());
        self::assertStringContainsString('data-http-error-critical-fallback', $html);
        self::assertStringNotContainsString('data-http-error-page', $html);
        self::assertStringNotContainsString('data-http-error-diagnostic', $html);
        self::assertStringNotContainsString('http_error.critical.render_simulation', $html);
        self::assertStringNotContainsString('forbidden-probe-token', $html);
        $this->assertNoTechnicalLeak($html);
    }

    /**
     * @brief Administrators still receive only the public fallback when rendering fails.
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function testCriticalFallbackStaysPublicForAdministrators(): void
    {
        $user = $this->buildUser(['ROLE_ADMIN'], 4406);
        TestUserProvider::register($user);

        $client = static::createClient();
        /** @var HttpErrorRenderGuard $renderGuard */
        $renderGuard = static::getContainer()->get(HttpErrorRenderGuard::class);
        $renderGuard->forceRenderFailure = true;

        $client->loginUser($user, 'main');
        $client->request('GET', '/_test/http-error/500?lang=en', [], [], [
            'HTTP_ACCEPT' => 'text/html',
        ]);
        $html = (string) $client->getResponse()->getContent();

        self::assertStringContainsString('data-http-error-critical-fallback', $html);
        self::assertStringNotContainsString('Administrator diagnostic', $html);
        self::assertStringNotContainsString('HttpErrorProbeController', $html);
        self::assertStringNotContainsString('data-http-error-reference', $html);
    }

    /**
     * @brief Primary error logging still happens before the critical fallback renders.
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function testCriticalFallbackStillLeavesPrimaryHttpErrorLogEntry(): void
    {
        $logFile = dirname(__DIR__, 3).'/var/log/http_error_test.log';
        if (is_file($logFile)) {
            unlink($logFile);
        }

        $client = static::createClient();
        /** @var HttpErrorRenderGuard $renderGuard */
        $renderGuard = static::getContainer()->get(HttpErrorRenderGuard::class);
        $renderGuard->forceRenderFailure = true;

        $client->request('GET', '/_test/http-error/500?lang=en', [], [], [
            'HTTP_ACCEPT' => 'text/html',
        ]);

        self::assertFileExists($logFile);
        $log = (string) file_get_contents($logFile);
        self::assertStringContainsString('http_error.probe.http', $log);
        self::assertStringContainsString('error_id=', $log);
    }

    /**
     * @brief The dark theme already stored on the request is applied to the error page.
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function testThemeFromTheOriginalRequestIsApplied(): void
    {
        $client = static::createClient();
        $client->getCookieJar()->set(new Cookie('site_theme', 'dark', null, '/', 'localhost'));
        $client->request('GET', '/_test/http-error/404?lang=en', [], [], [
            'HTTP_ACCEPT' => 'text/html',
        ]);
        $html = (string) $client->getResponse()->getContent();

        self::assertStringContainsString('data-bs-theme="dark"', $html);
        self::assertStringContainsString('theme-dark', $html);
    }

    /**
     * @brief The template itself does not extend the application chrome or mention failures.
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function testTemplateStaysFreeOfApplicationChromeAndTechnicalWords(): void
    {
        $root = dirname(__DIR__, 3);
        $template = strtolower((string) file_get_contents($root.'/templates/http_error/error.html.twig'));

        self::assertStringNotContainsString('extends', $template);
        self::assertStringNotContainsString('storage_nav', $template);
        self::assertStringNotContainsString('files-operations', $template);
        self::assertStringNotContainsString('exception', $template);
        self::assertStringNotContainsString('stack', $template);
        self::assertStringContainsString('error_controller: App\\Controller\\HttpErrorController::show', (string) file_get_contents($root.'/config/packages/framework.yaml'));
        self::assertSame(
            array_keys(self::EXPECTED_ACTIONS),
            HttpErrorCatalog::DEDICATED_STATUS_CODES,
        );
    }

    /**
     * @brief Assert the shared public shell and the private cache header.
     * @param Response $response Error response.
     * @param string $html Response body.
     * @param int $statusCode Expected status mirrored in the page.
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    private function assertPublicShell(Response $response, string $html, int $statusCode): void
    {
        $cacheControl = (string) $response->headers->get('Cache-Control');
        self::assertStringContainsString('private', $cacheControl);
        self::assertStringContainsString('no-store', $cacheControl);
        self::assertStringContainsString('data-http-error-page', $html);
        self::assertStringContainsString('data-http-error-status="'.$statusCode.'"', $html);
        self::assertStringContainsString('http-error.css', $html);
        self::assertStringContainsString('StuWebStorage', $html);
        self::assertStringNotContainsString('storageNavCollapse', $html);
        self::assertStringNotContainsString('files-operations.js', $html);
        self::assertStringNotContainsString('data-http-error-diagnostic', $html);
        $this->assertNoTechnicalLeak($html);
    }

    /**
     * @brief Assert the action buttons, in order, and no extra action kinds.
     * @param string $html Response body.
     * @param list<string> $expected Action kinds.
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    private function assertActions(string $html, array $expected): void
    {
        preg_match_all('/data-http-error-action="([a-z]+)"/', $html, $matches);
        self::assertSame($expected, $matches[1]);
    }

    /**
     * @brief Assert the support reference is present and opaque.
     * @param string $html Response body.
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    private function assertOpaqueReference(string $html): void
    {
        self::assertSame(1, preg_match('/data-http-error-reference>([a-f0-9]{32})</', $html, $matches));
        self::assertArrayHasKey(1, $matches);
    }

    /**
     * @brief Assert the body does not carry exception or infrastructure details.
     * @param string $html Response body.
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    private function buildUser(array $roles, int $id): User
    {
        $user = (new User())
            ->setEmail(sprintf('http-err-%d@example.com', $id))
            ->setPseudonym(sprintf('http-err-%d', $id))
            ->setPassword('test')
            ->setRoles($roles)
            ->setActive(true)
            ->setSetupConfirmed(true);
        $reflection = new \ReflectionProperty(User::class, 'id');
        $reflection->setValue($user, $id);

        return $user;
    }

    /**
     * @brief Assert the body does not carry exception or infrastructure details.
     * @param string $html Response body.
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    private function assertNoTechnicalLeak(string $html): void
    {
        self::assertStringNotContainsString('http_error.probe.http', $html);
        self::assertStringNotContainsString('http_error.probe.runtime', $html);
        self::assertStringNotContainsString('forbidden-probe-token', $html);
        self::assertStringNotContainsString('RuntimeException', $html);
        self::assertStringNotContainsString('HttpErrorProbeController', $html);
        self::assertStringNotContainsString('HttpException', $html);
        self::assertStringNotContainsString('Stack trace', $html);
        self::assertStringNotContainsString('src/', $html);
        self::assertStringNotContainsString('/var/www', $html);
        self::assertStringNotContainsString('vendor/symfony', $html);
        self::assertStringNotContainsString('SQLSTATE', $html);
        self::assertStringNotContainsString('APP_SECRET', $html);
    }
}
