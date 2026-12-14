<?php

declare(strict_types=1);

namespace App\Tests\Unit\Security;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * @brief Production login caps stay at the epic numbers, and the test environment raises all four.
 * @date 2026-12-09
 * @author Stephane H.
 */
final class LoginRateLimiterConfigTest extends TestCase
{
    /**
     * @brief Prod defines the four login limiters. Test overrides each of them to 10000. No login_throttling key.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function testProdAndTestConfigs(): void
    {
        $prod = Yaml::parseFile(dirname(__DIR__, 3).'/config/packages/rate_limiter.yaml');
        $limiters = $prod['framework']['rate_limiter'];
        self::assertSame(['policy' => 'fixed_window', 'limit' => 5, 'interval' => '15 minutes'], $limiters['login_password_email']);
        self::assertSame(['policy' => 'fixed_window', 'limit' => 30, 'interval' => '15 minutes'], $limiters['login_password_ip']);
        self::assertSame(['policy' => 'fixed_window', 'limit' => 5, 'interval' => '15 minutes'], $limiters['login_totp_email']);
        self::assertSame(['policy' => 'fixed_window', 'limit' => 30, 'interval' => '15 minutes'], $limiters['login_totp_ip']);
        self::assertSame(20, $limiters['admin_invite']['limit']);
        self::assertSame(15, $limiters['invite_activation']['limit']);
        self::assertSame(10, $limiters['password_reset_request']['limit']);
        self::assertSame(15, $limiters['password_reset_complete']['limit']);

        $test = Yaml::parseFile(dirname(__DIR__, 3).'/config/packages/test/rate_limiter.yaml');
        $testLimiters = $test['framework']['rate_limiter'];
        foreach (['login_password_email', 'login_password_ip', 'login_totp_email', 'login_totp_ip'] as $name) {
            self::assertSame(10000, $testLimiters[$name]['limit']);
            self::assertSame('fixed_window', $testLimiters[$name]['policy']);
            self::assertSame('15 minutes', $testLimiters[$name]['interval']);
        }

        $security = (string) file_get_contents(dirname(__DIR__, 3).'/config/packages/security.yaml');
        self::assertStringNotContainsString('login_throttling', $security);
        self::assertStringNotContainsString('form_login', $security);
    }
}
