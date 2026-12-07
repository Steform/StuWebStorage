<?php

declare(strict_types=1);

namespace App\Service\Audit;

use App\Service\Http\SensitiveDataRedactor;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * @brief Persistent HTTP error diagnostics on the dedicated Monolog channel.
 * @date 2026-12-06
 * @author Stephane H.
 */
final class HttpErrorLogger
{
    /**
     * @brief Build the HTTP error logger.
     * @param LoggerInterface $logger Monolog http_error channel.
     * @param SensitiveDataRedactor $sensitiveDataRedactor Secret redactor for log payloads.
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function __construct(
        #[Autowire(service: 'monolog.logger.http_error')]
        private readonly LoggerInterface $logger,
        private readonly SensitiveDataRedactor $sensitiveDataRedactor,
    ) {
    }

    /**
     * @brief Write one HTTP error record with a masked stack trace.
     * @param string $errorId Opaque error identifier.
     * @param int $httpStatus HTTP status sent to the client.
     * @param Request $request Original failed request.
     * @param \Throwable $exception Captured throwable.
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function log(string $errorId, int $httpStatus, Request $request, \Throwable $exception): void
    {
        $context = $this->sensitiveDataRedactor->redact([
            'error_id' => $errorId,
            'http_status' => $httpStatus,
            'method' => $request->getMethod(),
            'url' => $request->getUri(),
            'path' => $request->getPathInfo(),
            'route' => (string) $request->attributes->get('_route', ''),
            'exception_class' => $exception::class,
            'exception_message' => $exception->getMessage(),
            'exceptions' => $this->exportExceptionChain($exception),
        ]);

        $message = sprintf(
            'http_error error_id=%s status=%d route=%s class=%s',
            $errorId,
            $httpStatus,
            $context['route'] ?? '',
            $context['exception_class'] ?? $exception::class,
        );

        if ($httpStatus >= 500) {
            $this->logger->error($message, $context);

            return;
        }

        $this->logger->info($message, $context);
    }

    /**
     * @brief Export the throwable chain with full masked stack frames.
     * @param \Throwable $exception Root throwable.
     * @return list<array<string, mixed>>
     * @date 2026-12-06
     * @author Stephane H.
     */
    private function exportExceptionChain(\Throwable $exception): array
    {
        $chain = [];
        $current = $exception;
        while ($current !== null) {
            $chain[] = [
                'class' => $current::class,
                'message' => $current->getMessage(),
                'code' => $current->getCode(),
                'file' => $current->getFile(),
                'line' => $current->getLine(),
                'http_status' => $current instanceof HttpExceptionInterface ? $current->getStatusCode() : null,
                'frames' => $this->exportTrace($current->getTrace()),
            ];
            $current = $current->getPrevious();
        }

        return $chain;
    }

    /**
     * @brief Export one PHP stack trace without frame truncation.
     * @param list<array<string, mixed>> $trace Raw trace.
     * @return list<array<string, mixed>>
     * @date 2026-12-06
     * @author Stephane H.
     */
    private function exportTrace(array $trace): array
    {
        $frames = [];
        foreach ($trace as $index => $frame) {
            $class = isset($frame['class']) && is_string($frame['class']) ? $frame['class'] : '';
            $frames[] = [
                'index' => $index,
                'class' => $class,
                'type' => isset($frame['type']) && is_string($frame['type']) ? $frame['type'] : '',
                'function' => isset($frame['function']) && is_string($frame['function']) ? $frame['function'] : '',
                'file' => isset($frame['file']) && is_string($frame['file']) ? $frame['file'] : '',
                'line' => isset($frame['line']) ? (int) $frame['line'] : 0,
                'args' => $this->exportArgs($frame['args'] ?? []),
            ];
        }

        return $frames;
    }

    /**
     * @brief Normalize trace arguments for structured logging.
     * @param array<mixed> $args Frame arguments.
     * @return array<mixed>
     * @date 2026-12-06
     * @author Stephane H.
     */
    private function exportArgs(array $args): array
    {
        $exported = [];
        foreach ($args as $index => $value) {
            $exported[$index] = $this->exportArgValue($value);
        }

        return $exported;
    }

    /**
     * @brief Cast one trace argument to a log-safe structure.
     * @param mixed $value Frame argument.
     * @return mixed
     * @date 2026-12-06
     * @author Stephane H.
     */
    private function exportArgValue(mixed $value): mixed
    {
        if ($value === null || is_scalar($value)) {
            return $value;
        }

        if (\is_array($value)) {
            $exported = [];
            foreach ($value as $key => $item) {
                $field = is_int($key) || is_string($key) ? $key : (string) $key;
                $exported[$field] = $this->exportArgValue($item);
            }

            return $exported;
        }

        if ($value instanceof \Throwable) {
            return [
                'class' => $value::class,
                'message' => $value->getMessage(),
            ];
        }

        if (method_exists($value, '__toString')) {
            return (string) $value;
        }

        return $value::class.'#'.spl_object_id($value);
    }
}