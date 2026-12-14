<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controller;

use App\Controller\SecurityUiController;
use App\Entity\User;
use App\Service\Auth\LoginAttemptBudget;
use App\Service\Auth\TotpChallengeService;
use App\Service\Auth\TrustedDeviceService;
use App\Service\Notification\TotpEmailNotificationService;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\RememberMe\RememberMeHandlerInterface;

/**
 * @brief POST /login/totp uses the login-code budget and keeps the invalid-code redirect.
 * @date 2026-12-09
 * @author Stephane H.
 */
final class LoginTotpSubmitCapTest extends TestCase
{
    /**
     * @brief The sixth code for one email, and the thirty-first from one IP, redirect as a wrong code.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function testEmailAndIpCapsUseTheInvalidCodeRedirect(): void
    {
        $totp = $this->createMock(TotpChallengeService::class);
        $totp->expects(self::exactly(5))->method('validateLoginChallenge')->willReturn(false);
        $controller = $this->controller($this->budget(5, 30), $totp, $this->user(1, 'ada@example.com'));
        for ($attempt = 1; $attempt <= 6; ++$attempt) {
            $response = $controller->loginTotpSubmit($this->request(1, '192.0.2.8'));
            self::assertSame('/login/totp?error=auth.totp.invalid', $response->headers->get('Location'));
        }

        $calls = 0;
        $totpIp = $this->createMock(TotpChallengeService::class);
        $totpIp->expects(self::exactly(30))->method('validateLoginChallenge')->willReturn(false);
        $current = $this->user(1, 'user1@example.com');
        $security = $this->createMock(Security::class);
        $security->method('getUser')->willReturnCallback(static function () use (&$current): User {
            return $current;
        });
        $ipController = $this->controller($this->budget(5, 30), $totpIp, $current, $security);
        for ($attempt = 1; $attempt <= 31; ++$attempt) {
            $current = $this->user($attempt, 'user'.$attempt.'@example.com');
            $response = $ipController->loginTotpSubmit($this->request($attempt, '192.0.2.9'));
            self::assertSame('/login/totp?error=auth.totp.invalid', $response->headers->get('Location'));
            ++$calls;
        }
        self::assertSame(31, $calls);
    }

    /**
     * @brief A resend inside the cooldown keeps its own response and does not spend a login-code token.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function testResendDoesNotSpendTheLoginCodeBudget(): void
    {
        $totp = $this->createMock(TotpChallengeService::class);
        $totp->method('resendLoginChallenge')->willThrowException(new RuntimeException('auth.totp.challenge.cooldown'));
        $totp->method('getRetryAfterSeconds')->willReturn(60);
        $totp->expects(self::once())->method('validateLoginChallenge')->willReturn(false);
        $csrf = $this->createMock(CsrfTokenManagerInterface::class);
        $csrf->method('isTokenValid')->willReturn(true);
        $controller = $this->controller($this->budget(1, 30), $totp, $this->user(4, 'ada@example.com'), null, $csrf);

        $resend = Request::create('/login/totp/resend', 'POST', ['_csrf_token' => 'ok']);
        $resend->setSession(new Session(new MockArraySessionStorage()));
        $resend->getSession()->set('auth.totp_pending_user_id', 4);
        $response = $controller->loginTotpResend($resend);
        self::assertSame(429, $response->getStatusCode());
        $payload = json_decode((string) $response->getContent(), true);
        self::assertSame('auth.totp.challenge.cooldown', $payload['message'] ?? null);

        $submit = $controller->loginTotpSubmit($this->request(4, '192.0.2.11'));
        self::assertSame('/login/totp?error=auth.totp.invalid', $submit->headers->get('Location'));
    }

    /**
     * @brief Build the controller with an in-memory budget.
     * @param LoginAttemptBudget $budget Attempt budget.
     * @param TotpChallengeService $totp Challenge service.
     * @param User $user Pending user.
     * @param Security|null $security Security helper.
     * @param CsrfTokenManagerInterface|null $csrf CSRF manager.
     * @return SecurityUiController
     * @date 2026-12-09
     * @author Stephane H.
     */
    private function controller(
        LoginAttemptBudget $budget,
        TotpChallengeService $totp,
        User $user,
        ?Security $security = null,
        ?CsrfTokenManagerInterface $csrf = null,
    ): SecurityUiController {
        if (!$security instanceof Security) {
            $security = $this->createMock(Security::class);
            $security->method('getUser')->willReturn($user);
        }

        return new SecurityUiController(
            $security,
            $totp,
            $this->createMock(TotpEmailNotificationService::class),
            $this->createMock(TrustedDeviceService::class),
            $csrf ?? $this->createMock(CsrfTokenManagerInterface::class),
            $this->createMock(RememberMeHandlerInterface::class),
            $budget,
        );
    }

    /**
     * @brief Build a pending user.
     * @param int $id User id.
     * @param string $email Email.
     * @return User
     * @date 2026-12-09
     * @author Stephane H.
     */
    private function user(int $id, string $email): User
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn($id);
        $user->method('getEmail')->willReturn($email);

        return $user;
    }

    /**
     * @brief Build a code POST.
     * @param int $userId Pending user id.
     * @param string $ip Client IP.
     * @return Request
     * @date 2026-12-09
     * @author Stephane H.
     */
    private function request(int $userId, string $ip): Request
    {
        $request = Request::create('/login/totp', 'POST', ['totp' => '000000']);
        $request->setSession(new Session(new MockArraySessionStorage()));
        $request->getSession()->set('auth.totp_pending_user_id', $userId);
        $request->server->set('REMOTE_ADDR', $ip);

        return $request;
    }

    /**
     * @brief Build a budget at the epic limits, or a tighter email limit for the resend test.
     * @param int $emailLimit Email cap.
     * @param int $ipLimit IP cap.
     * @return LoginAttemptBudget
     * @date 2026-12-09
     * @author Stephane H.
     */
    private function budget(int $emailLimit, int $ipLimit): LoginAttemptBudget
    {
        $storage = new InMemoryStorage();
        $factory = static function (string $id, int $limit) use ($storage): RateLimiterFactory {
            return new RateLimiterFactory([
                'id' => $id,
                'policy' => 'fixed_window',
                'limit' => $limit,
                'interval' => '15 minutes',
            ], $storage);
        };

        return new LoginAttemptBudget(
            $factory('login_password_email', 5),
            $factory('login_password_ip', 30),
            $factory('login_totp_email', $emailLimit),
            $factory('login_totp_ip', $ipLimit),
        );
    }
}
