<?php

namespace App\Service\Auth;

use App\Entity\PasswordResetRequest;
use App\Entity\User;
use App\Entity\UserInvitationToken;
use App\Repository\PasswordResetRequestRepository;
use App\Repository\UserInvitationTokenRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\RememberMe\RememberMeDetails;
use Symfony\Component\Security\Http\RememberMe\RememberMeHandlerInterface;

/**
 * @brief End the session that changed a password and send that browser back to the login page.
 */
class PasswordChangeReauthenticationService
{
    private const REMEMBER_ME_COOKIE = 'REMEMBERME';

    private const RELOGIN_FLASH = 'auth.password_changed_relogin';

    /**
     * @brief Build the reauthentication redirect.
     * @param Security $security Security helper.
     * @param RememberMeHandlerInterface $rememberMeHandler Firewall remember-me handler.
     * @param UrlGeneratorInterface $urlGenerator Router URL generator.
     * @param EntityManagerInterface $entityManager Doctrine entity manager.
     * @param PasswordResetRequestRepository $passwordResetRequestRepository Password reset repository.
     * @param UserInvitationTokenRepository $invitationTokenRepository Invitation token repository.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    public function __construct(
        private readonly Security $security,
        private readonly RememberMeHandlerInterface $rememberMeHandler,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly EntityManagerInterface $entityManager,
        private readonly PasswordResetRequestRepository $passwordResetRequestRepository,
        private readonly UserInvitationTokenRepository $invitationTokenRepository,
    ) {
    }

    /**
     * @brief Log the current account out after a profile password change and redirect to login.
     * @param Request $request Current HTTP request.
     * @param User $changedUser Account whose password was replaced.
     * @param string|null $locale Login page locale.
     * @return RedirectResponse
     * @date 2026-12-07
     * @author Stephane H.
     */
    public function redirectToLogin(Request $request, User $changedUser, ?string $locale = null): RedirectResponse
    {
        $this->clearRememberMeIfOwnedBy($request, $changedUser);
        $authenticated = $this->security->getUser();
        if ($authenticated instanceof User && $this->sameAccount($authenticated, $changedUser)) {
            $this->security->logout(false);
        }

        $this->addReloginFlash($request);

        $parameters = [];
        if (is_string($locale) && $locale !== '') {
            $parameters['lang'] = $locale;
        }

        return new RedirectResponse($this->urlGenerator->generate('app_login', $parameters));
    }

    /**
     * @brief Redirect after a reset token has already consumed the password change.
     * @param Request $request Current HTTP request.
     * @param string $plainToken Plain reset token from the request path.
     * @param string $locale Login page locale.
     * @return RedirectResponse
     * @date 2026-12-07
     * @author Stephane H.
     */
    public function redirectAfterResetToken(Request $request, string $plainToken, string $locale): RedirectResponse
    {
        $user = $this->findUserByResetToken($plainToken);
        if (!$user instanceof User) {
            return $this->redirectAnonymous($request, $locale);
        }

        return $this->redirectToLogin($request, $user, $locale);
    }

    /**
     * @brief Redirect after an invitation token has already consumed the password change.
     * @param Request $request Current HTTP request.
     * @param string $plainToken Plain invitation token from the request path.
     * @param string $locale Login page locale.
     * @return RedirectResponse
     * @date 2026-12-07
     * @author Stephane H.
     */
    public function redirectAfterInvitationToken(Request $request, string $plainToken, string $locale): RedirectResponse
    {
        $user = $this->findUserByInvitationToken($plainToken);
        if (!$user instanceof User) {
            return $this->redirectAnonymous($request, $locale);
        }

        return $this->redirectToLogin($request, $user, $locale);
    }

    /**
     * @brief Load the account stored on a reset request, including a request that was just consumed.
     * @param string $plainToken Plain reset token.
     * @return User|null
     * @date 2026-12-07
     * @author Stephane H.
     */
    private function findUserByResetToken(string $plainToken): ?User
    {
        $stored = $this->passwordResetRequestRepository->findByTokenHash(hash('sha256', trim($plainToken)));
        if (!$stored instanceof PasswordResetRequest) {
            return null;
        }

        $user = $this->entityManager->find(User::class, $stored->getUserId());

        return $user instanceof User ? $user : null;
    }

    /**
     * @brief Load the account stored on an invitation, including an invitation that was just consumed.
     * @param string $plainToken Plain invitation token.
     * @return User|null
     * @date 2026-12-07
     * @author Stephane H.
     */
    private function findUserByInvitationToken(string $plainToken): ?User
    {
        $stored = $this->invitationTokenRepository->findByTokenHash(hash('sha256', trim($plainToken)));
        if (!$stored instanceof UserInvitationToken) {
            return null;
        }

        $user = $this->entityManager->find(User::class, $stored->getUserId());

        return $user instanceof User ? $user : null;
    }

    /**
     * @brief Redirect to login when the changed account can no longer be loaded.
     * @param Request $request Current HTTP request.
     * @param string $locale Login page locale.
     * @return RedirectResponse
     * @date 2026-12-07
     * @author Stephane H.
     */
    private function redirectAnonymous(Request $request, string $locale): RedirectResponse
    {
        $this->addReloginFlash($request);

        return new RedirectResponse($this->urlGenerator->generate('app_login', ['lang' => $locale]));
    }

    /**
     * @brief Store the relogin notice on the session that will render the login page.
     * @param Request $request Current HTTP request.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    private function addReloginFlash(Request $request): void
    {
        if (!$request->hasSession()) {
            return;
        }

        $session = $request->getSession();
        if (!$session instanceof Session) {
            return;
        }

        $session->getFlashBag()->add('success', self::RELOGIN_FLASH);
    }

    /**
     * @brief Clear REMEMBERME when it belongs to the account whose password changed.
     * @param Request $request Current HTTP request.
     * @param User $changedUser Account whose password was replaced.
     * @return void
     * @date 2026-12-07
     * @author Stephane H.
     */
    private function clearRememberMeIfOwnedBy(Request $request, User $changedUser): void
    {
        if (!$this->rememberMeBelongsTo($request, $changedUser)) {
            return;
        }

        $this->rememberMeHandler->clearRememberMeCookie();
    }

    /**
     * @brief Whether this browser's remember-me cookie or session is the changed account.
     * @param Request $request Current HTTP request.
     * @param User $changedUser Account whose password was replaced.
     * @return bool
     * @date 2026-12-07
     * @author Stephane H.
     */
    private function rememberMeBelongsTo(Request $request, User $changedUser): bool
    {
        $authenticated = $this->security->getUser();
        if ($authenticated instanceof User && $this->sameAccount($authenticated, $changedUser)) {
            return true;
        }

        $raw = $request->cookies->get(self::REMEMBER_ME_COOKIE);
        if (!is_string($raw) || $raw === '') {
            return false;
        }

        try {
            $identifier = RememberMeDetails::fromRawCookie($raw)->getUserIdentifier();
        } catch (AuthenticationException) {
            return false;
        }

        return $this->sameIdentifier($changedUser->getUserIdentifier(), $identifier);
    }

    /**
     * @brief Whether two authenticated users are the same persisted account.
     * @param User $left First account.
     * @param User $right Second account.
     * @return bool
     * @date 2026-12-07
     * @author Stephane H.
     */
    private function sameAccount(User $left, User $right): bool
    {
        return $left->getId() !== null && $right->getId() !== null && (int) $left->getId() === (int) $right->getId();
    }

    /**
     * @brief Compare two user identifiers without treating a length mismatch as an error.
     * @param string $left First identifier.
     * @param string $right Second identifier.
     * @return bool
     * @date 2026-12-07
     * @author Stephane H.
     */
    private function sameIdentifier(string $left, string $right): bool
    {
        $normalizedLeft = strtolower($left);
        $normalizedRight = strtolower($right);
        if (strlen($normalizedLeft) !== strlen($normalizedRight)) {
            return false;
        }

        return hash_equals($normalizedLeft, $normalizedRight);
    }
}
