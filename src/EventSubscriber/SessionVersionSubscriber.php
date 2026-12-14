<?php

namespace App\EventSubscriber;

use App\Entity\User;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Class SessionVersionSubscriber.
 */
class SessionVersionSubscriber implements EventSubscriberInterface
{
    /**
     * @brief Build session version subscriber.
     * @param Security $security Security helper.
     * @return void
     * @date 2026-04-23
     * @author Stephane H.
     */
    public function __construct(private readonly Security $security)
    {
    }

    /**
     * @brief Force re-authentication when the session version is missing or stale.
     * A session that still waits for the email code has no version yet and is left to the MFA guard.
     * @param RequestEvent $event Kernel request event.
     * @return void
     * @date 2026-04-23
     * @author Stephane H.
     */
    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        if (!$request->hasSession()) {
            return;
        }

        $user = $this->security->getUser();
        if (!$user instanceof User) {
            return;
        }

        $pendingUserId = (int) $request->getSession()->get('auth.totp_pending_user_id', 0);
        if ($pendingUserId > 0 && $pendingUserId === (int) $user->getId()) {
            return;
        }

        if ($this->sessionVersionMatches($request, $user)) {
            return;
        }

        $this->security->logout(false);
        $event->setResponse(new RedirectResponse('/login'));
    }

    /**
     * @brief Whether the session carries exactly the account's current security version.
     * @param Request $request Current HTTP request.
     * @param User $user Authenticated account.
     * @return bool
     * @date 2026-12-07
     * @author Stephane H.
     */
    private function sessionVersionMatches(Request $request, User $user): bool
    {
        $session = $request->getSession();
        if (!$session->has('auth.session_version')) {
            return false;
        }

        $parsed = $this->parseSessionVersion($session->get('auth.session_version'));

        return $parsed !== null && $parsed === $user->getSessionVersion();
    }

    /**
     * @brief Read a canonical non-negative integer from the session attribute.
     * @param mixed $raw Stored session value.
     * @return int|null
     * @date 2026-12-07
     * @author Stephane H.
     */
    private function parseSessionVersion(mixed $raw): ?int
    {
        if (is_int($raw)) {
            return $raw >= 0 ? $raw : null;
        }

        if (!is_string($raw) || preg_match('/^(0|[1-9][0-9]*)$/', $raw) !== 1) {
            return null;
        }

        return (int) $raw;
    }

    /**
     * @brief Return subscribed events map.
     * @param void No input parameter.
     * @return array<string, string>
     * @date 2026-04-23
     * @author Stephane H.
     */
    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => 'onKernelRequest',
        ];
    }
}
