<?php

declare(strict_types=1);

namespace App\Tests\EventSubscriber;

use App\Entity\User;
use Symfony\Bundle\FrameworkBundle\Test\TestBrowserToken;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * @brief Give loginUser() sessions the version a real login would have written.
 *
 * KernelBrowser::loginUser() stores a TestBrowserToken and does not pass through
 * LoginFormAuthenticator::onAuthenticationSuccess(). Production sessions without
 * auth.session_version stay rejected.
 */
final class TestBrowserSessionVersionSubscriber implements EventSubscriberInterface
{
    /**
     * @brief Build the test-only subscriber.
     * @param TokenStorageInterface $tokenStorage Security token storage.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    public function __construct(private readonly TokenStorageInterface $tokenStorage)
    {
    }

    /**
     * @brief Stamp the current account version onto a test-browser session that has none.
     * @param RequestEvent $event Kernel request event.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $token = $this->tokenStorage->getToken();
        if (!$token instanceof TestBrowserToken) {
            return;
        }

        $user = $token->getUser();
        if (!$user instanceof User) {
            return;
        }

        $request = $event->getRequest();
        if (!$request->hasSession() || $request->getSession()->has('auth.session_version')) {
            return;
        }

        $request->getSession()->set('auth.session_version', $user->getSessionVersion());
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
            KernelEvents::REQUEST => ['onKernelRequest', 1],
        ];
    }
}
