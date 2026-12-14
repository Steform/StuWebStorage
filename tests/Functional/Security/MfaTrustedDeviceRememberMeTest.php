<?php

declare(strict_types=1);

namespace App\Tests\Functional\Security;

use App\Entity\LoginTotpChallenge;
use App\Entity\TrustedDevice;
use App\Entity\User;
use DateInterval;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\MailerAssertionsTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie as BrowserCookie;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mime\Email;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * @brief HTTP contract: a trusted device or a disabled email factor still follows the remember-me checkbox, and the cookie is not a trusted device.
 * @date 2026-12-07
 * @author Stephane H.
 */
final class MfaTrustedDeviceRememberMeTest extends WebTestCase
{
    use MailerAssertionsTrait;

    private const PASSWORD = 'Correct-horse-1';

    private const USER_AGENT = 'StuWebStorage-MfaTest/1.0';

    private const OTHER_USER_AGENT = 'StuWebStorage-MfaTest/2.0';

    private const ACCEPT_LANGUAGE = 'fr-FR,fr;q=0.9';

    private const CLIENT_IP = '203.0.113.10';

    private const OTHER_IP = '203.0.113.20';

    /**
     * @brief A still-valid trusted device plus the checkbox skips the email code and sets REMEMBERME.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    public function testTrustedDeviceWithRememberMeSkipsEmailCodeAndSetsCookie(): void
    {
        $client = static::createClient();
        $user = $this->persistUser(true);
        try {
            $this->rememberDevice($user, self::CLIENT_IP, self::USER_AGENT);

            $response = $this->submitPassword($client, $user->getEmail(), '1', $this->deviceServer());

            self::assertTrue($response->isRedirect());
            self::assertStringNotContainsString('/login/totp', (string) $response->headers->get('Location'));
            self::assertNull($client->getRequest()->getSession()->get('auth.totp_pending_user_id'));
            self::assertTrue($this->hasUsableRememberMeCookie($response));
            self::assertEmailCount(0);
            self::assertSame(1, $this->countTrustedDevices($user));
        } finally {
            $this->deleteUser($user);
        }
    }

    /**
     * @brief A trusted device does not mint REMEMBERME when the checkbox is absent.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    public function testTrustedDeviceWithoutRememberMeSkipsEmailCodeAndSetsNoCookie(): void
    {
        $client = static::createClient();
        $user = $this->persistUser(true);
        try {
            $this->rememberDevice($user, self::CLIENT_IP, self::USER_AGENT);

            $response = $this->submitPassword($client, $user->getEmail(), null, $this->deviceServer());

            self::assertTrue($response->isRedirect());
            self::assertStringNotContainsString('/login/totp', (string) $response->headers->get('Location'));
            self::assertNull($client->getRequest()->getSession()->get('auth.totp_pending_user_id'));
            self::assertFalse($this->hasUsableRememberMeCookie($response));
            self::assertEmailCount(0);
            self::assertSame(1, $this->countTrustedDevices($user));
        } finally {
            $this->deleteUser($user);
        }
    }

    /**
     * @brief A user without email MFA gets the checkbox cookie and no trusted-device row.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    public function testDisabledMfaWithRememberMeSetsCookieWithoutTrustedDevice(): void
    {
        $client = static::createClient();
        $user = $this->persistUser(false);
        try {
            $response = $this->submitPassword($client, $user->getEmail(), '1', $this->deviceServer());

            self::assertTrue($response->isRedirect());
            self::assertStringNotContainsString('/login/totp', (string) $response->headers->get('Location'));
            self::assertNull($client->getRequest()->getSession()->get('auth.totp_pending_user_id'));
            self::assertTrue($this->hasUsableRememberMeCookie($response));
            self::assertEmailCount(0);
            self::assertSame(0, $this->countTrustedDevices($user));
        } finally {
            $this->deleteUser($user);
        }
    }

    /**
     * @brief After a completed email code, the same fingerprint skips the code even if REMEMBERME was removed.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    public function testNextPasswordLoginWithSameFingerprintSkipsEmailCodeWithoutCookie(): void
    {
        $client = static::createClient();
        $user = $this->persistUser(true);
        try {
            $server = $this->deviceServer();
            $loginResponse = $this->submitPassword($client, $user->getEmail(), '1', $server);
            self::assertStringContainsString('/login/totp', (string) $loginResponse->headers->get('Location'));
            self::assertEmailCount(1);

            $client->request('POST', '/login/totp', ['totp' => $this->extractTotpCodeFromLastMail()], [], $server);
            $totpResponse = $client->getResponse();
            self::assertSame('/', (string) $totpResponse->headers->get('Location'));
            self::assertTrue($this->hasUsableRememberMeCookie($totpResponse));
            self::assertSame($this->fingerprint(self::USER_AGENT, self::CLIENT_IP), $this->soleTrustedDevice($user)->getDeviceFingerprint());
            $this->assertTrustedForSixMonths($this->soleTrustedDevice($user));

            $client->getCookieJar()->clear();
            $secondLogin = $this->submitPassword($client, $user->getEmail(), null, $server);

            self::assertTrue($secondLogin->isRedirect());
            self::assertStringNotContainsString('/login/totp', (string) $secondLogin->headers->get('Location'));
            self::assertNull($client->getRequest()->getSession()->get('auth.totp_pending_user_id'));
            self::assertFalse($this->hasUsableRememberMeCookie($secondLogin));
            self::assertEmailCount(0);
            self::assertSame(1, $this->countTrustedDevices($user));
        } finally {
            $this->deleteUser($user);
        }
    }

    /**
     * @brief A valid REMEMBERME cookie does not skip the email code when the fingerprint is unknown.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    public function testRememberMeCookieDoesNotReplaceTrustedDevice(): void
    {
        $client = static::createClient();
        $user = $this->persistUser(true);
        try {
            $this->submitPassword($client, $user->getEmail(), '1', $this->deviceServer());
            $client->request('POST', '/login/totp', ['totp' => $this->extractTotpCodeFromLastMail()], [], $this->deviceServer());
            self::assertTrue($this->hasUsableRememberMeCookie($client->getResponse()));
            $rememberMe = $this->extractRememberMeCookie($client);

            $this->deleteTrustedDevices($user);
            $client->getCookieJar()->clear();
            $response = $this->submitPassword($client, $user->getEmail(), '1', $this->deviceServer(self::OTHER_IP), $rememberMe);

            self::assertTrue($response->isRedirect());
            self::assertStringContainsString('/login/totp', (string) $response->headers->get('Location'));
            self::assertSame((int) $user->getId(), (int) $client->getRequest()->getSession()->get('auth.totp_pending_user_id'));
            self::assertFalse($this->hasUsableRememberMeCookie($response));
            self::assertEmailCount(1);
            self::assertSame(0, $this->countTrustedDevices($user));
        } finally {
            $this->deleteUser($user);
        }
    }

    /**
     * @brief An expired trusted device does not skip the email code.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    public function testExpiredTrustedDeviceStillRequiresEmailCode(): void
    {
        $client = static::createClient();
        $user = $this->persistUser(true);
        try {
            $this->rememberDevice($user, self::CLIENT_IP, self::USER_AGENT, new DateTimeImmutable('-1 day'));

            $response = $this->submitPassword($client, $user->getEmail(), '1', $this->deviceServer());

            self::assertStringContainsString('/login/totp', (string) $response->headers->get('Location'));
            self::assertSame((int) $user->getId(), (int) $client->getRequest()->getSession()->get('auth.totp_pending_user_id'));
            self::assertFalse($this->hasUsableRememberMeCookie($response));
            self::assertEmailCount(1);
        } finally {
            $this->deleteUser($user);
        }
    }

    /**
     * @brief A different User-Agent is another fingerprint and still requires the email code.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    public function testDifferentUserAgentStillRequiresEmailCode(): void
    {
        $client = static::createClient();
        $user = $this->persistUser(true);
        try {
            $this->rememberDevice($user, self::CLIENT_IP, self::USER_AGENT);

            $response = $this->submitPassword($client, $user->getEmail(), '1', $this->deviceServer(self::CLIENT_IP, self::OTHER_USER_AGENT));

            self::assertStringContainsString('/login/totp', (string) $response->headers->get('Location'));
            self::assertSame((int) $user->getId(), (int) $client->getRequest()->getSession()->get('auth.totp_pending_user_id'));
            self::assertFalse($this->hasUsableRememberMeCookie($response));
            self::assertEmailCount(1);
            self::assertSame(1, $this->countTrustedDevices($user));
            self::assertSame($this->fingerprint(self::USER_AGENT, self::CLIENT_IP), $this->soleTrustedDevice($user)->getDeviceFingerprint());
        } finally {
            $this->deleteUser($user);
        }
    }

    /**
     * @brief Server parameters that feed the trusted-device fingerprint.
     * @param string $ip Client IP stored in REMOTE_ADDR.
     * @param string $userAgent User-Agent header.
     * @return array<string, string>
     * @date 2026-12-07
     * @author Stephane H.
     */
    private function deviceServer(string $ip = self::CLIENT_IP, string $userAgent = self::USER_AGENT): array
    {
        return [
            'HTTP_USER_AGENT' => $userAgent,
            'HTTP_ACCEPT_LANGUAGE' => self::ACCEPT_LANGUAGE,
            'REMOTE_ADDR' => $ip,
        ];
    }

    /**
     * @brief Fingerprint formula used by TrustedDeviceService: SHA-256 of User-Agent, Accept-Language and IP.
     * @param string $userAgent User-Agent header.
     * @param string $ip Client IP.
     * @return string
     * @date 2026-12-07
     * @author Stephane H.
     */
    private function fingerprint(string $userAgent, string $ip): string
    {
        return hash('sha256', implode('|', [$userAgent, self::ACCEPT_LANGUAGE, $ip]));
    }

    /**
     * @brief Submit the password form with a fixed device fingerprint.
     * @param KernelBrowser $client HTTP client.
     * @param string $email Account email.
     * @param string|null $rememberMe Raw `_remember_me` value, or null when the field is omitted.
     * @param array<string, string> $server Device server parameters.
     * @param BrowserCookie|null $rememberMeCookie Cookie restored after the login page is loaded.
     * @return Response
     * @date 2026-12-07
     * @author Stephane H.
     */
    private function submitPassword(KernelBrowser $client, string $email, ?string $rememberMe, array $server, ?BrowserCookie $rememberMeCookie = null): Response
    {
        $crawler = $client->request('GET', '/login', [], [], $server);
        $csrf = $crawler->filterXPath('//input[@name="_csrf_token"]')->attr('value');
        self::assertNotNull($csrf);

        if ($rememberMeCookie instanceof BrowserCookie) {
            $client->getCookieJar()->set($rememberMeCookie);
        }

        $parameters = [
            'email' => $email,
            'password' => self::PASSWORD,
            '_csrf_token' => $csrf,
        ];
        if ($rememberMe !== null) {
            $parameters['_remember_me'] = $rememberMe;
        }

        $client->request('POST', '/login/check', $parameters, [], $server);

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
     * @brief Copy the usable REMEMBERME cookie out of the client jar.
     * @param KernelBrowser $client HTTP client.
     * @return BrowserCookie
     * @date 2026-12-07
     * @author Stephane H.
     */
    private function extractRememberMeCookie(KernelBrowser $client): BrowserCookie
    {
        $cookie = $client->getCookieJar()->get('REMEMBERME');
        self::assertInstanceOf(BrowserCookie::class, $cookie);
        self::assertNotSame('', $cookie->getValue());

        return new BrowserCookie($cookie->getName(), $cookie->getValue(), $cookie->getExpiresTime(), $cookie->getPath(), $cookie->getDomain());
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
     * @brief Insert one trusted-device row for the fingerprint formula under test.
     * @param User $user Account.
     * @param string $ip Client IP.
     * @param string $userAgent User-Agent header.
     * @param DateTimeImmutable|null $trustedUntil Trust end. Six months from now when omitted.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    private function rememberDevice(User $user, string $ip, string $userAgent, ?DateTimeImmutable $trustedUntil = null): void
    {
        $device = new TrustedDevice(
            (int) $user->getId(),
            $this->fingerprint($userAgent, $ip),
            $trustedUntil ?? (new DateTimeImmutable())->add(new DateInterval('P6M')),
        );
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($device);
        $entityManager->flush();
    }

    /**
     * @brief The trust window created by a successful code is six months.
     * @param TrustedDevice $device Stored device.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    private function assertTrustedForSixMonths(TrustedDevice $device): void
    {
        $expected = (new DateTimeImmutable())->add(new DateInterval('P6M'));
        $delta = abs($device->getTrustedUntil()->getTimestamp() - $expected->getTimestamp());

        self::assertLessThan(120, $delta);
    }

    /**
     * @brief The single trusted-device row of the account.
     * @param User $user Account.
     * @return TrustedDevice
     * @date 2026-12-07
     * @author Stephane H.
     */
    private function soleTrustedDevice(User $user): TrustedDevice
    {
        $devices = static::getContainer()->get(EntityManagerInterface::class)
            ->getRepository(TrustedDevice::class)
            ->findBy(['userId' => (int) $user->getId()]);
        self::assertCount(1, $devices);
        self::assertInstanceOf(TrustedDevice::class, $devices[0]);

        return $devices[0];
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
     * @brief Remove trusted-device rows without removing the account.
     * @param User $user Account.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    private function deleteTrustedDevices(User $user): void
    {
        static::getContainer()->get(EntityManagerInterface::class)
            ->createQuery('DELETE FROM '.TrustedDevice::class.' d WHERE d.userId = :userId')
            ->setParameter('userId', (int) $user->getId())
            ->execute();
    }

    /**
     * @brief Persist a throwaway account.
     * @param bool $totpEnabled Whether email MFA is required.
     * @return User
     * @date 2026-12-07
     * @author Stephane H.
     */
    private function persistUser(bool $totpEnabled): User
    {
        $user = (new User())
            ->setEmail('sec-mfa-005-'.bin2hex(random_bytes(4)).'@example.test')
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
     * @brief Remove the throwaway account, its challenges and its trusted devices.
     * @param User $user Account created for this test.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    private function deleteUser(User $user): void
    {
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $this->deleteTrustedDevices($user);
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
