<?php

declare(strict_types=1);

namespace App\Tests\Unit\EventSubscriber;

use App\Entity\User;
use App\EventSubscriber\PendingMfaRememberMeSubscriber;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Authenticator\AuthenticatorInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\RememberMeBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\PasswordCredentials;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Symfony\Component\Security\Http\RememberMe\RememberMeDetails;
use Symfony\Component\Security\Http\RememberMe\RememberMeHandlerInterface;
use Symfony\Component\Security\Http\RememberMe\ResponseListener;

/**
 * @brief Unit coverage for remember-me suppression during pending email MFA.
 * @date 2026-12-07
 * @author Stephane H.
 */
final class PendingMfaRememberMeSubscriberTest extends TestCase
{
    /**
     * @brief Pending MFA for the authenticated user disables an enabled badge.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    public function testPendingMfaDisablesRememberMeBadge(): void
    {
        $user = $this->userWithId(7);
        $badge = (new RememberMeBadge())->enable();
        $event = $this->loginSuccessEvent($user, $badge, 7);

        $this->subscriber()->onLoginSuccess($event);

        self::assertFalse($badge->isEnabled());
    }

    /**
     * @brief No pending flag leaves the badge enabled.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    public function testMissingPendingFlagKeepsRememberMeEnabled(): void
    {
        $user = $this->userWithId(7);
        $badge = (new RememberMeBadge())->enable();
        $event = $this->loginSuccessEvent($user, $badge, 0);

        $this->subscriber()->onLoginSuccess($event);

        self::assertTrue($badge->isEnabled());
    }

    /**
     * @brief A pending id for another account does not disable the badge.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    public function testMismatchedPendingUserKeepsRememberMeEnabled(): void
    {
        $user = $this->userWithId(7);
        $badge = (new RememberMeBadge())->enable();
        $event = $this->loginSuccessEvent($user, $badge, 9);

        $this->subscriber()->onLoginSuccess($event);

        self::assertTrue($badge->isEnabled());
    }

    /**
     * @brief A passport without RememberMeBadge is ignored by the disable step and still cleared later.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    public function testPassportWithoutRememberMeBadgeDoesNotThrow(): void
    {
        $user = $this->userWithId(7);
        $passport = new SelfValidatingPassport(new UserBadge($user->getUserIdentifier(), static fn (): User => $user));
        $event = new LoginSuccessEvent(
            $this->createStub(AuthenticatorInterface::class),
            $passport,
            new UsernamePasswordToken($user, 'main', $user->getRoles()),
            $this->requestWithPendingUser(7),
            null,
            'main',
        );
        $handler = new RecordingRememberMeHandler();

        $this->subscriber($handler)->onLoginSuccess($event);

        self::assertFalse($passport->hasBadge(RememberMeBadge::class));
        self::assertSame(0, $handler->clears);
    }

    /**
     * @brief Disable runs at -48 and the clearing cookie runs at -80. Login failure is untouched.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    public function testPrioritySitsBetweenSymfonyRememberMeListeners(): void
    {
        $subscribed = PendingMfaRememberMeSubscriber::getSubscribedEvents();

        self::assertSame(
            [
                ['onLoginSuccess', -48],
                ['onLoginSuccessClearRememberMe', -80],
            ],
            $subscribed[LoginSuccessEvent::class],
        );
        self::assertArrayNotHasKey(LoginFailureEvent::class, $subscribed);
    }

    /**
     * @brief A cookie written after the badge is re-enabled is still replaced by a clearing cookie.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    public function testClearOverridesCookieWhenBadgeIsReenabledBeforeSymfonyListener(): void
    {
        $user = $this->userWithId(7);
        $badge = (new RememberMeBadge())->enable();
        $event = $this->loginSuccessEvent($user, $badge, 7);
        $event->getRequest()->getSession()->set('session_marker', 'kept');
        $handler = new RecordingRememberMeHandler($event->getRequest());
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber($this->subscriber($handler));
        $dispatcher->addListener(LoginSuccessEvent::class, function (LoginSuccessEvent $success) use ($handler): void {
            $reenabled = $success->getPassport()->getBadge(RememberMeBadge::class);
            self::assertInstanceOf(RememberMeBadge::class, $reenabled);
            $reenabled->enable();
            $handler->createRememberMeCookie($success->getUser());
        }, -60);

        $dispatcher->dispatch($event);

        self::assertTrue($badge->isEnabled());
        self::assertSame(1, $handler->creates);
        self::assertSame(1, $handler->clears);
        $cookie = $event->getRequest()->attributes->get(ResponseListener::COOKIE_ATTR_NAME);
        self::assertInstanceOf(Cookie::class, $cookie);
        self::assertNull($cookie->getValue());
        self::assertLessThan(time(), $cookie->getExpiresTime());
        self::assertSame('kept', $event->getRequest()->getSession()->get('session_marker'));
        self::assertSame(7, (int) $event->getRequest()->getSession()->get('auth.totp_pending_user_id'));
    }

    /**
     * @brief A completed login without a pending MFA flag does not clear the remember-me cookie.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    public function testClearIsSkippedWhenMfaIsNotPending(): void
    {
        $user = $this->userWithId(7);
        $badge = (new RememberMeBadge())->enable();
        $event = $this->loginSuccessEvent($user, $badge, 0);
        $handler = new RecordingRememberMeHandler($event->getRequest());
        $handler->createRememberMeCookie($user);

        $this->subscriber($handler)->onLoginSuccessClearRememberMe($event);

        self::assertSame(1, $handler->creates);
        self::assertSame(0, $handler->clears);
        $cookie = $event->getRequest()->attributes->get(ResponseListener::COOKIE_ATTR_NAME);
        self::assertInstanceOf(Cookie::class, $cookie);
        self::assertSame('signed-value', $cookie->getValue());
    }

    /**
     * @brief Build a login success event with a remember-me badge.
     * @param User $user Authenticated user.
     * @param RememberMeBadge $badge Remember-me badge.
     * @param int $pendingUserId Session pending user id. Zero means absent.
     * @return LoginSuccessEvent
     * @date 2026-12-07
     * @author Stephane H.
     */
    private function loginSuccessEvent(User $user, RememberMeBadge $badge, int $pendingUserId): LoginSuccessEvent
    {
        $passport = new Passport(
            new UserBadge($user->getUserIdentifier(), static fn (): User => $user),
            new PasswordCredentials('secret'),
            [$badge],
        );

        return new LoginSuccessEvent(
            $this->createStub(AuthenticatorInterface::class),
            $passport,
            new UsernamePasswordToken($user, 'main', $user->getRoles()),
            $this->requestWithPendingUser($pendingUserId),
            null,
            'main',
        );
    }

    /**
     * @brief Request whose session may carry the pending MFA user id.
     * @param int $pendingUserId Pending user id. Zero omits the attribute.
     * @return Request
     * @date 2026-12-07
     * @author Stephane H.
     */
    private function requestWithPendingUser(int $pendingUserId): Request
    {
        $request = Request::create('/login/check', 'POST');
        $session = new Session(new MockArraySessionStorage());
        $request->setSession($session);
        if ($pendingUserId > 0) {
            $session->set('auth.totp_pending_user_id', $pendingUserId);
        }

        return $request;
    }

    /**
     * @brief User entity with a fixed identifier.
     * @param int $id User id.
     * @return User
     * @date 2026-12-07
     * @author Stephane H.
     */
    private function userWithId(int $id): User
    {
        $user = (new User())
            ->setEmail('mfa-'.$id.'@example.test')
            ->setPseudonym('mfa')
            ->setPassword('hash');
        $idProperty = new \ReflectionProperty(User::class, 'id');
        $idProperty->setValue($user, $id);

        return $user;
    }

    /**
     * @brief Subscriber wired to a remember-me handler double.
     * @param RememberMeHandlerInterface|null $handler Handler double. A stub is used when omitted.
     * @return PendingMfaRememberMeSubscriber
     * @date 2026-12-07
     * @author Stephane H.
     */
    private function subscriber(?RememberMeHandlerInterface $handler = null): PendingMfaRememberMeSubscriber
    {
        return new PendingMfaRememberMeSubscriber($handler ?? $this->createStub(RememberMeHandlerInterface::class));
    }
}

/**
 * @brief Records remember-me cookie writes on the login request.
 */
final class RecordingRememberMeHandler implements RememberMeHandlerInterface
{
    public int $creates = 0;

    public int $clears = 0;

    /**
     * @brief Build the handler double.
     * @param Request|null $request Login request that receives the cookie attribute.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    public function __construct(private readonly ?Request $request = null)
    {
    }

    /**
     * @brief Queue a usable remember-me cookie.
     * @param UserInterface $user Authenticated user.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    public function createRememberMeCookie(UserInterface $user): void
    {
        ++$this->creates;
        $this->request?->attributes->set(
            ResponseListener::COOKIE_ATTR_NAME,
            new Cookie('REMEMBERME', 'signed-value', time() + 3600),
        );
    }

    /**
     * @brief Remember-me consumption is not part of this double.
     * @param RememberMeDetails $rememberMeDetails Cookie details.
     * @return UserInterface
     * @date 2026-12-07
     * @author Stephane H.
     */
    public function consumeRememberMeCookie(RememberMeDetails $rememberMeDetails): UserInterface
    {
        throw new \BadMethodCallException('Not used.');
    }

    /**
     * @brief Queue a clearing remember-me cookie.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    public function clearRememberMeCookie(): void
    {
        ++$this->clears;
        $this->request?->attributes->set(
            ResponseListener::COOKIE_ATTR_NAME,
            new Cookie('REMEMBERME', null, 1),
        );
    }
}
