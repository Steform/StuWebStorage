<?php

declare(strict_types=1);

namespace App\Tests\Functional\Security;

use App\Entity\LoginTotpChallenge;
use App\Entity\TrustedDevice;
use App\Entity\User;
use App\Service\Auth\TotpChallengeService;
use App\Service\Profile\ProfileUpdateService;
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
use Symfony\Component\Security\Http\RememberMe\RememberMeDetails;

/**
 * @brief Security net for the remember-me MFA bypass and the legitimate login paths.
 *
 * `/files` is the page that requires a completed login. It is granted to ROLE_SHARE,
 * which ROLE_SHARE_SEND includes, so a leaked cookie is visible as HTTP 200.
 *
 * @date 2026-12-07
 * @author Stephane H.
 */
final class MfaRememberMeTest extends WebTestCase
{
    use MailerAssertionsTrait;

    private const PASSWORD = 'Correct-horse-1';

    private const NEW_PASSWORD = 'New-horse-2';

    private const USER_AGENT = 'StuWebStorage-Mfa006/1.0';

    private const OTHER_USER_AGENT = 'StuWebStorage-Mfa006/2.0';

    private const ACCEPT_LANGUAGE = 'fr-FR,fr;q=0.9';

    private const CLIENT_IP = '203.0.113.60';

    /**
     * @brief T1: a checked box during pending MFA does not leave a usable REMEMBERME cookie.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    public function testT1PendingMfaWithRememberMeDoesNotEmitUsableCookie(): void
    {
        $client = static::createClient();
        $user = $this->persistUser(true);
        try {
            $response = $this->submitPassword($client, $user->getEmail(), '1', $this->deviceServer());

            self::assertStringContainsString('/login/totp', (string) $response->headers->get('Location'));
            self::assertFalse($this->hasUsableRememberMeCookie($response));
        } finally {
            $this->deleteUser($user);
        }
    }

    /**
     * @brief T2: pending MFA without the checkbox does not leave a usable cookie.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    public function testT2PendingMfaWithoutRememberMeDoesNotEmitUsableCookie(): void
    {
        $client = static::createClient();
        $user = $this->persistUser(true);
        try {
            $response = $this->submitPassword($client, $user->getEmail(), null, $this->deviceServer());

            self::assertStringContainsString('/login/totp', (string) $response->headers->get('Location'));
            self::assertFalse($this->hasUsableRememberMeCookie($response));
        } finally {
            $this->deleteUser($user);
        }
    }

    /**
     * @brief T3: a user without email MFA receives a cookie that opens /files without the session.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    public function testT3DisabledMfaRememberMeCookieOpensFilesWithoutSession(): void
    {
        $client = static::createClient();
        $user = $this->persistUser(false);
        try {
            $response = $this->submitPassword($client, $user->getEmail(), '1', $this->deviceServer());

            self::assertStringNotContainsString('/login/totp', (string) $response->headers->get('Location'));
            self::assertTrue($this->hasUsableRememberMeCookie($response));

            $rememberMe = $this->captureRememberMe($client);
            $proof = $this->captureRememberProof($client);
            self::assertFalse($this->filesListingIsOpen($this->browserWithRememberMe($rememberMe)));
            self::assertTrue($this->filesListingIsOpen($this->browserWithRememberMe($rememberMe), $proof));
        } finally {
            $this->deleteUser($user);
        }
    }

    /**
     * @brief T4: a trusted device skips the email code and still gets the checkbox cookie.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    public function testT4TrustedDeviceWithRememberMeSetsCookieWithoutEmail(): void
    {
        $client = static::createClient();
        $user = $this->persistUser(true);
        try {
            $this->rememberDevice($user, self::CLIENT_IP, self::USER_AGENT);
            $response = $this->submitPassword($client, $user->getEmail(), '1', $this->deviceServer());

            self::assertStringNotContainsString('/login/totp', (string) $response->headers->get('Location'));
            self::assertTrue($this->hasUsableRememberMeCookie($response));
            self::assertEmailCount(0);
        } finally {
            $this->deleteUser($user);
        }
    }

    /**
     * @brief T5: the REMEMBERME cookie from the password response does not open /files.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    public function testT5PasswordRememberMeCookieAloneDoesNotOpenFiles(): void
    {
        $client = static::createClient();
        $user = $this->persistUser(true);
        try {
            $response = $this->submitPassword($client, $user->getEmail(), '1', $this->deviceServer());
            self::assertStringContainsString('/login/totp', (string) $response->headers->get('Location'));
            self::assertFalse($this->hasUsableRememberMeCookie($response));

            $replay = $this->browserWithRememberMe($this->captureRememberMeIfPresent($client));
            $replay->request('GET', '/files');
            $files = $replay->getResponse();

            self::assertNotSame(Response::HTTP_OK, $files->getStatusCode());
            self::assertStringNotContainsString('files-listing-shell', $files->getContent());
            $location = (string) $files->headers->get('Location');
            self::assertStringContainsString('/login', $location);
            self::assertStringNotContainsString('/login/totp', $location);
        } finally {
            $this->deleteUser($user);
        }
    }

    /**
     * @brief T6: the cookie minted after the email code opens /files once the PHP session is gone.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    public function testT6RememberMeAfterEmailCodeOpensFilesWithoutSession(): void
    {
        $client = static::createClient();
        $user = $this->persistUser(true);
        try {
            $server = $this->deviceServer();
            $this->submitPassword($client, $user->getEmail(), '1', $server);
            $totpResponse = $this->submitEmailCode($client, $server);

            self::assertSame('/', (string) $totpResponse->headers->get('Location'));
            self::assertTrue($this->hasUsableRememberMeCookie($totpResponse));

            $rememberMe = $this->captureRememberMe($client);
            $proof = $this->captureRememberProof($client);
            self::assertFalse($this->filesListingIsOpen($this->browserWithRememberMe($rememberMe)));
            self::assertTrue($this->filesListingIsOpen($this->browserWithRememberMe($rememberMe), $proof));
        } finally {
            $this->deleteUser($user);
        }
    }

    /**
     * @brief T7: a cookie copied before an interrupted MFA login stays valid, and that login does not mint a new one.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    public function testT7PreviousRememberMeCookieSurvivesInterruptedMfaLogin(): void
    {
        $client = static::createClient();
        $user = $this->persistUser(true);
        try {
            $firstServer = $this->deviceServer();
            $this->submitPassword($client, $user->getEmail(), '1', $firstServer);
            $this->submitEmailCode($client, $firstServer);
            $copied = $this->captureRememberMe($client);
            $proof = $this->captureRememberProof($client);

            $client->getCookieJar()->clear();
            $interrupted = $this->submitPassword($client, $user->getEmail(), '1', $this->deviceServer(self::CLIENT_IP, self::OTHER_USER_AGENT));

            self::assertStringContainsString('/login/totp', (string) $interrupted->headers->get('Location'));
            self::assertFalse($this->hasUsableRememberMeCookie($interrupted));
            self::assertNotSame($copied->getValue(), $this->rememberMeResponseValue($interrupted));

            self::assertFalse($this->filesListingIsOpen($this->browserWithRememberMe($copied)));
            self::assertTrue($this->filesListingIsOpen(
                $this->browserWithRememberMe($copied),
                $proof,
            ));
        } finally {
            $this->deleteUser($user);
        }
    }

    /**
     * @brief T8: logout clears the browser REMEMBERME cookie, so the next request without a session is anonymous.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    public function testT8LogoutClearsRememberMeCookie(): void
    {
        $client = static::createClient();
        $user = $this->persistUser(true);
        try {
            $server = $this->deviceServer();
            $this->submitPassword($client, $user->getEmail(), '1', $server);
            $this->submitEmailCode($client, $server);
            $copiedBeforeLogout = $this->captureRememberMe($client);

            $client->request('GET', '/logout');
            $logout = $client->getResponse();

            self::assertTrue($logout->isRedirect());
            self::assertStringNotContainsString('/login/totp', (string) $logout->headers->get('Location'));
            self::assertFalse($this->hasUsableRememberMeCookie($logout));

            $stolen = $this->browserWithRememberMe($copiedBeforeLogout);
            $stolen->request('GET', '/files');
            $stolenFiles = $stolen->getResponse();
            self::assertNotSame(Response::HTTP_OK, $stolenFiles->getStatusCode());
            self::assertStringNotContainsString('files-listing-shell', (string) $stolenFiles->getContent());

            $replay = $this->browserWithRememberMe($this->captureRememberMeIfPresent($client));
            $replay->request('GET', '/files');
            $files = $replay->getResponse();

            self::assertNotSame(Response::HTTP_OK, $files->getStatusCode());
            self::assertStringNotContainsString('files-listing-shell', $files->getContent());
            self::assertStringContainsString('/login', (string) $files->headers->get('Location'));
        } finally {
            $this->deleteUser($user);
        }
    }

    /**
     * @brief T9: changing the password rejects a REMEMBERME cookie signed with the previous hash.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    public function testT9PasswordChangeRejectsPreviousRememberMeCookie(): void
    {
        $client = static::createClient();
        $user = $this->persistUser(true);
        try {
            $server = $this->deviceServer();
            $this->submitPassword($client, $user->getEmail(), '1', $server);
            $this->submitEmailCode($client, $server);
            $copied = $this->captureRememberMe($client);

            $managed = $this->reloadUser($user);
            $identity = sprintf('profile-password-change:%d:%d', (int) $managed->getId(), $managed->getSessionVersion());
            static::getContainer()->get(TotpChallengeService::class)->createLoginChallenge($identity, '654321');
            $error = static::getContainer()->get(ProfileUpdateService::class)->confirmPasswordChange($managed, self::PASSWORD, self::NEW_PASSWORD, '654321');
            self::assertNull($error);

            $replay = $this->browserWithRememberMe($copied);
            $replay->request('GET', '/files');
            $files = $replay->getResponse();

            self::assertNotSame(Response::HTTP_OK, $files->getStatusCode());
            self::assertStringNotContainsString('files-listing-shell', $files->getContent());
        } finally {
            $this->deleteUser($user);
        }
    }

    /**
     * @brief T10: bumpSessionVersion() rejects a REMEMBERME cookie signed with the previous version.
     *
     * signature_properties includes sessionVersion (EPIC-SEC-SESSION). The replay sends only the
     * cookie captured before the bump. The previous PHP session is not reused.
     *
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    public function testRememberMeIsRejectedAfterSessionVersionBump(): void
    {
        $client = static::createClient();
        $user = $this->persistUser(true);
        try {
            $server = $this->deviceServer();
            $this->submitPassword($client, $user->getEmail(), '1', $server);
            $this->submitEmailCode($client, $server);
            $copied = $this->captureRememberMe($client);

            $managed = $this->reloadUser($user);
            $versionBefore = $managed->getSessionVersion();
            $managed->bumpSessionVersion();
            static::getContainer()->get(EntityManagerInterface::class)->flush();

            $replay = $this->browserWithRememberMe($copied);
            $replay->request('GET', '/files');
            $files = $replay->getResponse();

            self::assertNotSame(Response::HTTP_OK, $files->getStatusCode());
            self::assertStringNotContainsString('files-listing-shell', (string) $files->getContent());
            self::assertStringContainsString('/login', (string) $files->headers->get('Location'));
            self::assertSame($versionBefore + 1, $this->reloadUser($user)->getSessionVersion());
        } finally {
            $this->deleteUser($user);
        }
    }

    /**
     * @brief T11: a remember-me series last used beyond its lifetime does not authenticate.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    public function testT11ExpiredRememberMeCookieDoesNotAuthenticate(): void
    {
        $client = static::createClient();
        $user = $this->persistUser(false);
        try {
            $response = $this->submitPassword($client, $user->getEmail(), '1', $this->deviceServer());
            self::assertTrue($this->hasUsableRememberMeCookie($response));
            $captured = $this->captureRememberMe($client);
            $details = RememberMeDetails::fromRawCookie((string) $captured->getValue());
            [$series] = explode(':', $details->getValue(), 2);
            static::getContainer()->get(EntityManagerInterface::class)->getConnection()->executeStatement(
                'UPDATE rememberme_token SET lastUsed = :lastUsed WHERE series = :series',
                [
                    'lastUsed' => (new DateTimeImmutable('-40 days'))->format('Y-m-d H:i:s'),
                    'series' => $series,
                ],
            );

            $replay = $this->browserWithRememberMe($captured);
            $replay->request('GET', '/files');
            $files = $replay->getResponse();

            self::assertNotSame(Response::HTTP_OK, $files->getStatusCode());
            self::assertStringNotContainsString('files-listing-shell', $files->getContent());
        } finally {
            $this->deleteUser($user);
        }
    }

    /**
     * @brief T12: a pending email code blocks protected pages and still shows the code form.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    public function testT12PendingSessionBlocksProtectedPagesAndShowsTotpForm(): void
    {
        $client = static::createClient();
        $user = $this->persistUser(true);
        try {
            $this->submitPassword($client, $user->getEmail(), null, $this->deviceServer());

            foreach (['/files', '/profile', '/'] as $uri) {
                $client->request('GET', $uri);
                $response = $client->getResponse();
                self::assertTrue($response->isRedirect(), $uri);
                self::assertStringContainsString('/login/totp', (string) $response->headers->get('Location'));
                self::assertStringNotContainsString('files-listing-shell', $response->getContent());
            }

            $crawler = $client->request('GET', '/login/totp');
            self::assertSame(Response::HTTP_OK, $client->getResponse()->getStatusCode());
            self::assertGreaterThan(0, $crawler->filterXPath('//input[@name="totp"]')->count());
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
     * @brief Submit the password form and return its response without following the redirect.
     * @param KernelBrowser $client HTTP client.
     * @param string $email Account email.
     * @param string|null $rememberMe Raw `_remember_me` value, or null when the field is omitted.
     * @param array<string, string> $server Device server parameters.
     * @return Response
     * @date 2026-12-07
     * @author Stephane H.
     */
    private function submitPassword(KernelBrowser $client, string $email, ?string $rememberMe, array $server): Response
    {
        $crawler = $client->request('GET', '/login', [], [], $server);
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

        $client->request('POST', '/login/check', $parameters, [], $server);

        return $client->getResponse();
    }

    /**
     * @brief Submit the email code captured on the password request that just finished.
     * @param KernelBrowser $client HTTP client.
     * @param array<string, string> $server Device server parameters.
     * @return Response
     * @date 2026-12-07
     * @author Stephane H.
     */
    private function submitEmailCode(KernelBrowser $client, array $server): Response
    {
        $client->request('POST', '/login/totp', ['totp' => $this->extractTotpCodeFromLastMail()], [], $server);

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
     * @brief Whether GET /files renders the authenticated listing.
     * @param KernelBrowser $client HTTP client.
     * @param string|null $rememberProof Browser proof. Null is a copied cookie with no browser secret.
     * @return bool
     * @date 2026-12-07
     * @author Stephane H.
     */
    private function filesListingIsOpen(KernelBrowser $client, ?string $rememberProof = null): bool
    {
        $server = [];
        if ($rememberProof !== null) {
            $server['HTTP_X_REMEMBER_PROOF'] = $rememberProof;
        }
        $client->request('GET', '/files', [], [], $server);
        $response = $client->getResponse();

        return $response->getStatusCode() === Response::HTTP_OK
            && str_contains($response->getContent(), 'files-listing-shell');
    }

    /**
     * @brief Open a new browser whose only cookie is REMEMBERME, so the previous PHP session cannot leak.
     * @param BrowserCookie|null $cookie Remember-me cookie. Null leaves the browser anonymous.
     * @return KernelBrowser
     * @date 2026-12-07
     * @author Stephane H.
     */
    private function browserWithRememberMe(?BrowserCookie $cookie): KernelBrowser
    {
        static::ensureKernelShutdown();
        $client = static::createClient();
        if ($cookie instanceof BrowserCookie) {
            $client->getCookieJar()->set($cookie);
        }

        return $client;
    }

    /**
     * @brief Copy REMEMBERME when the jar still holds a non-expired value.
     * @param KernelBrowser $client HTTP client.
     * @return BrowserCookie|null
     * @date 2026-12-07
     * @author Stephane H.
     */
    private function captureRememberMeIfPresent(KernelBrowser $client): ?BrowserCookie
    {
        $cookie = $client->getCookieJar()->get('REMEMBERME');
        if (!$cookie instanceof BrowserCookie || $cookie->getValue() === '') {
            return null;
        }

        return new BrowserCookie(
            $cookie->getName(),
            $cookie->getValue(),
            $cookie->getExpiresTime(),
            $cookie->getPath(),
            $cookie->getDomain(),
            $cookie->isSecure(),
            $cookie->isHttpOnly(),
            false,
            $cookie->getSameSite(),
        );
    }

    /**
     * @brief Proof stored for the browser that just received REMEMBERME.
     * @param KernelBrowser $client HTTP client that completed login.
     * @return string
     * @date 2026-12-10
     * @author Stephane H.
     */
    private function captureRememberProof(KernelBrowser $client): string
    {
        $proof = $client->getRequest()->getSession()->get('auth.remember_proof');
        self::assertIsString($proof);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $proof);

        return $proof;
    }

    /**
     * @brief Copy the REMEMBERME cookie with the domain and path the client actually stored.
     * @param KernelBrowser $client HTTP client.
     * @return BrowserCookie
     * @date 2026-12-07
     * @author Stephane H.
     */
    private function captureRememberMe(KernelBrowser $client): BrowserCookie
    {
        $cookie = $client->getCookieJar()->get('REMEMBERME');
        self::assertInstanceOf(BrowserCookie::class, $cookie);
        self::assertNotSame('', $cookie->getValue());

        return new BrowserCookie(
            $cookie->getName(),
            $cookie->getValue(),
            $cookie->getExpiresTime(),
            $cookie->getPath(),
            $cookie->getDomain(),
            $cookie->isSecure(),
            $cookie->isHttpOnly(),
            false,
            $cookie->getSameSite(),
        );
    }

    /**
     * @brief Usable REMEMBERME payload on this response, or null when the response only clears it.
     * @param Response $response HTTP response.
     * @return string|null
     * @date 2026-12-07
     * @author Stephane H.
     */
    private function rememberMeResponseValue(Response $response): ?string
    {
        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getName() === 'REMEMBERME' && $this->isUsableRememberMeCookie($cookie)) {
                return $cookie->getValue();
            }
        }

        return null;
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
        return $this->rememberMeResponseValue($response) !== null;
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
     * @brief Insert one trusted-device row using the same fingerprint formula as TrustedDeviceService.
     * @param User $user Account.
     * @param string $ip Client IP.
     * @param string $userAgent User-Agent header.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    private function rememberDevice(User $user, string $ip, string $userAgent): void
    {
        $fingerprint = hash('sha256', implode('|', [$userAgent, self::ACCEPT_LANGUAGE, $ip]));
        $device = new TrustedDevice(
            (int) $user->getId(),
            $fingerprint,
            (new DateTimeImmutable())->add(new DateInterval('P6M')),
        );
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($device);
        $entityManager->flush();
    }

    /**
     * @brief Reload the account after the kernel has rebooted.
     * @param User $user Account created for this test.
     * @return User
     * @date 2026-12-07
     * @author Stephane H.
     */
    private function reloadUser(User $user): User
    {
        $managed = static::getContainer()->get(EntityManagerInterface::class)->find(User::class, $user->getId());
        self::assertInstanceOf(User::class, $managed);

        return $managed;
    }

    /**
     * @brief Persist a throwaway account that can open /files when the login is complete.
     * @param bool $totpEnabled Whether email MFA is required.
     * @return User
     * @date 2026-12-07
     * @author Stephane H.
     */
    private function persistUser(bool $totpEnabled): User
    {
        $user = (new User())
            ->setEmail('sec-mfa-006-'.bin2hex(random_bytes(4)).'@example.test')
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
        $entityManager->createQuery('DELETE FROM '.TrustedDevice::class.' d WHERE d.userId = :userId')
            ->setParameter('userId', (int) $user->getId())
            ->execute();
        $entityManager->createQuery('DELETE FROM '.LoginTotpChallenge::class.' c WHERE c.identity LIKE :prefix OR c.identity = :email')
            ->setParameter('prefix', 'profile-password-change:'.(int) $user->getId().':%')
            ->setParameter('email', strtolower($user->getEmail()))
            ->execute();
        $managed = $entityManager->find(User::class, $user->getId());
        if ($managed instanceof User) {
            $entityManager->remove($managed);
            $entityManager->flush();
        }
    }
}
