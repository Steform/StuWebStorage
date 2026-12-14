<?php

namespace App\EventSubscriber;

use App\Entity\User;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Security\Http\Authenticator\RememberMeAuthenticator;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

/**
 * @brief Store the account security version when a remember-me cookie opens a new session.
 */
class RememberMeSessionVersionSubscriber implements EventSubscriberInterface
{
    /**
     * @brief Run after SessionStrategyListener (priority 0) so the migrated session keeps the attribute.
     */
    public const LOGIN_SUCCESS_PRIORITY = -8;

    /**
     * @brief Write auth.session_version after a remember-me authentication succeeds.
     * @param LoginSuccessEvent $event Successful authentication event.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    public function onLoginSuccess(LoginSuccessEvent $event): void
    {
        if (!$event->getAuthenticator() instanceof RememberMeAuthenticator) {
            return;
        }

        $user = $event->getUser();
        if (!$user instanceof User) {
            return;
        }

        $request = $event->getRequest();
        if (!$request->hasSession()) {
            return;
        }

        $pendingUserId = (int) $request->getSession()->get('auth.totp_pending_user_id', 0);
        if ($pendingUserId > 0 && $pendingUserId === (int) $user->getId()) {
            return;
        }

        $request->getSession()->set('auth.session_version', $user->getSessionVersion());
    }

    /**
     * @brief Return subscribed events map.
     * @return array<string, array{string, int}>
     * @date 2026-12-07
     * @author Stephane H.
     */
    public static function getSubscribedEvents(): array
    {
        return [
            LoginSuccessEvent::class => ['onLoginSuccess', self::LOGIN_SUCCESS_PRIORITY],
        ];
    }
}
