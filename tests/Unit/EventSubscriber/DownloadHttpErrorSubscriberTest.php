<?php

declare(strict_types=1);

namespace App\Tests\Unit\EventSubscriber;

use App\EventSubscriber\DownloadHttpErrorSubscriber;
use App\EventSubscriber\HttpErrorLoggingSubscriber;
use App\Service\Audit\DownloadHttpErrorLogger;
use App\Tests\Unit\Service\Audit\DownloadRecordingLogger;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * @brief Subscriber logs 4xx/5xx on delivery and selection-zip routes only.
 * @date 2026-12-06
 * @author Stephane H.
 */
final class DownloadHttpErrorSubscriberTest extends TestCase
{
    /**
     * @brief A 403 on /dl/file is written to the download channel.
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function testLogsForbiddenDeliveryResponse(): void
    {
        $recording = new DownloadRecordingLogger();
        $subscriber = new DownloadHttpErrorSubscriber(new DownloadHttpErrorLogger($recording));
        $request = Request::create('/dl/file/42');
        $request->attributes->set('_route', 'download_delivery_file');
        $request->attributes->set('id', 42);
        $event = new ResponseEvent(
            $this->createMock(HttpKernelInterface::class),
            $request,
            HttpKernelInterface::MAIN_REQUEST,
            new Response('grant_invalid', 403),
        );

        $subscriber->onKernelResponse($event);

        self::assertCount(1, $recording->records);
        self::assertSame(403, $recording->records[0]['context']['http_status']);
        self::assertSame('download_delivery_file', $recording->records[0]['context']['route']);
        self::assertSame(42, $recording->records[0]['context']['resource_id']);
        self::assertSame('grant_invalid', $recording->records[0]['context']['error_body']);
    }

    /**
     * @brief Selection ZIP JSON 409 is logged; files listing 404 is ignored.
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function testLogsSelectionZipConflictAndIgnoresFilesIndex(): void
    {
        $recording = new DownloadRecordingLogger();
        $subscriber = new DownloadHttpErrorSubscriber(new DownloadHttpErrorLogger($recording));
        $kernel = $this->createMock(HttpKernelInterface::class);

        $zipRequest = Request::create('/files/download-selection-zip');
        $zipRequest->attributes->set('_route', 'files_download_selection_zip');
        $subscriber->onKernelResponse(new ResponseEvent(
            $kernel,
            $zipRequest,
            HttpKernelInterface::MAIN_REQUEST,
            new Response('{"status":"error","message":"files.archive.create_failed"}', 409, ['Content-Type' => 'application/json']),
        ));

        $listing = Request::create('/files');
        $listing->attributes->set('_route', 'files_index');
        $subscriber->onKernelResponse(new ResponseEvent(
            $kernel,
            $listing,
            HttpKernelInterface::MAIN_REQUEST,
            new Response('', 404),
        ));

        self::assertCount(1, $recording->records);
        self::assertSame(409, $recording->records[0]['context']['http_status']);
        self::assertSame('files.archive.create_failed', $recording->records[0]['context']['error_body']);
    }

    /**
     * @brief Uncaught access denied on a download route is logged once (exception, not duplicated on response).
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function testExceptionLogMarksRequestSoResponseDoesNotDuplicate(): void
    {
        $recording = new DownloadRecordingLogger();
        $subscriber = new DownloadHttpErrorSubscriber(new DownloadHttpErrorLogger($recording));
        $kernel = $this->createMock(HttpKernelInterface::class);
        $request = Request::create('/files/download/9');
        $request->attributes->set('_route', 'files_download');
        $exception = new AccessDeniedHttpException();
        $subscriber->onKernelException(new ExceptionEvent(
            $kernel,
            $request,
            HttpKernelInterface::MAIN_REQUEST,
            $exception,
        ));
        $subscriber->onKernelResponse(new ResponseEvent(
            $kernel,
            $request,
            HttpKernelInterface::MAIN_REQUEST,
            new Response('', 403),
        ));

        self::assertCount(1, $recording->records);
        self::assertSame('download.http.exception', $recording->records[0]['context']['event']);
        self::assertSame(403, $recording->records[0]['context']['http_status']);
    }

    /**
     * @brief Download logs include the centralized HTTP error id when both fire on the same request.
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function testExceptionLogIncludesHttpErrorIdFromRequest(): void
    {
        $recording = new DownloadRecordingLogger();
        $subscriber = new DownloadHttpErrorSubscriber(new DownloadHttpErrorLogger($recording));
        $request = Request::create('/dl/file/9');
        $request->attributes->set('_route', 'download_delivery_file');
        $request->attributes->set(HttpErrorLoggingSubscriber::REQUEST_ID_ATTRIBUTE, '0123456789abcdef0123456789abcdef');

        $subscriber->onKernelException(new ExceptionEvent(
            $this->createMock(HttpKernelInterface::class),
            $request,
            HttpKernelInterface::MAIN_REQUEST,
            new AccessDeniedHttpException(),
        ));

        self::assertSame('0123456789abcdef0123456789abcdef', $recording->records[0]['context']['http_error_id']);
    }
}
