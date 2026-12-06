<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Security;

use App\Service\Security\CaptchaImageGenerator;
use App\Service\Security\CaptchaService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * @brief Unit tests for homepage captcha PNG generation.
 * @date 2026-12-06
 * @author Stephane H.
 */
final class CaptchaImageGeneratorTest extends TestCase
{
    /**
     * @brief generateResponse stores a 4-digit code and returns a PNG without deprecated GD calls.
     *
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function testGenerateResponseReturnsPngAndStoresCode(): void
    {
        if (!\function_exists('imagecreatetruecolor')) {
            self::markTestSkipped('GD extension is required to render captcha images.');
        }

        $session = new Session(new MockArraySessionStorage());
        $request = Request::create('/');
        $request->setSession($session);
        $stack = new RequestStack();
        $stack->push($request);
        $captchaService = new CaptchaService($stack);

        set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
            throw new \ErrorException($message, 0, $severity, $file, $line);
        });

        try {
            $generator = new CaptchaImageGenerator($captchaService);
            $response = $generator->generateResponse();
        } finally {
            restore_error_handler();
        }

        self::assertInstanceOf(Response::class, $response);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('image/png', $response->headers->get('Content-Type'));
        $body = (string) $response->getContent();
        self::assertNotSame('', $body);
        self::assertSame("\x89PNG", substr($body, 0, 4));
        $storedCode = (string) $session->get(CaptchaService::SESSION_KEY, '');
        self::assertMatchesRegularExpression('/^\d{4}$/', $storedCode);
    }
}
