<?php

declare(strict_types=1);

namespace App\Tests\Unit\Security;

use App\Controller\SecurityUiController;
use App\Repository\UserRepository;
use App\Security\LoginFormAuthenticator;
use App\Repository\SiteAccessGateSettingsRepository;
use App\Service\Auth\LoginAttemptBudget;
use App\Service\Auth\TrustedDeviceService;
use App\Service\Site\SiteAccessGateService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;

/**
 * @brief Password attempts stop at five per email and thirty per IP, with the usual login redirect.
 * @date 2026-12-09
 * @author Stephane H.
 */
final class LoginPasswordAttemptCapTest extends TestCase
{
    /**
     * @brief The sixth try for one email is refused before a user lookup, and another email from another IP still passes.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function testSixthEmailAttemptRedirectsLikeABadPassword(): void
    {
        $users = $this->createMock(UserRepository::class);
        $users->expects(self::never())->method('findOneBy');
        $authenticator = $this->authenticator($this->budget(5, 30), $users);

        for ($attempt = 1; $attempt <= 5; ++$attempt) {
            $passport = $authenticator->authenticate($this->loginRequest('Ada@Example.com', '10.0.0.1'));
            self::assertInstanceOf(Passport::class, $passport);
        }

        $blocked = $this->loginRequest('ada@example.com', '10.0.0.1');
        try {
            $authenticator->authenticate($blocked);
            self::fail('The sixth attempt must not build a passport.');
        } catch (BadCredentialsException $exception) {
            self::assertSame('Invalid credentials.', $exception->getMessageKey());
        }

        $response = $authenticator->onAuthenticationFailure($blocked, new BadCredentialsException('Invalid credentials.'));
        self::assertSame('/login', $response->headers->get('Location'));

        $other = $this->authenticator($this->budget(5, 30), $users);
        for ($attempt = 1; $attempt <= 5; ++$attempt) {
            $other->authenticate($this->loginRequest('ada@example.com', '10.0.0.1'));
        }
        $passport = $other->authenticate($this->loginRequest('other@example.com', '10.0.0.2'));
        self::assertInstanceOf(Passport::class, $passport);
    }

    /**
     * @brief The thirty-first try from one IP is refused even when the email changes.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function testThirtyFirstIpAttemptIsRefused(): void
    {
        $authenticator = $this->authenticator($this->budget(5, 30), $this->createMock(UserRepository::class));
        for ($attempt = 1; $attempt <= 30; ++$attempt) {
            $authenticator->authenticate($this->loginRequest('user'.$attempt.'@example.com', '192.0.2.10'));
        }

        $this->expectException(BadCredentialsException::class);
        $authenticator->authenticate($this->loginRequest('fresh@example.com', '192.0.2.10'));
    }

    /**
     * @brief Blank emails share the key "empty" and do not exhaust a real address.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function testEmptyEmailUsesItsOwnBucket(): void
    {
        $authenticator = $this->authenticator($this->budget(5, 30), $this->createMock(UserRepository::class));
        for ($attempt = 1; $attempt <= 5; ++$attempt) {
            try {
                $authenticator->authenticate($this->loginRequest('   ', '192.0.2.20'));
                self::fail('An empty email is not a passport.');
            } catch (BadCredentialsException $exception) {
                self::assertSame('Empty user identifier.', $exception->getMessage());
            }
        }

        try {
            $authenticator->authenticate($this->loginRequest('', '192.0.2.20'));
            self::fail('The sixth empty email must be refused by the limiter.');
        } catch (BadCredentialsException $exception) {
            self::assertSame('Bad credentials.', $exception->getMessage());
        }

        $passport = $authenticator->authenticate($this->loginRequest('kept@example.com', '192.0.2.21'));
        self::assertInstanceOf(Passport::class, $passport);
    }

    /**
     * @brief GET /login/check is not an attempt, so the following POST still has a full budget.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function testGetLoginCheckDoesNotConsume(): void
    {
        $authenticator = $this->authenticator($this->budget(5, 30), $this->createMock(UserRepository::class));
        $get = Request::create('/login/check', 'GET');
        self::assertFalse($authenticator->supports($get));

        $passport = $authenticator->authenticate($this->loginRequest('ada@example.com', '192.0.2.30'));
        self::assertInstanceOf(Passport::class, $passport);
    }

    /**
     * @brief A refused email bucket does not consume the IP bucket. A fixed window accepts again after its interval.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function testRefusedEmailDoesNotConsumeIpAndWindowRearms(): void
    {
        $storage = new InMemoryStorage();
        $budget = new LoginAttemptBudget(
            $this->factory('login_password_email', 1, '1 second', $storage),
            $this->factory('login_password_ip', 2, '1 second', $storage),
            $this->factory('login_totp_email', 5, '15 minutes', new InMemoryStorage()),
            $this->factory('login_totp_ip', 30, '15 minutes', new InMemoryStorage()),
        );

        self::assertTrue($budget->acceptPasswordAttempt('ada@example.com', '192.0.2.40'));
        self::assertFalse($budget->acceptPasswordAttempt('ada@example.com', '192.0.2.40'));
        self::assertTrue($budget->acceptPasswordAttempt('other@example.com', '192.0.2.40'));

        $rearm = new LoginAttemptBudget(
            $this->factory('login_password_email', 1, '1 second', new InMemoryStorage()),
            $this->factory('login_password_ip', 30, '15 minutes', new InMemoryStorage()),
            $this->factory('login_totp_email', 5, '15 minutes', new InMemoryStorage()),
            $this->factory('login_totp_ip', 30, '15 minutes', new InMemoryStorage()),
        );
        self::assertTrue($rearm->acceptPasswordAttempt('ada@example.com', '192.0.2.41'));
        self::assertFalse($rearm->acceptPasswordAttempt('ada@example.com', '192.0.2.41'));
        sleep(2);
        self::assertTrue($rearm->acceptPasswordAttempt('ada@example.com', '192.0.2.41'));
    }

    /**
     * @brief Build an authenticator around a budget.
     * @param LoginAttemptBudget $budget Attempt budget.
     * @param UserRepository $users User repository.
     * @return LoginFormAuthenticator
     * @date 2026-12-09
     * @author Stephane H.
     */
    private function authenticator(LoginAttemptBudget $budget, UserRepository $users): LoginFormAuthenticator
    {
        $urls = $this->createMock(UrlGeneratorInterface::class);
        $urls->method('generate')->willReturn('/login/check');

        return new LoginFormAuthenticator(
            $urls,
            $this->createMock(TrustedDeviceService::class),
            $this->createMock(SecurityUiController::class),
            $users,
            new SiteAccessGateService(
                $this->createMock(SiteAccessGateSettingsRepository::class),
                $this->createMock(EntityManagerInterface::class),
                1,
            ),
            $budget,
        );
    }

    /**
     * @brief Build the four production-sized limiters on one storage.
     * @param int $emailLimit Email cap.
     * @param int $ipLimit IP cap.
     * @return LoginAttemptBudget
     * @date 2026-12-09
     * @author Stephane H.
     */
    private function budget(int $emailLimit, int $ipLimit): LoginAttemptBudget
    {
        $storage = new InMemoryStorage();

        return new LoginAttemptBudget(
            $this->factory('login_password_email', $emailLimit, '15 minutes', $storage),
            $this->factory('login_password_ip', $ipLimit, '15 minutes', $storage),
            $this->factory('login_totp_email', $emailLimit, '15 minutes', $storage),
            $this->factory('login_totp_ip', $ipLimit, '15 minutes', $storage),
        );
    }

    /**
     * @brief Build one fixed-window factory.
     * @param string $id Limiter id.
     * @param int $limit Hit limit.
     * @param string $interval Window interval.
     * @param InMemoryStorage $storage Shared storage.
     * @return RateLimiterFactory
     * @date 2026-12-09
     * @author Stephane H.
     */
    private function factory(string $id, int $limit, string $interval, InMemoryStorage $storage): RateLimiterFactory
    {
        return new RateLimiterFactory([
            'id' => $id,
            'policy' => 'fixed_window',
            'limit' => $limit,
            'interval' => $interval,
        ], $storage);
    }

    /**
     * @brief Build a POST /login/check request.
     * @param string $email Submitted email.
     * @param string $ip Client IP.
     * @return Request
     * @date 2026-12-09
     * @author Stephane H.
     */
    private function loginRequest(string $email, string $ip): Request
    {
        $request = Request::create('/login/check', 'POST', [
            'email' => $email,
            'password' => 'secret',
        ]);
        $request->setSession(new Session(new MockArraySessionStorage()));
        $request->server->set('REMOTE_ADDR', $ip);

        return $request;
    }
}
