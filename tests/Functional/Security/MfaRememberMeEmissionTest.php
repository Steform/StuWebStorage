<?php

declare(strict_types=1);

namespace App\Tests\Functional\Security;

use App\Entity\LoginTotpChallenge;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * @brief HTTP contract: password success must not mint a usable REMEMBERME cookie while email MFA is pending.
 * @date 2026-12-07
 * @author Stephane H.
 */
final class MfaRememberMeEmissionTest extends WebTestCase
{
    private const PASSWORD = 'Correct-horse-1';

    /**
     * @brief MFA login with the remember-me box checked does not emit a usable cookie.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    public function testMfaLoginWithRememberMeDoesNotEmitUsableCookie(): void
    {
        $client = static::createClient();
        $user = $this->persistUser(true);
        try {
            $response = $this->submitLogin($client, $user->getEmail(), true);

            self::assertTrue($response->isRedirect());
            self::assertStringContainsString('/login/totp', (string) $response->headers->get('Location'));
            self::assertSame((int) $user->getId(), (int) $client->getRequest()->getSession()->get('auth.totp_pending_user_id'));
            self::assertFalse($this->hasUsableRememberMeCookie($response));
        } finally {
            $this->deleteUser($user);
        }
    }

    /**
     * @brief MFA login without the remember-me box does not emit a usable cookie.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    public function testMfaLoginWithoutRememberMeDoesNotEmitUsableCookie(): void
    {
        $client = static::createClient();
        $user = $this->persistUser(true);
        try {
            $response = $this->submitLogin($client, $user->getEmail(), false);

            self::assertTrue($response->isRedirect());
            self::assertStringContainsString('/login/totp', (string) $response->headers->get('Location'));
            self::assertFalse($this->hasUsableRememberMeCookie($response));
        } finally {
            $this->deleteUser($user);
        }
    }

    /**
     * @brief A user without MFA still receives a usable remember-me cookie.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    public function testLoginWithoutMfaStillEmitsRememberMeCookie(): void
    {
        $client = static::createClient();
        $user = $this->persistUser(false);
        try {
            $response = $this->submitLogin($client, $user->getEmail(), true);

            self::assertTrue($response->isRedirect());
            self::assertStringNotContainsString('/login/totp', (string) $response->headers->get('Location'));
            self::assertNull($client->getRequest()->getSession()->get('auth.totp_pending_user_id'));
            self::assertTrue($this->hasUsableRememberMeCookie($response));
        } finally {
            $this->deleteUser($user);
        }
    }

    /**
     * @brief Submit the login form and return the authenticator response without following it.
     * @param KernelBrowser $client HTTP client.
     * @param string $email Account email.
     * @param bool $rememberMe Whether the remember-me box is checked.
     * @return Response
     * @date 2026-12-07
     * @author Stephane H.
     */
    private function submitLogin(KernelBrowser $client, string $email, bool $rememberMe): Response
    {
        $crawler = $client->request('GET', '/login');
        $csrf = $crawler->filterXPath('//input[@name="_csrf_token"]')->attr('value');
        self::assertNotNull($csrf);

        $parameters = [
            'email' => $email,
            'password' => self::PASSWORD,
            '_csrf_token' => $csrf,
        ];
        if ($rememberMe) {
            $parameters['_remember_me'] = '1';
        }

        $client->request('POST', '/login/check', $parameters);

        return $client->getResponse();
    }

    /**
     * @brief Whether the response carries a remember-me cookie a later request could consume.
     * @param Response $response Login response.
     * @return bool
     * @date 2026-12-07
     * @author Stephane H.
     */
    private function hasUsableRememberMeCookie(Response $response): bool
    {
        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getName() !== 'REMEMBERME') {
                continue;
            }
            if (!$this->isUsableRememberMeCookie($cookie)) {
                continue;
            }

            return true;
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
     * @brief Persist a throwaway account with a known password.
     * @param bool $totpEnabled Whether email MFA is required.
     * @return User
     * @date 2026-12-07
     * @author Stephane H.
     */
    private function persistUser(bool $totpEnabled): User
    {
        $user = (new User())
            ->setEmail('sec-mfa-001-'.bin2hex(random_bytes(4)).'@example.test')
            ->setPseudonym('sec-mfa')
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
     * @brief Remove the throwaway account and its email challenges.
     * @param User $user Account created for this test.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    private function deleteUser(User $user): void
    {
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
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
