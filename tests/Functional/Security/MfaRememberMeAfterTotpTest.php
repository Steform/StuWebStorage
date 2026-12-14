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
 * @brief HTTP contract: the remember-me cookie is minted only after the email code is accepted.
 * @date 2026-12-07
 * @author Stephane H.
 */
final class MfaRememberMeAfterTotpTest extends WebTestCase
{
    use MailerAssertionsTrait;

    private const PASSWORD = 'Correct-horse-1';

    /**
     * @brief A checked remember-me box yields a cookie only once the email code is valid, and that cookie opens /files.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    public function testRememberMeCookieIsIssuedAfterValidEmailCode(): void
    {
        $client = static::createClient();
        $user = $this->persistUser();
        try {
            $loginResponse = $this->submitPassword($client, $user->getEmail(), '1');
            self::assertStringContainsString('/login/totp', (string) $loginResponse->headers->get('Location'));
            self::assertFalse($this->hasUsableRememberMeCookie($loginResponse));

            $code = $this->extractTotpCodeFromLastMail();
            $client->request('POST', '/login/totp', ['totp' => $code]);
            $totpResponse = $client->getResponse();

            self::assertTrue($totpResponse->isRedirect());
            self::assertSame('/', (string) $totpResponse->headers->get('Location'));
            self::assertNull($client->getRequest()->getSession()->get('auth.totp_pending_user_id'));
            self::assertSame($user->getSessionVersion(), (int) $client->getRequest()->getSession()->get('auth.session_version'));
            self::assertTrue($this->hasUsableRememberMeCookie($totpResponse));
            self::assertGreaterThan(0, $this->countTrustedDevices($user));

            $proof = $client->getRequest()->getSession()->get('auth.remember_proof');
            self::assertIsString($proof);
            $this->dropNonRememberMeCookies($client);
            $client->request('GET', '/files', [], [], ['HTTP_X_REMEMBER_PROOF' => $proof]);
            $filesResponse = $client->getResponse();

            self::assertSame(Response::HTTP_OK, $filesResponse->getStatusCode());
            self::assertStringNotContainsString('/login/totp', (string) $filesResponse->headers->get('Location'));
            self::assertFalse($this->responseClearsRememberMe($filesResponse));
            self::assertNotNull($client->getCookieJar()->get('REMEMBERME'));
        } finally {
            $this->deleteUser($user);
        }
    }

    /**
     * @brief Skipping the checkbox does not mint a cookie and does not trust the device.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    public function testValidEmailCodeWithoutRememberMeDoesNotMintCookie(): void
    {
        $client = static::createClient();
        $user = $this->persistUser();
        try {
            $this->submitPassword($client, $user->getEmail(), null);
            $code = $this->extractTotpCodeFromLastMail();
            $client->request('POST', '/login/totp', ['totp' => $code]);
            $response = $client->getResponse();

            self::assertTrue($response->isRedirect());
            self::assertSame('/', (string) $response->headers->get('Location'));
            self::assertFalse($this->hasUsableRememberMeCookie($response));
            self::assertSame(0, $this->countTrustedDevices($user));
        } finally {
            $this->deleteUser($user);
        }
    }

    /**
     * @brief A rejected code keeps the pending login and does not mint a cookie.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    public function testInvalidEmailCodeKeepsPendingLogin(): void
    {
        $client = static::createClient();
        $user = $this->persistUser();
        try {
            $this->submitPassword($client, $user->getEmail(), '1');
            $pendingUserId = (int) $client->getRequest()->getSession()->get('auth.totp_pending_user_id');

            $client->request('POST', '/login/totp', ['totp' => '000000']);
            $response = $client->getResponse();

            self::assertTrue($response->isRedirect());
            self::assertStringContainsString('/login/totp', (string) $response->headers->get('Location'));
            self::assertStringContainsString('auth.totp.invalid', (string) $response->headers->get('Location'));
            self::assertSame($pendingUserId, (int) $client->getRequest()->getSession()->get('auth.totp_pending_user_id'));
            self::assertFalse($this->hasUsableRememberMeCookie($response));
            self::assertSame(0, $this->countTrustedDevices($user));
        } finally {
            $this->deleteUser($user);
        }
    }

    /**
     * @brief An authenticated session without a pending MFA flag does not mint a cookie.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    public function testTotpSubmitWithoutPendingFlagRedirectsToLogin(): void
    {
        $client = static::createClient();
        $user = $this->persistUser(false);
        try {
            $this->submitPassword($client, $user->getEmail(), null);
            $client->request('POST', '/login/totp', ['totp' => '123456']);
            $response = $client->getResponse();

            self::assertTrue($response->isRedirect());
            self::assertSame('/login', (string) $response->headers->get('Location'));
            self::assertFalse($this->hasUsableRememberMeCookie($response));
        } finally {
            $this->deleteUser($user);
        }
    }

    /**
     * @brief The string "0" is not a remember-me request.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    public function testRememberMeZeroDoesNotArmPersistentLogin(): void
    {
        $client = static::createClient();
        $user = $this->persistUser();
        try {
            $this->submitPassword($client, $user->getEmail(), '0');

            self::assertFalse((bool) $client->getRequest()->getSession()->get('auth.totp_remember'));
        } finally {
            $this->deleteUser($user);
        }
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
        $cookies = $jar->all();
        foreach ($cookies as $cookie) {
            if (strtoupper($cookie->getName()) === 'REMEMBERME') {
                continue;
            }
            $jar->expire($cookie->getName(), $cookie->getPath(), $cookie->getDomain());
        }
    }

    /**
     * @brief Whether the response expires REMEMBERME instead of leaving the persistent token in place.
     * @param Response $response HTTP response.
     * @return bool
     * @date 2026-12-10
     * @author Stephane H.
     */
    private function responseClearsRememberMe(Response $response): bool
    {
        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getName() === 'REMEMBERME' && !$this->isUsableRememberMeCookie($cookie)) {
                return true;
            }
        }

        return false;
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
     * @param bool $totpEnabled Whether email MFA is required.
     * @return User
     * @date 2026-12-07
     * @author Stephane H.
     */
    private function persistUser(bool $totpEnabled = true): User
    {
        $user = (new User())
            ->setEmail('sec-mfa-002-'.bin2hex(random_bytes(4)).'@example.test')
            ->setPseudonym('sec-mfa')
            ->setRoles(['ROLE_SHARE_SEND'])
            ->setActive(true)
            ->setSetupConfirmed(true)
            ->setTotpEnabled($totpEnabled);
        /** @var UserPasswordHasherInterface $hasher */
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        $user->setPassword($hasher->hashPassword($user, self::PASSWORD));

        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($user);
        $entityManager->flush();

        return $user;
    }

    /**
     * @brief Count trusted-device rows for the account.
     * @param User $user Account.
     * @return int
     * @date 2026-12-07
     * @author Stephane H.
     */
    private function countTrustedDevices(User $user): int
    {
        return (int) static::getContainer()->get(EntityManagerInterface::class)
            ->getRepository(TrustedDevice::class)
            ->count(['userId' => (int) $user->getId()]);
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
