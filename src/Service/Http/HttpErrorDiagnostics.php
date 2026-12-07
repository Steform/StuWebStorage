<?php

declare(strict_types=1);

namespace App\Service\Http;

use App\Entity\User;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * @brief Assemble the administrator HTTP error diagnostic from the original request and throwable.
 * @date 2026-12-06
 * @author Stephane H.
 */
final class HttpErrorDiagnostics
{
    /**
     * @var list<string>
     */
    private const INTERNAL_ATTRIBUTE_KEYS = [
        'exception',
        'logger',
        'showException',
        '_stopwatch_token',
    ];

    /**
     * @brief Build the diagnostics service.
     * @param string $kernelEnvironment Active kernel environment.
     * @param TokenStorageInterface $tokenStorage Security token storage.
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function __construct(
        private readonly string $kernelEnvironment,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly SensitiveDataRedactor $sensitiveDataRedactor,
    ) {
    }

    /**
     * @brief Build the diagnostic payload for the administrator panel.
     * @param \Throwable $exception Captured throwable.
     * @param Request $request Original failed request.
     * @param int $statusCode HTTP status sent to the client.
     * @param string $errorId Opaque error identifier.
     * @return array<string, mixed> Twig-safe diagnostic structure.
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function build(\Throwable $exception, Request $request, int $statusCode, string $errorId): array
    {
        $occurredAt = new \DateTimeImmutable('now');

        return $this->sensitiveDataRedactor->redact([
            'error_id' => $errorId,
            'occurred_at' => [
                'iso8601' => $occurredAt->format('Y-m-d\TH:i:s.vP'),
                'display' => $occurredAt->format('Y-m-d H:i:s.v'),
                'timezone' => $occurredAt->getTimezone()->getName(),
            ],
            'http' => [
                'status_code' => $statusCode,
                'status_text' => Response::$statusTexts[$statusCode] ?? 'Unknown Status',
                'message' => $exception->getMessage(),
            ],
            'request' => [
                'method' => $request->getMethod(),
                'url' => $request->getUri(),
                'path' => $request->getPathInfo(),
                'query' => $request->query->all(),
                'body' => $request->request->all(),
                'attributes' => $this->exportAttributes($request),
                'files' => $this->exportFiles($request),
                'headers' => $this->exportHeaders($request),
                'client_ip' => $request->getClientIp(),
                'user_agent' => (string) $request->headers->get('User-Agent', ''),
            ],
            'routing' => [
                'route' => (string) $request->attributes->get('_route', ''),
                'controller' => $this->formatController($request->attributes->get('_controller')),
            ],
            'environment' => [
                'app_env' => $this->kernelEnvironment,
                'php_version' => \PHP_VERSION,
                'symfony_version' => Kernel::VERSION,
                'locale' => $request->getLocale(),
                'user_id' => $this->resolveUserId(),
                'roles' => $this->resolveRoles(),
            ],
            'exceptions' => $this->exportExceptionChain($exception),
        ]);
    }

    /**
     * @brief Export the throwable chain with full stack traces.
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
     * @brief Export every stack frame without truncation.
     * @param list<array<string, mixed>> $trace Raw PHP trace.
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
                'is_app' => $class !== '' && str_starts_with($class, 'App\\'),
                'args' => $this->exportValue($frame['args'] ?? []),
            ];
        }

        return $frames;
    }

    /**
     * @brief Normalize request attributes for display.
     * @param Request $request HTTP request.
     * @return array<string, mixed>
     * @date 2026-12-06
     * @author Stephane H.
     */
    private function exportAttributes(Request $request): array
    {
        $attributes = [];
        foreach ($request->attributes->all() as $key => $value) {
            if (!is_string($key) || \in_array($key, self::INTERNAL_ATTRIBUTE_KEYS, true)) {
                continue;
            }
            if ($key === '_controller' && is_string($value)) {
                $attributes[$key] = $this->formatController($value);

                continue;
            }
            $attributes[$key] = $this->exportValue($value);
        }

        return $attributes;
    }

    /**
     * @brief Summarize uploaded files without streaming their contents.
     * @param Request $request HTTP request.
     * @return array<string, array{name: string, size: int|null, mime: string}>
     * @date 2026-12-06
     * @author Stephane H.
     */
    private function exportFiles(Request $request): array
    {
        $files = [];
        foreach ($request->files->all() as $key => $file) {
            if (!$file instanceof UploadedFile) {
                continue;
            }
            if (!is_string($key)) {
                continue;
            }
            $files[$key] = [
                'name' => $file->getClientOriginalName(),
                'size' => $file->getSize(),
                'mime' => (string) $file->getClientMimeType(),
            ];
        }

        return $files;
    }

    /**
     * @brief Export request headers as scalar strings.
     * @param Request $request HTTP request.
     * @return array<string, string>
     * @date 2026-12-06
     * @author Stephane H.
     */
    private function exportHeaders(Request $request): array
    {
        $headers = [];
        foreach ($request->headers->all() as $name => $values) {
            if (!is_string($name)) {
                continue;
            }
            $normalized = array_map(static fn (mixed $value): string => is_scalar($value) ? (string) $value : '', $values);
            $headers[$name] = implode(', ', $normalized);
        }

        return $headers;
    }

    /**
     * @brief Cast arbitrary runtime values to a printable diagnostic structure.
     * @param mixed $value Runtime value.
     * @return mixed
     * @date 2026-12-06
     * @author Stephane H.
     */
    private function exportValue(mixed $value): mixed
    {
        if ($value === null || is_scalar($value)) {
            return $value;
        }

        if (\is_array($value)) {
            $exported = [];
            foreach ($value as $key => $item) {
                $exportedKey = is_int($key) || is_string($key) ? $key : (string) $key;
                $exported[$exportedKey] = $this->exportValue($item);
            }

            return $exported;
        }

        if ($value instanceof \Throwable) {
            return [
                'class' => $value::class,
                'message' => $value->getMessage(),
            ];
        }

        if ($value instanceof \DateTimeInterface) {
            return $value->format('c');
        }

        if ($value instanceof \BackedEnum) {
            return $value->value;
        }

        if ($value instanceof \UnitEnum) {
            return $value->name;
        }

        if (method_exists($value, '__toString')) {
            return (string) $value;
        }

        return $value::class.'#'.spl_object_id($value);
    }

    /**
     * @brief Render controller reference as readable text.
     * @param mixed $controller Controller reference from the request.
     * @return string
     * @date 2026-12-06
     * @author Stephane H.
     */
    private function formatController(mixed $controller): string
    {
        if (is_string($controller)) {
            return $controller;
        }

        if (is_array($controller) && isset($controller[0], $controller[1])) {
            $class = is_object($controller[0]) ? $controller[0]::class : (string) $controller[0];
            $method = (string) $controller[1];

            return $class.'::'.$method;
        }

        if (is_object($controller)) {
            return $controller::class.'::__invoke';
        }

        return '';
    }

    /**
     * @brief Read authenticated user id when available.
     * @param void No input parameter.
     * @return int|string|null
     * @date 2026-12-06
     * @author Stephane H.
     */
    private function resolveUserId(): int|string|null
    {
        $user = $this->tokenStorage->getToken()?->getUser();
        if ($user instanceof User) {
            return $user->getId();
        }
        if ($user instanceof UserInterface) {
            return $user->getUserIdentifier();
        }

        return null;
    }

    /**
     * @brief Read authenticated user roles when available.
     * @param void No input parameter.
     * @return list<string>
     * @date 2026-12-06
     * @author Stephane H.
     */
    private function resolveRoles(): array
    {
        $roles = $this->tokenStorage->getToken()?->getRoleNames();

        return is_array($roles) ? array_values($roles) : [];
    }
}