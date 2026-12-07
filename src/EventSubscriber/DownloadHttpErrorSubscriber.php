<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Service\Audit\DownloadHttpErrorLogger;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * @brief Log every 4xx/5xx HTTP outcome on download routes to var/log (dev and prod).
 * @date 2026-12-06
 * @author Stephane H.
 */
final class DownloadHttpErrorSubscriber implements EventSubscriberInterface
{
    private const LOGGED_ATTRIBUTE = '_download_http_error_logged';

    /** @var list<string> */
    private const ROUTE_PREFIXES = [
        'download_delivery_',
        'download_public_',
        'files_download',
        'files_archives_',
        'files_folder_download_zip',
        'files_shared_folder_download_zip',
        'files_folder_archives',
    ];

    /**
     * @brief Wire the download HTTP-error logger.
     * @param DownloadHttpErrorLogger $downloadHttpErrorLogger Monolog download channel.
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function __construct(
        private readonly DownloadHttpErrorLogger $downloadHttpErrorLogger,
    ) {
    }

    /**
     * @brief Subscribe to exception then response so uncaught faults and explicit error returns are both recorded.
     * @return array<string, array{0: string, 1: int}>
     * @date 2026-12-06
     * @author Stephane H.
     */
    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::EXCEPTION => ['onKernelException', 32],
            KernelEvents::RESPONSE => ['onKernelResponse', 0],
        ];
    }

    /**
     * @brief Log uncaught exceptions on download routes before Symfony builds the error page.
     * @param ExceptionEvent $event Kernel exception event.
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function onKernelException(ExceptionEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $request = $event->getRequest();
        if (!$this->isDownloadRequest($request)) {
            return;
        }

        $throwable = $event->getThrowable();
        $status = $throwable instanceof HttpExceptionInterface
            ? $throwable->getStatusCode()
            : 500;
        $this->downloadHttpErrorLogger->log(
            'download.http.exception',
            $status,
            $this->requestContext($request, null),
            $throwable,
        );
        // #region agent log
        @file_put_contents('/var/www/StuWebStorage/.cursor/debug-0d4a6f.log', json_encode([
            'sessionId' => '0d4a6f',
            'runId' => 'pre-fix',
            'hypothesisId' => 'B',
            'location' => 'DownloadHttpErrorSubscriber.php:onKernelException',
            'message' => 'download exception',
            'data' => [
                'route' => (string) $request->attributes->get('_route', ''),
                'path' => $request->getPathInfo(),
                'status' => $status,
                'class' => $throwable::class,
                'error' => substr($throwable->getMessage(), 0, 400),
                'file' => basename($throwable->getFile()),
                'line' => $throwable->getLine(),
            ],
            'timestamp' => (int) round(microtime(true) * 1000),
        ], JSON_UNESCAPED_SLASHES)."\n", FILE_APPEND);
        // #endregion
        $request->attributes->set(self::LOGGED_ATTRIBUTE, true);
    }

    /**
     * @brief Log 4xx/5xx responses on download routes (single file, selection ZIP, public, archive APIs).
     * @param ResponseEvent $event Kernel response event.
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function onKernelResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $request = $event->getRequest();
        if ($request->attributes->get(self::LOGGED_ATTRIBUTE) === true) {
            return;
        }
        if (!$this->isDownloadRequest($request)) {
            return;
        }

        $response = $event->getResponse();
        $status = $response->getStatusCode();
        if ($status < 400) {
            return;
        }

        $this->downloadHttpErrorLogger->log(
            'download.http.response',
            $status,
            $this->requestContext($request, $this->safeBodySnippet($response instanceof StreamedResponse ? null : $response->getContent())),
        );
        // #region agent log
        if ($status >= 500 || (string) $request->attributes->get('_download_error_code', '') === 'storage_unreadable') {
            $line = json_encode([
                'sessionId' => '0d4a6f',
                'runId' => 'post-fix',
                'hypothesisId' => 'A',
                'location' => 'DownloadHttpErrorSubscriber.php:onKernelResponse',
                'message' => 'download 5xx response',
                'data' => [
                    'route' => (string) $request->attributes->get('_route', ''),
                    'method' => $request->getMethod(),
                    'path' => $request->getPathInfo(),
                    'status' => $status,
                    'resourceId' => is_numeric($request->attributes->get('id')) ? (int) $request->attributes->get('id') : null,
                    'errorCode' => (string) $request->attributes->get('_download_error_code', ''),
                    'storageEmpty' => $request->attributes->get('_download_storage_empty'),
                    'storageExists' => $request->attributes->get('_download_storage_exists'),
                    'storageReadable' => $request->attributes->get('_download_storage_readable'),
                    'body' => $response instanceof StreamedResponse ? '' : substr((string) $response->getContent(), 0, 80),
                    'isStreamed' => $response instanceof StreamedResponse,
                ],
                'timestamp' => (int) round(microtime(true) * 1000),
            ], JSON_UNESCAPED_SLASHES)."\n";
            @file_put_contents('/var/www/StuWebStorage/.cursor/debug-0d4a6f.log', $line, FILE_APPEND);
            @file_put_contents(dirname(__DIR__, 2).'/var/log/debug-0d4a6f.log', $line, FILE_APPEND);
        }
        // #endregion
    }

    /**
     * @brief Whether the request is a download delivery, archive prepare, or public download.
     * @param Request $request Current request.
     * @return bool
     * @date 2026-12-06
     * @author Stephane H.
     */
    private function isDownloadRequest(Request $request): bool
    {
        $route = (string) $request->attributes->get('_route', '');
        foreach (self::ROUTE_PREFIXES as $prefix) {
            if ($route !== '' && str_starts_with($route, $prefix)) {
                return true;
            }
        }

        $path = $request->getPathInfo();
        if (str_starts_with($path, '/dl/') || str_starts_with($path, '/download/public')) {
            return true;
        }
        if (str_contains($path, '/download-zip') || str_contains($path, '/download-selection-zip')) {
            return true;
        }

        return (bool) preg_match('#^/files/(\d+/download/token|download(/|$)|archives)#', $path);
    }

    /**
     * @brief Scalar request fields safe to persist in logs (no grant query).
     * @param Request $request Current request.
     * @param string|null $bodySnippet Short response body or JSON message.
     * @return array<string, mixed>
     * @date 2026-12-06
     * @author Stephane H.
     */
    private function requestContext(Request $request, ?string $bodySnippet): array
    {
        $context = [
            'error_code' => (string) $request->attributes->get('_download_error_code', ''),
            'route' => (string) $request->attributes->get('_route', ''),
            'method' => $request->getMethod(),
            'path' => $request->getPathInfo(),
            'request_id' => (string) $request->attributes->get('request_id', ''),
        ];
        $httpErrorId = $request->attributes->get(HttpErrorLoggingSubscriber::REQUEST_ID_ATTRIBUTE);
        if (is_string($httpErrorId) && $httpErrorId !== '') {
            $context['http_error_id'] = $httpErrorId;
        }
        $id = $request->attributes->get('id');
        if (is_numeric($id)) {
            $context['resource_id'] = (int) $id;
        }
        $errorCode = $request->attributes->get('_download_error_code');
        if (is_string($errorCode) && $errorCode !== '') {
            $context['error_code'] = $errorCode;
        }
        foreach (['storage_empty', 'storage_exists', 'storage_readable', 'storage_path_len'] as $key) {
            $value = $request->attributes->get('_download_'.$key);
            if (is_int($value) || is_bool($value) || (is_string($value) && $value !== '')) {
                $context[$key] = is_bool($value) ? (int) $value : $value;
            }
        }
        $token = $request->attributes->get('token');
        if (is_string($token) && $token !== '') {
            $context['archive_token'] = $token;
        }
        if ($bodySnippet !== null && $bodySnippet !== '') {
            $context['error_body'] = $bodySnippet;
        }

        return $context;
    }

    /**
     * @brief Extract a short error snippet from a JSON or plain response body.
     * @param string|false|null $raw Raw response content.
     * @return string|null
     * @date 2026-12-06
     * @author Stephane H.
     */
    private function safeBodySnippet(string|false|null $raw): ?string
    {
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        if (strlen($raw) > 800) {
            return null;
        }
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            $message = $decoded['message'] ?? $decoded['message_key'] ?? $decoded['errorCode'] ?? null;
            if (is_string($message) && $message !== '') {
                return mb_substr($message, 0, 200);
            }
        }

        $plain = trim($raw);
        if ($plain === '' || str_starts_with($plain, 'PK') || str_contains($plain, '<')) {
            return null;
        }

        return mb_substr($plain, 0, 200);
    }
}
