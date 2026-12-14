<?php

declare(strict_types=1);

namespace App\Tests\Functional\Security;

use App\Entity\LoginTotpChallenge;
use App\Entity\PasswordResetRequest;
use App\Entity\TrustedDevice;
use App\Entity\User;
use App\Entity\UserInvitationToken;
use App\Service\Auth\TotpChallengeService;
use App\Service\Auth\UserInvitationService;
use App\Service\Auth\UserPasswordResetService;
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
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

/**
 * @brief Server-side revocation of sessions and remember-me cookies after a password change.
 * @date 2026-12-07
 * @author Stephane H.
 */
final class PasswordChangeSessionRevocationTest extends WebTestCase
{
    use MailerAssertionsTrait;

    private const PASSWORD = 'Correct-horse-1';

    private const NEW_PASSWORD = 'New-horse-2';

    private const USER_AGENT = 'StuWebStorage-SessionRevocation/1.0';

    private const ACCEPT_LANGUAGE = 'en-US,en;q=0.9';

    private const CLIENT_IP = '203.0.113.80';

    /**
     * @brief S1: a session opened before the password change cannot open a protected page afterwards.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    public function testOldSessionIsRejectedAfterPasswordChange(): void
    {
        $client = static::createClient();
        $user = $this->persistUser(true, 's1');
        try {
            $this->loginWithEmailCode($client, $user, '1');
            $changedSession = $this->captureSessionCookie($client);

            static::ensureKernelShutdown();
            $otherBrowser = static::createClient();
            $this->loginWithEmailCode($otherBrowser, $user, null, $this->deviceServer('203.0.113.82'));
            $otherSession = $this->captureSessionCookie($otherBrowser);
            $managed = $this->reloadUser($otherBrowser, $user);
            $identity = sprintf('profile-password-change:%d:%d', (int) $managed->getId(), $managed->getSessionVersion());
            $otherBrowser->getContainer()->get(TotpChallengeService::class)->createLoginChallenge($identity, '654321');
            $error = $otherBrowser->getContainer()->get(ProfileUpdateService::class)->confirmPasswordChange($managed, self::PASSWORD, self::NEW_PASSWORD, '654321');
            self::assertNull($error);

            $this->assertProtectedAccessDenied($this->browserWithCookie($changedSession));
            $this->assertProtectedAccessDenied($this->browserWithCookie($otherSession));
        } finally {
            $this->deleteUser($user);
        }
    }

    /**
     * @brief The browser that changed the password is sent to login, and that response clears REMEMBERME.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    public function testPasswordChangeLogsOutCurrentSessionAndClearsRememberMe(): void
    {
        $client = static::createClient();
        $user = $this->persistUser(true, 's4flow');
        try {
            $this->loginWithEmailCode($client, $user, '1');
            $response = $this->changePasswordOn($client, $user, '654321');

            self::assertTrue($response->isRedirect());
            $location = (string) $response->headers->get('Location');
            self::assertStringContainsString('/login', $location);
            self::assertStringNotContainsString(self::NEW_PASSWORD, $location);
            self::assertTrue($this->hasClearingRememberMeCookie($response));

            $client->followRedirect();
            self::assertStringContainsString('Your password was changed. Sign in again.', (string) $client->getResponse()->getContent());
            $this->assertProtectedAccessDenied($client);
        } finally {
            $this->deleteUser($user);
        }
    }

    /**
     * @brief S2: a remember-me cookie captured before the password change is rejected on replay.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    public function testOldRememberMeIsRejectedAfterPasswordChangeFromAnotherClient(): void
    {
        $client = static::createClient();
        $user = $this->persistUser(true, 's2');
        try {
            $this->loginWithEmailCode($client, $user, '1');
            $copied = $this->captureRememberMe($client);

            static::ensureKernelShutdown();
            $other = static::createClient();
            $managed = $this->reloadUser($other, $user);
            $identity = sprintf('profile-password-change:%d:%d', (int) $managed->getId(), $managed->getSessionVersion());
            $other->getContainer()->get(TotpChallengeService::class)->createLoginChallenge($identity, '654321');
            $error = $other->getContainer()->get(ProfileUpdateService::class)->confirmPasswordChange($managed, self::PASSWORD, self::NEW_PASSWORD, '654321');
            self::assertNull($error);

            $this->assertProtectedAccessDenied($this->browserWithCookie($copied));
        } finally {
            $this->deleteUser($user);
        }
    }

    /**
     * @brief S3: reset by token rejects the previous session and a copied remember-me cookie.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    public function testPasswordResetRejectsOldSessionAndRememberMe(): void
    {
        $client = static::createClient();
        $user = $this->persistUser(true, 's3');
        try {
            $this->loginWithEmailCode($client, $user, '1');
            $oldSession = $this->captureSessionCookie($client);
            $copied = $this->captureRememberMe($client);
            $plainToken = $this->storeResetToken($user);

            static::ensureKernelShutdown();
            $reset = static::createClient();
            $reset->request('GET', '/password/reset/'.$plainToken.'?lang=en');
            $csrf = $reset->getCrawler()->filterXPath('//input[@name="_csrf_token"]')->attr('value');
            self::assertNotNull($csrf);
            $reset->request('POST', '/password/reset/'.$plainToken, [
                '_csrf_token' => $csrf,
                'password' => self::NEW_PASSWORD,
                'lang' => 'en',
            ]);
            $response = $reset->getResponse();
            $location = (string) $response->headers->get('Location');
            self::assertStringContainsString('/login', $location);
            self::assertStringNotContainsString(self::NEW_PASSWORD, $location);
            self::assertStringNotContainsString($plainToken, $location);

            $this->assertProtectedAccessDenied($this->browserWithCookie($oldSession));
            $replay = $this->browserWithCookie($copied);
            $this->assertProtectedAccessDenied($replay);
            self::assertSame(2, $this->reloadUser($replay, $user)->getSessionVersion());
        } finally {
            $this->deleteUser($user);
        }
    }

    /**
     * @brief S4: an authenticated session without auth.session_version is rejected.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    public function testMissingSessionVersionIsRejected(): void
    {
        $client = static::createClient();
        $user = $this->persistUser(false, 's4');
        try {
            $client->loginUser($user, 'main');
            $session = $client->getSession();
            self::assertNotNull($session);
            $session->set('_security_main', serialize(new PostAuthenticationToken($user, 'main', $user->getRoles())));
            $session->remove('auth.session_version');
            $session->save();

            $client->request('GET', '/files');
            $response = $client->getResponse();

            self::assertNotSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
            $this->assertProtectedAccessDenied($client);
        } finally {
            $this->deleteUser($user);
        }
    }

    /**
     * @brief S5: a session whose version is older than the account is rejected.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    public function testStaleSessionVersionIsRejected(): void
    {
        $client = static::createClient();
        $user = $this->persistUser(false, 's5');
        try {
            $client->loginUser($user, 'main');
            $session = $client->getSession();
            self::assertNotNull($session);
            $session->set('auth.session_version', $user->getSessionVersion() - 1);
            $session->save();

            $this->assertProtectedAccessDenied($client);
        } finally {
            $this->deleteUser($user);
        }
    }

    /**
     * @brief S6: a session at the current version still opens a protected page.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    public function testCurrentSessionVersionIsAllowed(): void
    {
        $client = static::createClient();
        $user = $this->persistUser(false, 's6');
        try {
            $client->loginUser($user, 'main');
            $session = $client->getSession();
            self::assertNotNull($session);
            $session->set('auth.session_version', $user->getSessionVersion());
            $session->save();

            self::assertTrue($this->filesListingIsOpen($client));
        } finally {
            $this->deleteUser($user);
        }
    }

    /**
     * @brief S7 and S8: the new password works, and email MFA is required again before a remember-me cookie.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    public function testNewLoginUsesNewPasswordAndStillRequiresEmailCode(): void
    {
        $client = static::createClient();
        $user = $this->persistUser(true, 's7');
        try {
            $this->loginWithEmailCode($client, $user, '1');
            $this->changePasswordOn($client, $user, '654321');

            static::ensureKernelShutdown();
            $again = static::createClient();
            $server = $this->deviceServer();
            $passwordResponse = $this->submitPassword($again, $this->reloadUser($again, $user)->getEmail(), self::NEW_PASSWORD, '1', $server);

            self::assertStringContainsString('/login/totp', (string) $passwordResponse->headers->get('Location'));
            self::assertFalse($this->hasUsableRememberMeCookie($passwordResponse));

            $again->request('POST', '/login/totp', ['totp' => $this->extractTotpCodeFromLastMail()], [], $server);
            self::assertTrue($this->hasUsableRememberMeCookie($again->getResponse()));
            self::assertTrue($this->filesListingIsOpen($again));
        } finally {
            $this->deleteUser($user);
        }
    }

    /**
     * @brief S9: a rejected password change keeps the version and the current session.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    public function testFailedPasswordChangeDoesNotRevoke(): void
    {
        $client = static::createClient();
        $user = $this->persistUser(true, 's9');
        try {
            $this->loginWithEmailCode($client, $user, null);
            $versionBefore = $this->reloadUser($client, $user)->getSessionVersion();
            $managed = $this->reloadUser($client, $user);
            $identity = sprintf('profile-password-change:%d:%d', (int) $managed->getId(), $managed->getSessionVersion());
            $client->getContainer()->get(TotpChallengeService::class)->createLoginChallenge($identity, '654321');
            $client->request('POST', '/profile/password/confirm', [
                'current_password' => self::PASSWORD,
                'new_password' => self::NEW_PASSWORD,
                'password_totp_code' => '000000',
            ]);

            self::assertStringContainsString('/profile', (string) $client->getResponse()->headers->get('Location'));
            self::assertSame($versionBefore, $this->reloadUser($client, $user)->getSessionVersion());
            self::assertTrue($this->filesListingIsOpen($client));
        } finally {
            $this->deleteUser($user);
        }
    }

    /**
     * @brief S9: an expired reset token does not change the version.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    public function testExpiredResetDoesNotBumpVersion(): void
    {
        $client = static::createClient();
        $user = $this->persistUser(false, 's9b');
        try {
            $plainToken = bin2hex(random_bytes(16));
            $expired = new PasswordResetRequest(
                (int) $user->getId(),
                hash('sha256', $plainToken),
                (new DateTimeImmutable())->sub(new DateInterval('PT1H')),
                'en'
            );
            $entityManager = $client->getContainer()->get(EntityManagerInterface::class);
            $entityManager->persist($expired);
            $entityManager->flush();
            $versionBefore = $user->getSessionVersion();

            $result = $client->getContainer()->get(UserPasswordResetService::class)->completePasswordReset($plainToken, self::NEW_PASSWORD);

            self::assertNull($result);
            self::assertSame($versionBefore, $this->reloadUser($client, $user)->getSessionVersion());
        } finally {
            $this->deleteUser($user);
        }
    }

    /**
     * @brief S10: changing account A leaves account B's session and remember-me cookie usable.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    public function testPasswordChangeDoesNotAffectAnotherAccount(): void
    {
        $clientA = static::createClient();
        $userA = $this->persistUser(false, 's10a');
        $userB = $this->persistUser(false, 's10b');
        try {
            $this->submitPassword($clientA, $userA->getEmail(), self::PASSWORD, '1', $this->deviceServer());

            static::ensureKernelShutdown();
            $sessionB = static::createClient();
            $this->submitPassword($sessionB, $userB->getEmail(), self::PASSWORD, '1', $this->deviceServer('203.0.113.81'));
            $cookieB = $this->captureRememberMe($sessionB);
            $sessionCookieB = $this->captureSessionCookie($sessionB);
            $managedA = $this->reloadUser($sessionB, $userA);
            $managedA->replacePasswordHash(
                $sessionB->getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($managedA, self::NEW_PASSWORD)
            );
            $sessionB->getContainer()->get(EntityManagerInterface::class)->flush();

            $proofB = $sessionB->getRequest()->getSession()->get('auth.remember_proof');
            self::assertIsString($proofB);
            self::assertTrue($this->filesListingIsOpen($this->browserWithCookie($sessionCookieB)));
            self::assertFalse($this->filesListingIsOpen($this->browserWithCookie($cookieB)));
            self::assertTrue($this->filesListingIsOpen($this->browserWithCookie($cookieB, $proofB)));
        } finally {
            $this->deleteUser($userA);
            $this->deleteUser($userB);
        }
    }

    /**
     * @brief S12: a still-valid remember-me cookie opens a session that stores the current version.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    public function testValidRememberMeStoresCurrentSessionVersion(): void
    {
        $client = static::createClient();
        $user = $this->persistUser(true, 's12');
        try {
            $this->loginWithEmailCode($client, $user, '1');
            $copied = $this->captureRememberMe($client);
            $proof = $client->getRequest()->getSession()->get('auth.remember_proof');
            self::assertIsString($proof);
            $replay = $this->browserWithCookie($copied, $proof);

            self::assertTrue($this->filesListingIsOpen($replay));
            $session = $replay->getRequest()->getSession();
            self::assertSame($user->getSessionVersion(), $session->get('auth.session_version'));
        } finally {
            $this->deleteUser($user);
        }
    }

    /**
     * @brief S13: activation bumps the version once; creating the invitation does not.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    public function testInvitationCreationDoesNotBumpAndActivationDoes(): void
    {
        $client = static::createClient();
        $inviter = $this->persistUser(false, 's13-inviter');
        try {
            $invitedEmail = 'sec-session-s13-'.bin2hex(random_bytes(4)).'@example.test';
            $created = $client->getContainer()->get(UserInvitationService::class)->inviteUser(
                $invitedEmail,
                'invited',
                (int) $inviter->getId(),
                'en'
            );
            $invited = $client->getContainer()->get(EntityManagerInterface::class)->find(User::class, $created['userId']);
            self::assertInstanceOf(User::class, $invited);
            self::assertSame(1, $invited->getSessionVersion());

            $plainToken = $this->plainTokenFromUrl($created['activationUrl']);
            $activated = $client->getContainer()->get(UserInvitationService::class)->activateInvitation($plainToken, self::NEW_PASSWORD);

            self::assertSame('en', $activated);
            self::assertSame(2, $this->reloadUser($client, $invited)->getSessionVersion());
            $this->deleteUser($invited);
        } finally {
            $this->deleteUser($inviter);
        }
    }

    /**
     * @brief Open a protected page after a full login, including the email code when MFA is enabled.
     * @param KernelBrowser $client HTTP client.
     * @param User $user Account.
     * @param string|null $rememberMe Remember-me field, or null when omitted.
     * @param array<string, string>|null $server Device server parameters.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    private function loginWithEmailCode(KernelBrowser $client, User $user, ?string $rememberMe, ?array $server = null): void
    {
        $server ??= $this->deviceServer();
        $this->submitPassword($client, $user->getEmail(), self::PASSWORD, $rememberMe, $server);
        $this->submitEmailCode($client, $server);
    }

    /**
     * @brief Post the profile password form after seeding the one-time code.
     * @param KernelBrowser $client Authenticated HTTP client.
     * @param User $user Account.
     * @param string $code One-time code.
     * @return Response
     * @date 2026-12-07
     * @author Stephane H.
     */
    private function changePasswordOn(KernelBrowser $client, User $user, string $code): Response
    {
        $managed = $this->reloadUser($client, $user);
        $identity = sprintf('profile-password-change:%d:%d', (int) $managed->getId(), $managed->getSessionVersion());
        $client->getContainer()->get(TotpChallengeService::class)->createLoginChallenge($identity, $code);
        $client->request('POST', '/profile/password/confirm', [
            'current_password' => self::PASSWORD,
            'new_password' => self::NEW_PASSWORD,
            'password_totp_code' => $code,
        ]);

        return $client->getResponse();
    }

    /**
     * @brief Persist one active reset token and return its plain value.
     * @param User $user Account.
     * @return string
     * @date 2026-12-07
     * @author Stephane H.
     */
    private function storeResetToken(User $user): string
    {
        $plainToken = bin2hex(random_bytes(16));
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist(new PasswordResetRequest(
            (int) $user->getId(),
            hash('sha256', $plainToken),
            (new DateTimeImmutable())->add(new DateInterval('PT1H')),
            'en'
        ));
        $entityManager->flush();

        return $plainToken;
    }

    /**
     * @brief Device headers shared by login and trusted-device checks.
     * @param string $ip Client IP.
     * @return array<string, string>
     * @date 2026-12-07
     * @author Stephane H.
     */
    private function deviceServer(string $ip = self::CLIENT_IP): array
    {
        return [
            'HTTP_USER_AGENT' => self::USER_AGENT,
            'HTTP_ACCEPT_LANGUAGE' => self::ACCEPT_LANGUAGE,
            'REMOTE_ADDR' => $ip,
        ];
    }

    /**
     * @brief Submit the password form.
     * @param KernelBrowser $client HTTP client.
     * @param string $email Account email.
     * @param string $password Account password.
     * @param string|null $rememberMe Remember-me field, or null when omitted.
     * @param array<string, string> $server Device server parameters.
     * @return Response
     * @date 2026-12-07
     * @author Stephane H.
     */
    private function submitPassword(KernelBrowser $client, string $email, string $password, ?string $rememberMe, array $server): Response
    {
        $crawler = $client->request('GET', '/login', [], [], $server);
        $csrf = $crawler->filterXPath('//input[@name="_csrf_token"]')->attr('value');
        self::assertNotNull($csrf);
        $parameters = [
            'email' => $email,
            'password' => $password,
            '_csrf_token' => $csrf,
        ];
        if ($rememberMe !== null) {
            $parameters['_remember_me'] = $rememberMe;
        }
        $client->request('POST', '/login/check', $parameters, [], $server);

        return $client->getResponse();
    }

    /**
     * @brief Submit the email code captured on the previous login request.
     * @param KernelBrowser $client HTTP client.
     * @param array<string, string> $server Device server parameters.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    private function submitEmailCode(KernelBrowser $client, array $server): void
    {
        $client->request('POST', '/login/totp', ['totp' => $this->extractTotpCodeFromLastMail()], [], $server);
    }

    /**
     * @brief Read the plaintext email code from the last message.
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
     * @return bool
     * @date 2026-12-07
     * @author Stephane H.
     */
    private function filesListingIsOpen(KernelBrowser $client): bool
    {
        $client->request('GET', '/files');
        $response = $client->getResponse();

        return $response->getStatusCode() === Response::HTTP_OK
            && str_contains((string) $response->getContent(), 'files-listing-shell');
    }

    /**
     * @brief Assert a protected page is not rendered.
     * @param KernelBrowser $client HTTP client.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    private function assertProtectedAccessDenied(KernelBrowser $client): void
    {
        $client->request('GET', '/files');
        $response = $client->getResponse();
        self::assertNotSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
        self::assertNotSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringNotContainsString('files-listing-shell', (string) $response->getContent());
        self::assertStringContainsString('/login', (string) $response->headers->get('Location'));
    }

    /**
     * @brief Copy the PHP session cookie.
     * @param KernelBrowser $client HTTP client.
     * @return BrowserCookie
     * @date 2026-12-07
     * @author Stephane H.
     */
    private function captureSessionCookie(KernelBrowser $client): BrowserCookie
    {
        $name = $client->getContainer()->get('session.factory')->createSession()->getName();

        return $this->copyCookie($client, $name);
    }

    /**
     * @brief Copy the REMEMBERME cookie.
     * @param KernelBrowser $client HTTP client.
     * @return BrowserCookie
     * @date 2026-12-07
     * @author Stephane H.
     */
    private function captureRememberMe(KernelBrowser $client): BrowserCookie
    {
        return $this->copyCookie($client, 'REMEMBERME');
    }

    /**
     * @brief Copy one cookie out of the jar.
     * @param KernelBrowser $client HTTP client.
     * @param string $name Cookie name.
     * @return BrowserCookie
     * @date 2026-12-07
     * @author Stephane H.
     */
    private function copyCookie(KernelBrowser $client, string $name): BrowserCookie
    {
        $cookie = $client->getCookieJar()->get($name);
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
     * @brief Open a browser that sends only the copied cookie.
     * @param BrowserCookie $cookie Session or remember-me cookie.
     * @param string|null $rememberProof Browser proof required to consume REMEMBERME.
     * @return KernelBrowser
     * @date 2026-12-07
     * @author Stephane H.
     */
    private function browserWithCookie(BrowserCookie $cookie, ?string $rememberProof = null): KernelBrowser
    {
        static::ensureKernelShutdown();
        $client = static::createClient();
        $client->getCookieJar()->set($cookie);
        $server = [];
        if ($rememberProof !== null) {
            $server['HTTP_X_REMEMBER_PROOF'] = $rememberProof;
        }
        $client->request('GET', '/files', [], [], $server);

        return $client;
    }

    /**
     * @brief Whether the response carries a REMEMBERME cookie a later request could consume.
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
     * @brief Whether the response expires REMEMBERME.
     * @param Response $response HTTP response.
     * @return bool
     * @date 2026-12-07
     * @author Stephane H.
     */
    private function hasClearingRememberMeCookie(Response $response): bool
    {
        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getName() !== 'REMEMBERME') {
                continue;
            }
            $value = $cookie->getValue();
            if ($value === null || $value === '' || ($cookie->getExpiresTime() !== 0 && $cookie->getExpiresTime() <= time())) {
                return true;
            }
        }

        return false;
    }

    /**
     * @brief A usable cookie has a value and has not expired.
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
     * @brief Read the plain token stored in an absolute activation URL.
     * @param string $url Activation URL.
     * @return string
     * @date 2026-12-07
     * @author Stephane H.
     */
    private function plainTokenFromUrl(string $url): string
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        $token = basename($path);
        self::assertNotSame('', $token);

        return $token;
    }

    /**
     * @brief Reload the account from the client's entity manager.
     * @param KernelBrowser $client HTTP client.
     * @param User $user Account.
     * @return User
     * @date 2026-12-07
     * @author Stephane H.
     */
    private function reloadUser(KernelBrowser $client, User $user): User
    {
        $managed = $client->getContainer()->get(EntityManagerInterface::class)->find(User::class, $user->getId());
        self::assertInstanceOf(User::class, $managed);

        return $managed;
    }

    /**
     * @brief Persist a throwaway account.
     * @param bool $totpEnabled Whether email MFA is required.
     * @param string $label Email label.
     * @return User
     * @date 2026-12-07
     * @author Stephane H.
     */
    private function persistUser(bool $totpEnabled, string $label): User
    {
        $user = (new User())
            ->setEmail('sec-session-'.$label.'-'.bin2hex(random_bytes(4)).'@example.test')
            ->setPseudonym('sec-session')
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
     * @brief Remove the throwaway account and the rows that point at it.
     * @param User $user Account.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    private function deleteUser(User $user): void
    {
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $userId = (int) $user->getId();
        $entityManager->createQuery('DELETE FROM '.TrustedDevice::class.' d WHERE d.userId = :userId')
            ->setParameter('userId', $userId)
            ->execute();
        $entityManager->createQuery('DELETE FROM '.LoginTotpChallenge::class.' c WHERE c.identity LIKE :prefix OR c.identity = :email')
            ->setParameter('prefix', 'profile-password-change:'.$userId.':%')
            ->setParameter('email', strtolower($user->getEmail()))
            ->execute();
        $entityManager->createQuery('DELETE FROM '.PasswordResetRequest::class.' r WHERE r.userId = :userId')
            ->setParameter('userId', $userId)
            ->execute();
        $entityManager->createQuery('DELETE FROM '.UserInvitationToken::class.' i WHERE i.userId = :userId')
            ->setParameter('userId', $userId)
            ->execute();
        $managed = $entityManager->find(User::class, $userId);
        if ($managed instanceof User) {
            $entityManager->remove($managed);
            $entityManager->flush();
        }
    }
}
