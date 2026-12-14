<?php

namespace App\EventSubscriber;

use App\Entity\User;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\RememberMeBadge;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Symfony\Component\Security\Http\RememberMe\RememberMeHandlerInterface;

/**
 * @brief Suppress remember-me cookie creation while email MFA is still pending.
 */
class PendingMfaRememberMeSubscriber implements EventSubscriberInterface
{
    /**
     * @brief Run after CheckRememberMeConditionsListener (-32) and before RememberMeListener (-64).
     */
    public const LOGIN_SUCCESS_PRIORITY = -48;

    /**
     * @brief Run after RememberMeListener (-64), so a cookie written there is replaced by a clearing cookie.
     */
    public const CLEAR_REMEMBER_ME_PRIORITY = -80;

    /**
     * @brief Build the subscriber.
     * @param RememberMeHandlerInterface $rememberMeHandler Firewall remember-me handler.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    public function __construct(private readonly RememberMeHandlerInterface $rememberMeHandler)
    {
    }

    /**
     * @brief Disable the remember-me badge when this login still waits for the email code.
     * @param LoginSuccessEvent $event Successful authentication event.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    public function onLoginSuccess(LoginSuccessEvent $event): void
    {
        if (!$this->pendingUserMatches($event)) {
            return;
        }

        $passport = $event->getPassport();
        if (!$passport->hasBadge(RememberMeBadge::class)) {
            return;
        }

        $badge = $passport->getBadge(RememberMeBadge::class);
        if (!$badge instanceof RememberMeBadge) {
            return;
        }

        $badge->disable();
    }

    /**
     * @brief Replace any remember-me cookie queued for this response while email MFA is still pending.
     * @param LoginSuccessEvent $event Successful authentication event.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    public function onLoginSuccessClearRememberMe(LoginSuccessEvent $event): void
    {
        if (!$this->pendingUserMatches($event)) {
            return;
        }

        $this->rememberMeHandler->clearRememberMeCookie();
    }

    /**
     * @brief Whether the session waits for the email code of the user who just authenticated.
     * @param LoginSuccessEvent $event Successful authentication event.
     * @return bool
     * @date 2026-12-07
     * @author Stephane H.
     */
    private function pendingUserMatches(LoginSuccessEvent $event): bool
    {
        $request = $event->getRequest();
        if (!$request->hasSession()) {
            return false;
        }

        $pendingUserId = (int) $request->getSession()->get('auth.totp_pending_user_id', 0);
        if ($pendingUserId <= 0) {
            return false;
        }

        $user = $event->getUser();

        return $user instanceof User && (int) $user->getId() === $pendingUserId;
    }

    /**
     * @brief Return subscribed events map.
     * @return array<string, list<array{0: string, 1: int}>>
     * @date 2026-12-07
     * @author Stephane H.
     */
    public static function getSubscribedEvents(): array
    {
        return [
            LoginSuccessEvent::class => [
                ['onLoginSuccess', self::LOGIN_SUCCESS_PRIORITY],
                ['onLoginSuccessClearRememberMe', self::CLEAR_REMEMBER_ME_PRIORITY],
            ],
        ];
    }
}
