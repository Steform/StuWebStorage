<?php

declare(strict_types=1);

namespace App\Service\Http;

/**
 * @brief Recursively mask secrets before HTTP error diagnostics or logs are emitted.
 * @date 2026-12-06
 * @author Stephane H.
 */
final class SensitiveDataRedactor
{
    public const MASK = '[redacted]';

    /**
     * @var list<string>
     */
    private const SENSITIVE_KEY_NAMES = [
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

    /**
     * @var list<string>
     */
    private const FULL_MASK_HEADER_NAMES = [
        'authorization',
        'cookie',
        'set-cookie',
    ];

    /**
     * @brief Redact sensitive values inside a diagnostic payload or log context.
     * @param mixed $value Root value.
     * @param string|null $key Field name when the value is part of a map.
     * @return mixed Sanitized value.
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function redact(mixed $value, ?string $key = null): mixed
    {
        if ($key !== null && $this->isFullMaskHeaderKey($key)) {
            return is_array($value) ? $this->redactArray($value) : self::MASK;
        }

        if ($key !== null && $this->isSensitiveKey($key)) {
            return self::MASK;
        }

        if (\is_array($value)) {
            return $this->redactArray($value);
        }

        if (\is_string($value)) {
            if ($key === 'url') {
                return $this->redactUrl($value);
            }

            return $this->redactStringContent($value);
        }

        return $value;
    }

    /**
     * @brief Redact every entry in an array tree.
     * @param array<mixed> $values Input map or list.
     * @return array<mixed>
     * @date 2026-12-06
     * @author Stephane H.
     */
    private function redactArray(array $values): array
    {
        $redacted = [];
        foreach ($values as $childKey => $childValue) {
            $fieldName = \is_string($childKey) ? $childKey : null;
            $redacted[$childKey] = $this->redact($childValue, $fieldName);
        }

        return $redacted;
    }

    /**
     * @brief Decide whether a field name should always be fully masked.
     * @param string $key Field or header name.
     * @return bool
     * @date 2026-12-06
     * @author Stephane H.
     */
    private function isSensitiveKey(string $key): bool
    {
        $normalized = $this->normalizeKey($key);
        if (\in_array($normalized, self::SENSITIVE_KEY_NAMES, true)) {
            return true;
        }

        foreach (self::SENSITIVE_KEY_NAMES as $sensitiveKey) {
            if (str_ends_with($normalized, '_'.$sensitiveKey) || str_starts_with($normalized, $sensitiveKey.'_')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @brief Headers that must be masked as a whole value.
     * @param string $key Header name.
     * @return bool
     * @date 2026-12-06
     * @author Stephane H.
     */
    private function isFullMaskHeaderKey(string $key): bool
    {
        return \in_array($this->normalizeKey($key), self::FULL_MASK_HEADER_NAMES, true);
    }

    /**
     * @brief Normalize a key for comparisons.
     * @param string $key Raw key or header name.
     * @return string
     * @date 2026-12-06
     * @author Stephane H.
     */
    private function normalizeKey(string $key): string
    {
        $normalized = strtolower(trim(str_replace(['-', ' '], '_', $key)));
        if (str_starts_with($normalized, 'http_')) {
            $normalized = substr($normalized, 5);
        }

        return $normalized;
    }

    /**
     * @brief Scrub secrets embedded in free text such as exception messages or URLs.
     * @param string $value Raw string.
     * @return string
     * @date 2026-12-06
     * @author Stephane H.
     */
    private function redactStringContent(string $value): string
    {
        if ($value === '') {
            return $value;
        }

        $scrubbed = preg_replace(
            '/\b(mysql|mysqli|pgsql|postgresql|sqlite|redis):\/\/[^@\s]+@/i',
            '$1://'.self::MASK.'@',
            $value,
        ) ?? $value;

        $scrubbed = preg_replace(
            '/\b(APP_SECRET|DATABASE_URL)\s*=\s*[^;\s]+/i',
            '$1='.self::MASK,
            $scrubbed,
        ) ?? $scrubbed;

        $scrubbed = preg_replace(
            '/\bBearer\s+[A-Za-z0-9._~+\/-]+=*/i',
            'Bearer '.self::MASK,
            $scrubbed,
        ) ?? $scrubbed;

        foreach (self::SENSITIVE_KEY_NAMES as $sensitiveKey) {
            $pattern = '/([?&;]'.preg_quote($sensitiveKey, '/').'=)[^&\s]+/i';
            $scrubbed = preg_replace($pattern, '$1'.self::MASK, $scrubbed) ?? $scrubbed;
        }

        return $scrubbed;
    }

    /**
     * @brief Redact sensitive query parameters in a request URL.
     * @param string $url Request URL.
     * @return string
     * @date 2026-12-06
     * @author Stephane H.
     */
    private function redactUrl(string $url): string
    {
        $parts = parse_url($url);
        if (!\is_array($parts)) {
            return $this->redactStringContent($url);
        }

        if (!isset($parts['query']) || !\is_string($parts['query']) || $parts['query'] === '') {
            return $this->redactStringContent($url);
        }

        parse_str($parts['query'], $query);
        $parts['query'] = http_build_query($this->redactArray($query));

        return $this->redactStringContent($this->buildUrl($parts));
    }

    /**
     * @brief Rebuild a URL from parse_url components.
     * @param array<string, mixed> $parts URL components.
     * @return string
     * @date 2026-12-06
     * @author Stephane H.
     */
    private function buildUrl(array $parts): string
    {
        $scheme = isset($parts['scheme']) && \is_string($parts['scheme']) ? $parts['scheme'].'://' : '';
        $user = isset($parts['user']) && \is_string($parts['user']) ? $parts['user'] : '';
        $pass = isset($parts['pass']) && \is_string($parts['pass']) ? $parts['pass'] : '';
        $auth = $user;
        if ($pass !== '') {
            $auth = $user !== '' ? $user.':'.self::MASK : self::MASK;
        }
        $auth = $auth !== '' ? $auth.'@' : '';
        $host = isset($parts['host']) && \is_string($parts['host']) ? $parts['host'] : '';
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';
        $path = isset($parts['path']) && \is_string($parts['path']) ? $parts['path'] : '';
        $query = isset($parts['query']) && \is_string($parts['query']) && $parts['query'] !== '' ? '?'.$parts['query'] : '';
        $fragment = isset($parts['fragment']) && \is_string($parts['fragment']) ? '#'.$parts['fragment'] : '';

        return $scheme.$auth.$host.$port.$path.$query.$fragment;
    }
}