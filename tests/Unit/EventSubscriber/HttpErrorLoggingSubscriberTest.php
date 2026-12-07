<?php

declare(strict_types=1);

namespace App\Tests\Unit\EventSubscriber;

use App\EventSubscriber\HttpErrorLoggingSubscriber;
use App\Service\Audit\HttpErrorLogger;
use App\Service\Http\HttpErrorIdGenerator;
use App\Service\Http\SensitiveDataRedactor;
use App\Tests\Unit\Service\Audit\HttpErrorRecordingLogger;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * @brief Unit tests for HTTP error logging before page rendering.
 * @date 2026-12-06
 * @author Stephane H.
 */
final class HttpErrorLoggingSubscriberTest extends TestCase
{
    /**
     * @brief Main-request exceptions receive an id and are logged once.
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function testMainRequestExceptionAssignsErrorIdBeforeRendering(): void
    {
        $recording = new HttpErrorRecordingLogger();
        $logger = new HttpErrorLogger($recording, new SensitiveDataRedactor());
        $subscriber = new HttpErrorLoggingSubscriber($logger, new HttpErrorIdGenerator());

        $kernel = $this->createMock(HttpKernelInterface::class);
        $request = Request::create('/missing');
        $event = new ExceptionEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new NotFoundHttpException());

        $subscriber->onKernelException($event);

        $errorId = $request->attributes->get(HttpErrorLoggingSubscriber::REQUEST_ID_ATTRIBUTE);
        self::assertIsString($errorId);
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $errorId);
        self::assertSame($errorId, $recording->records[0]['context']['error_id']);
        self::assertTrue($request->attributes->get(HttpErrorLoggingSubscriber::LOGGED_ATTRIBUTE));
        self::assertCount(1, $recording->records);
        self::assertSame(404, $recording->records[0]['context']['http_status']);
    }

    /**
     * @brief Sub-requests are ignored.
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function testSubRequestIsIgnored(): void
    {
        $recording = new HttpErrorRecordingLogger();
        $logger = new HttpErrorLogger($recording, new SensitiveDataRedactor());
        $subscriber = new HttpErrorLoggingSubscriber($logger, new HttpErrorIdGenerator());

        $kernel = $this->createMock(HttpKernelInterface::class);
        $request = Request::create('/_error/500');
        $event = new ExceptionEvent($kernel, $request, HttpKernelInterface::SUB_REQUEST, new NotFoundHttpException());

        $subscriber->onKernelException($event);

        self::assertSame([], $recording->records);
    }

    /**
     * @brief Subscriber runs before the download logger priority.
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function testSubscriberRunsBeforeDownloadLogger(): void
    {
        $events = HttpErrorLoggingSubscriber::getSubscribedEvents();
        self::assertArrayHasKey(KernelEvents::EXCEPTION, $events);
        self::assertSame(['onKernelException', 33], $events[KernelEvents::EXCEPTION]);
    }
}