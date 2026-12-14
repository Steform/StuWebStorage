<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use Doctrine\DBAL\Connection;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\RememberMe\RememberMeDetails;

/**
 * @brief A copied REMEMBERME cookie cannot authenticate without the browser-held proof.
 * @date 2026-12-10
 * @author Stephane H.
 */
final class RememberMeBrowserProofSubscriber implements EventSubscriberInterface
{
    public const PROOF_HEADER = 'X-Remember-Proof';

    public const SESSION_KEY = 'auth.remember_proof';

    public const CLEAR_COOKIE = 'RMCLEAR';

    /**
     * @brief Wire the connection that stores rememberme_token.proof_hash.
     * @param Connection $connection Doctrine DBAL connection.
     * @return void
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * @brief Register login, request and response listeners.
     * @return array<string, array{0: string, 1: int}|string>
     * @date 2026-12-10
     * @author Stephane H.
     */
    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => ['requireProof', 16],
            KernelEvents::RESPONSE => [
                ['issueProof', -8],
                ['markLogout', -10],
            ],
        ];
    }

    /**
     * @brief Store a one-time browser proof for the remember-me cookie written on this response.
     * @param ResponseEvent $event Kernel response event.
     * @return void
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function issueProof(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $raw = $this->usableRememberMeValue($event->getResponse());
        if ($raw === null) {
            return;
        }
        try {
            $details = RememberMeDetails::fromRawCookie($raw);
        } catch (AuthenticationException) {
            return;
        }
        $series = $this->seriesFromDetails($details);
        if ($series === '') {
            return;
        }
        $proof = bin2hex(random_bytes(32));
        $updated = $this->connection->executeStatement(
            'UPDATE rememberme_token SET proof_hash = :proofHash WHERE series = :series',
            [
                'proofHash' => hash('sha256', $proof),
                'series' => $series,
            ],
        );
        if ($updated !== 1 || !$event->getRequest()->hasSession()) {
            return;
        }
        $event->getRequest()->getSession()->set(self::SESSION_KEY, $proof);
    }

    /**
     * @brief Drop REMEMBERME from the request unless the browser proof matches the series.
     * @param RequestEvent $event Kernel request event.
     * @return void
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function requireProof(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $request = $event->getRequest();
        if ($request->getPathInfo() === '/logout') {
            return;
        }
        $raw = $request->cookies->get('REMEMBERME');
        if (!is_string($raw) || $raw === '') {
            return;
        }
        if (!$this->proofMatches($raw, (string) $request->headers->get(self::PROOF_HEADER, ''))) {
            $request->cookies->remove('REMEMBERME');
        }
    }

    /**
     * @brief Ask the next page to forget the browser proof after logout.
     * @param ResponseEvent $event Kernel response event.
     * @return void
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function markLogout(ResponseEvent $event): void
    {
        if (!$event->isMainRequest() || $event->getRequest()->getPathInfo() !== '/logout') {
            return;
        }
        $event->getResponse()->headers->setCookie(new Cookie(
            self::CLEAR_COOKIE,
            '1',
            time() + 120,
            '/',
            null,
            $event->getRequest()->isSecure(),
            false,
            false,
            Cookie::SAMESITE_LAX,
        ));
    }

    /**
     * @brief Whether the presented proof is the one stored for this cookie series.
     * @param string $rawCookie Raw REMEMBERME value.
     * @param string $presentedProof Proof from the X-Remember-Proof header.
     * @return bool
     * @date 2026-12-10
     * @author Stephane H.
     */
    private function proofMatches(string $rawCookie, string $presentedProof): bool
    {
        if (strlen($presentedProof) !== 64 || !ctype_xdigit($presentedProof)) {
            return false;
        }
        try {
            $details = RememberMeDetails::fromRawCookie($rawCookie);
        } catch (AuthenticationException) {
            return false;
        }
        $series = $this->seriesFromDetails($details);
        if ($series === '') {
            return false;
        }
        $stored = $this->connection->fetchOne(
            'SELECT proof_hash FROM rememberme_token WHERE series = :series',
            ['series' => $series],
        );
        if (!is_string($stored) || strlen($stored) !== 64) {
            return false;
        }

        return hash_equals($stored, hash('sha256', $presentedProof));
    }

    /**
     * @brief First field of a persistent remember-me value, which is the series.
     * @param RememberMeDetails $details Parsed cookie.
     * @return string
     * @date 2026-12-10
     * @author Stephane H.
     */
    private function seriesFromDetails(RememberMeDetails $details): string
    {
        $value = $details->getValue();
        if (!str_contains($value, ':')) {
            return '';
        }

        return explode(':', $value, 2)[0];
    }

    /**
     * @brief REMEMBERME value on this response, when it is still usable.
     * @param \Symfony\Component\HttpFoundation\Response $response HTTP response.
     * @return string|null
     * @date 2026-12-10
     * @author Stephane H.
     */
    private function usableRememberMeValue(\Symfony\Component\HttpFoundation\Response $response): ?string
    {
        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getName() !== 'REMEMBERME') {
                continue;
            }
            $value = $cookie->getValue();
            if (!is_string($value) || $value === '') {
                return null;
            }
            $expires = $cookie->getExpiresTime();
            if ($expires !== 0 && $expires <= time()) {
                return null;
            }

            return $value;
        }

        return null;
    }
}
