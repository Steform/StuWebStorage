<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Service\Audit\UploadDiagnosticLogger;
use App\Service\Infrastructure\DatabaseConnectionGuardian;
use App\Service\Infrastructure\RuntimePermissionFailure;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @brief Convert uncaught exceptions on XHR/JSON APIs into JSON, never an HTML 500 that the UI calls “unreachable”.
 * @date 2026-11-09
 * @author Stephane H.
 */
final class JsonApiExceptionSubscriber implements EventSubscriberInterface
{
    /**
     * @brief Construct the JSON API exception translator.
     * @param TranslatorInterface $translator Translator.
     * @param UploadDiagnosticLogger $uploadDiagnosticLogger Upload diagnostics for uncaught upload faults.
     * @date 2026-11-09
     * @author Stephane H.
     */
    public function __construct(
        private readonly TranslatorInterface $translator,
        private readonly UploadDiagnosticLogger $uploadDiagnosticLogger,
    ) {
    }

    /**
     * @brief Subscribe before Symfony’s HTML error page.
     * @return array<string, array{0: string, 1: int}>
     * @date 2026-11-09
     * @author Stephane H.
     */
    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::EXCEPTION => ['onKernelException', 16],
        ];
    }

    /**
     * @brief Replace the HTML error page with a JSON payload for XHR/JSON clients.
     * @param ExceptionEvent $event Kernel exception event.
     * @return void
     * @date 2026-11-09
     * @author Stephane H.
     */
    public function onKernelException(ExceptionEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $request = $event->getRequest();
        $throwable = $event->getThrowable();
        $path = $request->getPathInfo();
        // #region agent log
        if (str_contains($path, '/dl/') || str_contains($path, '/download') || str_contains($path, '/files/')) {
            @file_put_contents('/var/www/StuWebStorage/.cursor/debug-0d4a6f.log', json_encode([
                'sessionId' => '0d4a6f',
                'runId' => 'pre-fix',
                'hypothesisId' => 'B',
                'location' => 'JsonApiExceptionSubscriber.php:onKernelException',
                'message' => 'uncaught exception on download path',
                'data' => [
                    'path' => $path,
                    'route' => (string) $request->attributes->get('_route'),
                    'class' => $throwable::class,
                    'error' => substr($throwable->getMessage(), 0, 400),
                    'file' => basename($throwable->getFile()),
                    'line' => $throwable->getLine(),
                    'wantsJson' => $this->wantsJson($request),
                ],
                'timestamp' => (int) round(microtime(true) * 1000),
            ], JSON_UNESCAPED_SLASHES)."\n", FILE_APPEND);
        }
        // #endregion
        if (!$this->wantsJson($request)) {
            return;
        }
        if ($throwable instanceof HttpExceptionInterface && !RuntimePermissionFailure::matches($throwable)) {
            return;
        }

        $permission = RuntimePermissionFailure::matches($throwable);
        $dbLost = DatabaseConnectionGuardian::matches($throwable);
        $messageKey = $permission
            ? RuntimePermissionFailure::FLASH_KEY
            : ($dbLost ? DatabaseConnectionGuardian::FLASH_KEY : 'files.upload.xhr_server_error');
        $httpStatus = $dbLost && !$permission ? 503 : 500;
        $locale = (string) $request->getLocale();
        $message = $this->translator->trans($messageKey, ['%status%' => (string) $httpStatus], 'messages', $locale);

        $event->setResponse(new JsonResponse([
            'status' => 'error',
            'message_key' => $messageKey,
            'message' => $message,
        ], $httpStatus));

        if ($this->isUploadRequest($request)) {
            $this->uploadDiagnosticLogger->fail('upload.uncaught', [
                'route' => (string) $request->attributes->get('_route'),
                'path' => $request->getPathInfo(),
                'error_key' => $messageKey,
                'http_status' => $httpStatus,
                'upload_id' => trim((string) $request->request->get('upload_id', '')),
                'task_id' => (string) $request->attributes->get('taskId', ''),
            ], $throwable);
        }
    }

    /**
     * @brief Whether the request is an upload/encrypt JSON endpoint.
     * @param Request $request HTTP request.
     * @return bool
     * @date 2026-11-09
     * @author Stephane H.
     */
    private function isUploadRequest(Request $request): bool
    {
        $route = (string) $request->attributes->get('_route');
        if (str_starts_with($route, 'files_upload')) {
            return true;
        }

        return str_starts_with($request->getPathInfo(), '/files/upload');
    }

    /**
     * @brief Whether the client asked for JSON (XHR or Accept).
     * @param Request $request HTTP request.
     * @return bool
     * @date 2026-11-09
     * @author Stephane H.
     */
    private function wantsJson(Request $request): bool
    {
        if (strtolower((string) $request->headers->get('X-Requested-With')) === 'xmlhttprequest') {
            return true;
        }

        return str_contains((string) $request->headers->get('Accept', ''), 'application/json');
    }
}
