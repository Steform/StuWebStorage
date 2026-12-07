<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Service\Audit\HttpErrorLogger;
use App\Service\Http\HttpErrorIdGenerator;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * @brief Log centralized HTTP errors before the error page is rendered.
 * @date 2026-12-06
 * @author Stephane H.
 */
final class HttpErrorLoggingSubscriber implements EventSubscriberInterface
{
    public const REQUEST_ID_ATTRIBUTE = 'http_error_id';

    public const LOGGED_ATTRIBUTE = '_http_error_logged';

    /**
     * @brief Wire the HTTP error logger and id generator.
     * @param HttpErrorLogger $httpErrorLogger Dedicated http_error channel logger.
     * @param HttpErrorIdGenerator $errorIdGenerator Opaque identifier generator.
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function __construct(
        private readonly HttpErrorLogger $httpErrorLogger,
        private readonly HttpErrorIdGenerator $errorIdGenerator,
    ) {
    }

    /**
     * @brief Subscribe before the download logger and the HTML error page.
     * @return array<string, array{0: string, 1: int}>
     * @date 2026-12-06
     * @author Stephane H.
     */
    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::EXCEPTION => ['onKernelException', 33],
        ];
    }

    /**
     * @brief Assign an error id and persist the masked diagnostic before rendering.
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
        if ($request->attributes->get(self::LOGGED_ATTRIBUTE) === true) {
            return;
        }

        $throwable = $event->getThrowable();
        $status = $throwable instanceof HttpExceptionInterface
            ? $throwable->getStatusCode()
            : 500;
        $errorId = $this->errorIdGenerator->generate();

        $request->attributes->set(self::REQUEST_ID_ATTRIBUTE, $errorId);
        $this->httpErrorLogger->log($errorId, $status, $request, $throwable);
        $request->attributes->set(self::LOGGED_ATTRIBUTE, true);
    }
}