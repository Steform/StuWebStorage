<?php

declare(strict_types=1);

namespace App\Tests\Functional\Security;

use App\Entity\LoginTotpChallenge;
use App\Entity\TrustedDevice;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\MailerAssertionsTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mime\Email;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * @brief HTTP contract: a pending email code blocks protected routes, and only a post-code remember-me cookie reopens them.
 * @date 2026-12-07
 * @author Stephane H.
 */
final class MfaPendingAccessTest extends WebTestCase
{
    use MailerAssertionsTrait;

    private const PASSWORD = 'Correct-horse-1';

    /**
     * @brief Pending MFA redirects protected pages and leaves the TOTP, resend, and logout routes usable.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    public function testPendingSessionBlocksProtectedRoutesAndKeepsTotpRoutes(): void
    {
        $client = static::createClient();
        $user = $this->persistUser(['ROLE_ADMIN']);
        try {
            $this->submitPassword($client, $user->getEmail(), null);
            self::assertSame((int) $user->getId(), (int) $client->getRequest()->getSession()->get('auth.totp_pending_user_id'));

            $this->assertPendingRedirect($client, 'GET', '/files', 'files-listing-shell');
            $this->assertPendingRedirect($client, 'GET', '/profile', $user->getEmail());
            $this->assertPendingRedirect($client, 'GET', '/', 'storage-hero-title');
            $this->assertPendingRedirect($client, 'GET', '/admin/users', 'admin_users_index');
            $this->assertPendingRedirect($client, 'POST', '/files/upload', 'files-listing-shell');
            $this->assertPendingRedirect($client, 'GET', '/dl/file/1', 'files-listing-shell');

            $crawler = $client->request('GET', '/login/totp');
            $totpPage = $client->getResponse();
            self::assertSame(Response::HTTP_OK, $totpPage->getStatusCode());
            self::assertGreaterThan(0, $crawler->filterXPath('//input[@name="totp"]')->count());
            $resendToken = $crawler->filterXPath('//*[@id="login-totp-resend-root"]')->attr('data-csrf-token');
            self::assertNotNull($resendToken);

            $client->request('POST', '/login/totp/resend', ['_csrf_token' => $resendToken]);
            $resend = $client->getResponse();
            self::assertFalse($resend->isRedirect());
            self::assertContains($resend->getStatusCode(), [Response::HTTP_OK, Response::HTTP_TOO_MANY_REQUESTS]);
            self::assertStringNotContainsString('files-listing-shell', $resend->getContent());
            self::assertStringContainsString('auth.totp.challenge.', $resend->getContent());

            $client->request('POST', '/login/totp', ['totp' => '000000']);
            $rejected = $client->getResponse();
            self::assertTrue($rejected->isRedirect());
            self::assertStringContainsString('/login/totp', (string) $rejected->headers->get('Location'));
            self::assertStringContainsString('auth.totp.invalid', (string) $rejected->headers->get('Location'));

            $client->request('GET', '/logout');
            $logout = $client->getResponse();
            self::assertTrue($logout->isRedirect());
            self::assertStringNotContainsString('/login/totp', (string) $logout->headers->get('Location'));
        } finally {
            $this->deleteUser($user);
        }
    }

    /**
     * @brief The remember-me cookie from the password response does not open the file listing by itself.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    public function testPasswordRememberMeCookieAloneDoesNotOpenFiles(): void
    {
        $client = static::createClient();
        $user = $this->persistUser(['ROLE_SHARE_SEND']);
        try {
            $loginResponse = $this->submitPassword($client, $user->getEmail(), '1');
            self::assertStringContainsString('/login/totp', (string) $loginResponse->headers->get('Location'));
            self::assertFalse($this->hasUsableRememberMeCookie($loginResponse));

            $this->dropNonRememberMeCookies($client);
            $client->request('GET', '/files');
            $filesResponse = $client->getResponse();

            self::assertNotSame(Response::HTTP_OK, $filesResponse->getStatusCode());
            self::assertStringNotContainsString('files-listing-shell', $filesResponse->getContent());
        } finally {
            $this->deleteUser($user);
        }
    }

    /**
     * @brief A remember-me cookie minted after the email code opens the file listing without the pending flag.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    public function testRememberMeCookieAfterEmailCodeOpensFiles(): void
    {
        $client = static::createClient();
        $user = $this->persistUser(['ROLE_SHARE_SEND']);
        try {
            $this->submitPassword($client, $user->getEmail(), '1');
            $code = $this->extractTotpCodeFromLastMail();
            $client->request('POST', '/login/totp', ['totp' => $code]);
            $totpResponse = $client->getResponse();

            self::assertSame('/', (string) $totpResponse->headers->get('Location'));
            self::assertTrue($this->hasUsableRememberMeCookie($totpResponse));
            self::assertNull($client->getRequest()->getSession()->get('auth.totp_pending_user_id'));

            $this->dropNonRememberMeCookies($client);
            $client->request('GET', '/files');
            $filesResponse = $client->getResponse();

            self::assertSame(Response::HTTP_OK, $filesResponse->getStatusCode());
            self::assertStringContainsString('files-listing-shell', $filesResponse->getContent());
        } finally {
            $this->deleteUser($user);
        }
    }

    /**
     * @brief A protected request during pending MFA must leave the page and must not render it.
     * @param KernelBrowser $client HTTP client already waiting for the email code.
     * @param string $method HTTP method.
     * @param string $uri Request path.
     * @param string $pageMarker Text that belongs to the protected page.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    private function assertPendingRedirect(KernelBrowser $client, string $method, string $uri, string $pageMarker): void
    {
        $client->request($method, $uri);
        $response = $client->getResponse();

        self::assertTrue($response->isRedirect(), $method.' '.$uri.' should redirect while MFA is pending.');
        $location = (string) $response->headers->get('Location');
        self::assertStringContainsString('/login/totp', $location);
        self::assertStringNotContainsString($pageMarker, $response->getContent());
    }

    /**
     * @brief Submit the password form.
     * @param KernelBrowser $client HTTP client.
     * @param string $email Account email.
     * @param string|null $rememberMe Raw `_remember_me` value, or null when the field is omitted.
     * @return Response
     * @date 2026-12-07
     * @author Stephane H.
     */
    private function submitPassword(KernelBrowser $client, string $email, ?string $rememberMe): Response
    {
        $crawler = $client->request('GET', '/login');
        $csrf = $crawler->filterXPath('//input[@name="_csrf_token"]')->attr('value');
        self::assertNotNull($csrf);

        $parameters = [
            'email' => $email,
            'password' => self::PASSWORD,
            '_csrf_token' => $csrf,
        ];
        if ($rememberMe !== null) {
            $parameters['_remember_me'] = $rememberMe;
        }

        $client->request('POST', '/login/check', $parameters);

        return $client->getResponse();
    }

    /**
     * @brief Read the plaintext email code captured during the password request.
     * @return string
     * @date 2026-12-07
     * @author Stephane H.
     */
    private function extractTotpCodeFromLastMail(): string
    {
        $message = self::getMailerMessage();
        self::assertNotNull($message);
        if ($message instanceof TemplatedEmail) {
            $code = $message->getContext()['totpCode'] ?? null;
            if (is_string($code) && preg_match('/^\d{6}$/', $code) === 1) {
                return $code;
            }
        }
        if ($message instanceof Email) {
            $body = (string) ($message->getTextBody() ?? $message->getHtmlBody() ?? '');
            if (preg_match('/\b(\d{6})\b/', $body, $matches) === 1) {
                return $matches[1];
            }
        }

        self::fail('TOTP code was not found in the captured email.');
    }

    /**
     * @brief Drop every cookie except REMEMBERME so the next request can only use the persistent login.
     * @param KernelBrowser $client HTTP client.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    private function dropNonRememberMeCookies(KernelBrowser $client): void
    {
        $jar = $client->getCookieJar();
        foreach ($jar->all() as $cookie) {
            if (strtoupper($cookie->getName()) === 'REMEMBERME') {
                continue;
            }
            $jar->expire($cookie->getName(), $cookie->getPath(), $cookie->getDomain());
        }
    }

    /**
     * @brief Whether the response carries a remember-me cookie a later request could consume.
     * @param Response $response HTTP response.
     * @return bool
     * @date 2026-12-07
     * @author Stephane H.
     */
    private function hasUsableRememberMeCookie(Response $response): bool
    {
        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getName() === 'REMEMBERME' && $this->isUsableRememberMeCookie($cookie)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @brief A clearing cookie has an empty value or an expiration already in the past.
     * @param Cookie $cookie Remember-me cookie.
     * @return bool
     * @date 2026-12-07
     * @author Stephane H.
     */
    private function isUsableRememberMeCookie(Cookie $cookie): bool
    {
        $value = $cookie->getValue();
        if ($value === null || $value === '') {
            return false;
        }

        $expires = $cookie->getExpiresTime();

        return $expires === 0 || $expires > time();
    }

    /**
     * @brief Persist a throwaway account.
     * @param list<string> $roles Stored roles. ROLE_USER is added by the entity.
     * @return User
     * @date 2026-12-07
     * @author Stephane H.
     */
    private function persistUser(array $roles): User
    {
        $user = (new User())
            ->setEmail('sec-mfa-004-'.bin2hex(random_bytes(4)).'@example.test')
            ->setPseudonym('sec-mfa')
            ->setRoles($roles)
            ->setActive(true)
            ->setSetupConfirmed(true)
            ->setTotpEnabled(true);
        /** @var UserPasswordHasherInterface $hasher */
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        $user->setPassword($hasher->hashPassword($user, self::PASSWORD));

        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($user);
        $entityManager->flush();

        return $user;
    }

    /**
     * @brief Remove the throwaway account, its challenges and its trusted devices.
     * @param User $user Account created for this test.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    private function deleteUser(User $user): void
    {
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $entityManager->createQuery('DELETE FROM '.TrustedDevice::class.' d WHERE d.userId = :userId')
            ->setParameter('userId', (int) $user->getId())
            ->execute();
        $entityManager->createQuery('DELETE FROM '.LoginTotpChallenge::class.' c WHERE c.identity = :identity')
            ->setParameter('identity', strtolower($user->getEmail()))
            ->execute();
        $managed = $entityManager->find(User::class, $user->getId());
        if ($managed instanceof User) {
            $entityManager->remove($managed);
            $entityManager->flush();
        }
    }
}
