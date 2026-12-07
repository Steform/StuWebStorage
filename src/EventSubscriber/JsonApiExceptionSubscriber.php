<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Service\Audit\UploadDiagnosticLogger;
use App\Service\Http\HttpErrorJsonResponder;
use App\Service\Infrastructure\DatabaseConnectionGuardian;
use App\Service\Infrastructure\RuntimePermissionFailure;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * @brief Convert uncaught exceptions on XHR/JSON APIs into HTTP-ERR JSON responses.
 * @date 2026-11-09
 * @author Stephane H.
 */
final class JsonApiExceptionSubscriber implements EventSubscriberInterface
{
    /**
     * @brief Construct the JSON API exception translator.
     * @param HttpErrorJsonResponder $httpErrorJsonResponder Shared HTTP-ERR JSON responder.
     * @param UploadDiagnosticLogger $uploadDiagnosticLogger Upload diagnostics for uncaught upload faults.
     * @date 2026-11-09
     * @author Stephane H.
     */
    public function __construct(
        private readonly HttpErrorJsonResponder $httpErrorJsonResponder,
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
     * @brief Replace the HTML error page with the HTTP-ERR JSON payload for JSON clients.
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
        if (!$this->httpErrorJsonResponder->wantsJson($request)) {
            return;
        }

        $event->setResponse($this->httpErrorJsonResponder->createResponse($throwable, $request));

        if ($this->isUploadRequest($request)) {
            $httpStatus = $throwable instanceof HttpExceptionInterface
                ? $throwable->getStatusCode()
                : (DatabaseConnectionGuardian::matches($throwable) ? 503 : 500);
            $messageKey = RuntimePermissionFailure::matches($throwable)
                ? RuntimePermissionFailure::FLASH_KEY
                : (DatabaseConnectionGuardian::matches($throwable)
                    ? DatabaseConnectionGuardian::FLASH_KEY
                    : 'files.upload.xhr_server_error');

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
}