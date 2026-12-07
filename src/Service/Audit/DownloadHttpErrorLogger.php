<?php

declare(strict_types=1);

namespace App\Service\Audit;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * @brief Permanent download HTTP-error diagnostics written to the environment log (dev.log / prod.log).
 * @date 2026-12-06
 * @author Stephane H.
 */
final class DownloadHttpErrorLogger
{
    /**
     * @brief Construct the download HTTP-error logger.
     * @param LoggerInterface $logger Dedicated download Monolog channel.
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function __construct(
        #[Autowire(service: 'monolog.logger.download')]
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @brief Log one download HTTP error or mid-stream failure without secrets.
     * @param string $event Stable event name (download.http.response, download.http.stream_failed, …).
     * @param int $httpStatus HTTP status associated with the failure (200 when the stream already started).
     * @param array<string, mixed> $context Scalar context (route, path, error_code, …).
     * @param \Throwable|null $exception Cause when available.
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function log(string $event, int $httpStatus, array $context = [], ?\Throwable $exception = null): void
    {
        $payload = $this->sanitize($context);
        $payload['http_status'] = $httpStatus;
        $payload['event'] = $event;
        if ($exception instanceof \Throwable) {
            $payload['exception_class'] = $exception::class;
            $payload['exception_message'] = mb_substr($exception->getMessage(), 0, 400);
        }

        $message = $this->formatMessage($event, $httpStatus, $payload);
        if ($httpStatus >= 500 || $event === 'download.http.stream_failed') {
            $this->logger->error($message, $payload);

            return;
        }

        $this->logger->warning($message, $payload);
    }

    /**
     * @brief Build a short message that stays readable when the JSON context is truncated.
     * @param string $event Event name.
     * @param int $httpStatus HTTP status.
     * @param array<string, mixed> $payload Sanitized context.
     * @return string
     * @date 2026-12-06
     * @author Stephane H.
     */
    private function formatMessage(string $event, int $httpStatus, array $payload): string
    {
        $parts = [sprintf('download.http %s status=%d', $event, $httpStatus)];
        foreach (['error_code', 'error_body', 'resource_id', 'storage_empty', 'storage_exists', 'storage_readable', 'exception_class'] as $key) {
            if (!array_key_exists($key, $payload) || $payload[$key] === null || $payload[$key] === '') {
                continue;
            }
            $parts[] = $key.'='.(string) $payload[$key];
        }

        return implode(' ', $parts);
    }

    /**
     * @brief Keep scalar context only and drop grant-like keys.
     * @param array<string, mixed> $context Caller context.
     * @return array<string, mixed>
     * @date 2026-12-06
     * @author Stephane H.
     */
    private function sanitize(array $context): array
    {
        $out = [];
        $denied = ['g', 'grant', 'download_grant', 'token_raw', 'password', 'authorization'];
        foreach ($context as $key => $value) {
            if (!is_string($key) || in_array(strtolower($key), $denied, true)) {
                continue;
            }
            if (is_scalar($value) || $value === null) {
                $out[$key] = is_string($value) ? mb_substr($value, 0, 500) : $value;
            }
        }

        return $out;
    }
}
