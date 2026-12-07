<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Http;

use App\Service\Http\SensitiveDataRedactor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @brief Unit tests for sensitive HTTP error diagnostic redaction.
 * @date 2026-12-06
 * @author Stephane H.
 */
final class SensitiveDataRedactorTest extends TestCase
{
    /**
     * @brief Sensitive field names from the HTTP-ERR epic must always become the mask.
     * @return iterable<string, array{0: string}>
     * @date 2026-12-06
     * @author Stephane H.
     */
    public static function sensitiveKeyProvider(): iterable
    {
        $keys = [
            'password',
            'passwd',
            'pwd',
            'secret',
            'token',
            'access_token',
            'refresh_token',
            'id_token',
            'api_key',
            'apikey',
            'authorization',
            'cookie',
            'set-cookie',
            'csrf',
            '_csrf_token',
            'remember_me',
            'totp',
            'otp',
            'session',
            'php_session',
            'credentials',
            'dsn',
            'database_url',
            'app_secret',
            'private_key',
            'encryption_key',
        ];

        foreach ($keys as $key) {
            yield $key => [$key];
        }
    }

    /**
     * @brief Each catalogued sensitive key is redacted on direct values.
     * @param string $key Sensitive key name.
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    #[DataProvider('sensitiveKeyProvider')]
    public function testSensitiveKeysAreMasked(string $key): void
    {
        $redactor = new SensitiveDataRedactor();

        self::assertSame(SensitiveDataRedactor::MASK, $redactor->redact('super-secret-value', $key));
    }

    /**
     * @brief Nested maps redact sensitive children and keep siblings intact.
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function testNestedArrayRedactionKeepsUnrelatedFields(): void
    {
        $redactor = new SensitiveDataRedactor();
        $result = $redactor->redact([
            'user' => [
                'email' => 'admin@example.com',
                'access_token' => 'abc-123',
            ],
            'upload' => [
                'file_name' => 'notes.txt',
            ],
        ]);

        self::assertIsArray($result);
        self::assertSame('admin@example.com', $result['user']['email']);
        self::assertSame(SensitiveDataRedactor::MASK, $result['user']['access_token']);
        self::assertSame('notes.txt', $result['upload']['file_name']);
    }

    /**
     * @brief Authorization headers are fully masked.
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function testAuthorizationHeaderIsFullyMasked(): void
    {
        $redactor = new SensitiveDataRedactor();

        self::assertSame(
            SensitiveDataRedactor::MASK,
            $redactor->redact('Bearer top-secret-token', 'Authorization'),
        );
    }

    /**
     * @brief Database DSN patterns inside free text are scrubbed.
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function testDsnPatternsInsideMessagesAreScrubbed(): void
    {
        $redactor = new SensitiveDataRedactor();
        $message = 'Connection failed for mysql://db_user:db_pass@127.0.0.1/stuwebstorage';

        self::assertSame(
            'Connection failed for mysql://'.SensitiveDataRedactor::MASK.'@127.0.0.1/stuwebstorage',
            $redactor->redact($message, 'message'),
        );
    }

    /**
     * @brief Sensitive query parameters are scrubbed from URLs.
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function testUrlQueryParametersAreScrubbed(): void
    {
        $redactor = new SensitiveDataRedactor();

        self::assertSame(
            'http://localhost/probe?lang=en&token='.SensitiveDataRedactor::MASK,
            $redactor->redact('http://localhost/probe?lang=en&token=plain-token', 'url'),
        );
    }
}