<?php

declare(strict_types=1);

namespace App\Service\Auth;

use Symfony\Component\RateLimiter\RateLimiterFactory;

/**
 * @brief Fixed-window budget for password and login-code attempts.
 * @date 2026-12-09
 * @author Stephane H.
 */
final class LoginAttemptBudget
{
    /**
     * @brief Build the login attempt budget.
     * @param RateLimiterFactory $loginPasswordEmailLimiter Password attempts per email.
     * @param RateLimiterFactory $loginPasswordIpLimiter Password attempts per IP.
     * @param RateLimiterFactory $loginTotpEmailLimiter Login-code attempts per email.
     * @param RateLimiterFactory $loginTotpIpLimiter Login-code attempts per IP.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function __construct(
        private readonly RateLimiterFactory $loginPasswordEmailLimiter,
        private readonly RateLimiterFactory $loginPasswordIpLimiter,
        private readonly RateLimiterFactory $loginTotpEmailLimiter,
        private readonly RateLimiterFactory $loginTotpIpLimiter,
    ) {
    }

    /**
     * @brief Consume one password attempt when both the email and the IP still have room.
     * @param string $email Submitted email, already normalized or empty.
     * @param string $ip Client IP, or "unknown".
     * @return bool True when the attempt may reach the password check.
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function acceptPasswordAttempt(string $email, string $ip): bool
    {
        return $this->accept($this->loginPasswordEmailLimiter, $this->loginPasswordIpLimiter, $email, $ip);
    }

    /**
     * @brief Consume one login-code attempt when both the email and the IP still have room.
     * @param string $email Pending account email.
     * @param string $ip Client IP, or "unknown".
     * @return bool True when the code may be checked.
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function acceptTotpAttempt(string $email, string $ip): bool
    {
        return $this->accept($this->loginTotpEmailLimiter, $this->loginTotpIpLimiter, $email, $ip);
    }

    /**
     * @brief Consume the email bucket first. A refused email bucket does not touch the IP bucket.
     * @param RateLimiterFactory $emailLimiter Email factory.
     * @param RateLimiterFactory $ipLimiter IP factory.
     * @param string $email Email key material.
     * @param string $ip IP key material.
     * @return bool True when both buckets accepted the hit.
     * @date 2026-12-09
     * @author Stephane H.
     */
    private function accept(RateLimiterFactory $emailLimiter, RateLimiterFactory $ipLimiter, string $email, string $ip): bool
    {
        $emailKey = strtolower(trim($email));
        if ($emailKey === '') {
            $emailKey = 'empty';
        }
        $ipKey = trim($ip);
        if ($ipKey === '') {
            $ipKey = 'unknown';
        }

        if (!$emailLimiter->create($emailKey)->consume()->isAccepted()) {
            return false;
        }

        return $ipLimiter->create($ipKey)->consume()->isAccepted();
    }
}
