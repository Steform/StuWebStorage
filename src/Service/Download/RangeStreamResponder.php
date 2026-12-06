<?php

declare(strict_types=1);

namespace App\Service\Download;

use App\Service\Audit\DownloadDiagnosticLogger;
use App\Service\Audit\DownloadHttpErrorLogger;
use App\Service\Http\HttpByteRange;
use App\Service\Http\InvalidByteRangeException;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * @brief Build RFC 9110 Range responses for any DownloadResourceInterface.
 * @date 2026-11-02
 * @author Stephane H.
 */
final class RangeStreamResponder
{
    /**
     * @brief Construct responder.
     * @param DownloadDiagnosticLogger $downloadDiagnosticLogger Diagnostic logger.
     * @param DownloadHttpErrorLogger|null $downloadHttpErrorLogger Optional var/log HTTP-error logger for mid-stream faults.
     * @date 2026-11-02
     * @author Stephane H.
     */
    public function __construct(
        private readonly DownloadDiagnosticLogger $downloadDiagnosticLogger,
        private readonly ?DownloadHttpErrorLogger $downloadHttpErrorLogger = null,
    ) {
    }

    /**
     * @brief Build HEAD/GET response for a downloadable resource.
     * @param Request $request HTTP request.
     * @param DownloadResourceInterface $resource Resource to serve.
     * @param array<string, mixed> $diagContext Extra diagnostic context.
     * @param string $disposition Content-Disposition type (attachment or inline).
     * @return Response
     * @date 2026-11-02
     * @author Stephane H.
     */
    public function respond(
        Request $request,
        DownloadResourceInterface $resource,
        array $diagContext = [],
        string $disposition = HeaderUtils::DISPOSITION_ATTACHMENT,
    ): Response {
        $downloadId = is_string($diagContext['downloadId'] ?? null)
            ? (string) $diagContext['downloadId']
            : $this->downloadDiagnosticLogger->newDownloadId();

        try {
            $resource->prepareForDelivery();
        } catch (\RuntimeException $e) {
            $code = $e->getMessage();
            // #region agent log
            @file_put_contents('/var/www/StuWebStorage/.cursor/debug-0d4a6f.log', json_encode([
                'sessionId' => '0d4a6f',
                'runId' => 'pre-fix',
                'hypothesisId' => 'C',
                'location' => 'RangeStreamResponder.php:prepareForDelivery',
                'message' => 'prepareForDelivery failed',
                'data' => [
                    'code' => substr($code, 0, 200),
                    'mapped503' => $code === 'download.index_missing' || $code === 'download.index_corrupt' || $code === 'download.php_int_32',
                    'previous' => $e->getPrevious() !== null ? substr($e->getPrevious()->getMessage(), 0, 200) : '',
                ],
                'timestamp' => (int) round(microtime(true) * 1000),
            ], JSON_UNESCAPED_SLASHES)."\n", FILE_APPEND);
            // #endregion
            if ($code === 'download.index_missing' || $code === 'download.index_corrupt' || $code === 'download.php_int_32') {
                $phase = $code === 'download.index_missing' ? 'index_missing' : 'index_corrupt';
                $this->downloadDiagnosticLogger->log($downloadId, $phase, 'error', array_merge($diagContext, [
                    'httpStatus' => Response::HTTP_SERVICE_UNAVAILABLE,
                    'errorCode' => $code,
                ]));
                $this->downloadHttpErrorLogger?->log('download.http.prepare_failed', Response::HTTP_SERVICE_UNAVAILABLE, [
                    'error_code' => $code,
                    'download_id' => $downloadId,
                    'resource_kind' => (string) ($diagContext['extra']['resource_kind'] ?? ''),
                ], $e);

                return new Response('', Response::HTTP_SERVICE_UNAVAILABLE);
            }
            throw $e;
        }

        $size = $resource->getSize();
        $etag = $resource->getStrongEtag();
        $lastModified = $resource->getLastModified();
        $supportsRanges = $resource->supportsRanges() && $size > 0;

        if ($this->ifNoneMatchSatisfied($request, $etag)) {
            $response = new Response('', Response::HTTP_NOT_MODIFIED);
            $this->applyCommonHeaders($response, $resource, $etag, $lastModified, $supportsRanges, false, $disposition);

            return $response;
        }

        if ($this->ifMatchFailed($request, $etag)) {
            return new Response('', Response::HTTP_PRECONDITION_FAILED);
        }

        $byteRange = null;
        $rangeHeader = $request->headers->get('Range');
        $ifRange = $request->headers->get('If-Range');
        $honorRange = $supportsRanges && $rangeHeader !== null && $rangeHeader !== '';

        if ($honorRange && $ifRange !== null && $ifRange !== '' && !$this->ifRangeMatches($ifRange, $etag, $lastModified)) {
            $honorRange = false;
        }

        if ($honorRange) {
            try {
                $byteRange = HttpByteRange::parseHeader($rangeHeader, $size);
            } catch (InvalidByteRangeException) {
                $this->downloadDiagnosticLogger->log($downloadId, 'range_invalid', 'error', array_merge($diagContext, [
                    'httpStatus' => Response::HTTP_REQUESTED_RANGE_NOT_SATISFIABLE,
                    'errorCode' => 'range_invalid',
                    'bytesTotal' => $size,
                    'extra' => $this->deliveryExtra($diagContext, [
                        'range' => substr((string) $rangeHeader, 0, 128),
                    ]),
                ]));

                return new Response('', Response::HTTP_REQUESTED_RANGE_NOT_SATISFIABLE, [
                    'Content-Range' => 'bytes */'.$size,
                    'Accept-Ranges' => 'bytes',
                    'ETag' => $etag,
                    'Cache-Control' => 'private, no-transform, no-store',
                    'X-Accel-Buffering' => 'no',
                ]);
            }
        }

        $isPartial = $byteRange !== null;
        $status = $isPartial ? Response::HTTP_PARTIAL_CONTENT : Response::HTTP_OK;
        $start = $isPartial ? $byteRange->getStart() : 0;
        $length = $isPartial ? $byteRange->getLength() : $size;

        $this->downloadDiagnosticLogger->log(
            $downloadId,
            $isPartial ? 'stream_range' : 'stream_start',
            'ok',
            array_merge($diagContext, [
                'bytesTotal' => $size,
                'httpStatus' => $status,
                'extra' => $this->deliveryExtra($diagContext, [
                    'range_start' => $start,
                    'range_end' => $start + max(0, $length) - 1,
                    'is_resume' => $start > 0 ? 1 : 0,
                ]),
            ]),
        );

        if ($request->isMethod('HEAD')) {
            $response = new Response('', $status);
            $this->applyCommonHeaders($response, $resource, $etag, $lastModified, $supportsRanges, true, $disposition);
            if ($isPartial && $byteRange !== null) {
                $response->headers->set('Content-Range', $byteRange->contentRangeHeader());
                $response->headers->set('Content-Length', (string) $byteRange->getLength());
            } else {
                $response->headers->set('Content-Length', (string) $size);
            }

            return $response;
        }

        $startedAt = microtime(true);
        $bytesSent = 0;
        $aborted = false;
        $devRateBytesPerSec = $this->resolveDevDownloadRateBytesPerSec();

        $response = new StreamedResponse(function () use (
            $resource,
            $start,
            $length,
            $downloadId,
            $diagContext,
            $size,
            $status,
            $startedAt,
            $devRateBytesPerSec,
            &$bytesSent,
            &$aborted,
        ): void {
            @set_time_limit(0);
            @ignore_user_abort(false);
            if (function_exists('session_write_close') && session_status() === PHP_SESSION_ACTIVE) {
                @session_write_close();
            }
            while (ob_get_level() > 0) {
                @ob_end_flush();
            }

            try {
                if ($length < 1) {
                    return;
                }
                if (connection_aborted()) {
                    $aborted = true;
                    throw new \RuntimeException('download.client_aborted');
                }
                $resource->readRange($start, $length, function (string $chunk) use (&$bytesSent, &$aborted, $devRateBytesPerSec): void {
                    $this->emitChunk($chunk, $bytesSent, $aborted, $devRateBytesPerSec);
                });
            } catch (\Throwable $e) {
                if ($e->getMessage() === 'download.client_aborted') {
                    $aborted = true;
                } else {
                    // #region agent log
                    @file_put_contents('/var/www/StuWebStorage/.cursor/debug-0d4a6f.log', json_encode([
                        'sessionId' => '0d4a6f',
                        'runId' => 'pre-fix',
                        'hypothesisId' => 'D',
                        'location' => 'RangeStreamResponder.php:stream',
                        'message' => 'stream callback failed',
                        'data' => [
                            'class' => $e::class,
                            'error' => substr($e->getMessage(), 0, 400),
                            'file' => basename($e->getFile()),
                            'line' => $e->getLine(),
                            'bytesSent' => $bytesSent,
                            'start' => $start,
                            'length' => $length,
                        ],
                        'timestamp' => (int) round(microtime(true) * 1000),
                    ], JSON_UNESCAPED_SLASHES)."\n", FILE_APPEND);
                    // #endregion
                    $this->downloadDiagnosticLogger->log($downloadId, 'stream_failed', 'error', array_merge($diagContext, [
                        'bytesTotal' => $size,
                        'bytesSent' => $bytesSent,
                        'httpStatus' => $status,
                        'errorCode' => 'stream_failed',
                        'errorMessage' => substr($e->getMessage(), 0, 400),
                        'durationMs' => (int) round((microtime(true) - $startedAt) * 1000),
                        'extra' => $this->deliveryExtra($diagContext, [
                            'range_start' => $start,
                            'range_end' => $start + max(0, $length) - 1,
                            'client_aborted' => 0,
                            'is_resume' => $start > 0 ? 1 : 0,
                        ]),
                    ]));
                    $this->downloadHttpErrorLogger?->log('download.http.stream_failed', $status, [
                        'download_id' => $downloadId,
                        'bytes_sent' => $bytesSent,
                        'bytes_total' => $size,
                        'resource_kind' => (string) ($diagContext['extra']['resource_kind'] ?? ''),
                    ], $e);

                    return;
                }
            }

            $phase = $aborted ? 'stream_abort' : 'stream_end';
            $this->downloadDiagnosticLogger->log($downloadId, $phase, $aborted ? 'error' : 'ok', array_merge($diagContext, [
                'bytesTotal' => $size,
                'bytesSent' => $bytesSent,
                'httpStatus' => $status,
                'durationMs' => (int) round((microtime(true) - $startedAt) * 1000),
                'extra' => $this->deliveryExtra($diagContext, [
                    'range_start' => $start,
                    'range_end' => $start + max(0, $length) - 1,
                    'client_aborted' => $aborted ? 1 : 0,
                    'is_resume' => $start > 0 ? 1 : 0,
                ]),
            ]));
            if ($aborted) {
                $this->downloadHttpErrorLogger?->log('download.http.stream_abort', $status, [
                    'download_id' => $downloadId,
                    'bytes_sent' => $bytesSent,
                    'bytes_total' => $size,
                    'resource_kind' => (string) ($diagContext['extra']['resource_kind'] ?? ''),
                ]);
            }
        }, $status);

        $this->applyCommonHeaders($response, $resource, $etag, $lastModified, $supportsRanges, true, $disposition);
        if ($isPartial && $byteRange !== null) {
            $response->headers->set('Content-Range', $byteRange->contentRangeHeader());
            $response->headers->set('Content-Length', (string) $byteRange->getLength());
        } else {
            $response->headers->set('Content-Length', (string) $size);
        }

        return $response;
    }

    /**
     * @brief Merge caller diagnostic extra with the fields of the current byte window.
     * @param array<string, mixed> $diagContext Diagnostic context from the controller.
     * @param array<string, mixed> $fields Fields for this event.
     * @return array<string, mixed>
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function deliveryExtra(array $diagContext, array $fields): array
    {
        $extra = [];
        if (isset($diagContext['extra']) && is_array($diagContext['extra'])) {
            foreach ($diagContext['extra'] as $key => $value) {
                if (is_string($key) && (is_scalar($value) || $value === null)) {
                    $extra[$key] = $value;
                }
            }
        }
        if (!isset($extra['jti']) && isset($diagContext['jti']) && is_scalar($diagContext['jti'])) {
            $extra['jti'] = (string) $diagContext['jti'];
        }
        foreach ($fields as $key => $value) {
            $extra[$key] = $value;
        }

        return $extra;
    }

    /**
     * @brief Echo one plaintext chunk and stop as soon as the client disconnects.
     * @param string $chunk Plaintext piece.
     * @param int $bytesSent Bytes already echoed, updated in place.
     * @param bool $aborted Whether the client has gone, updated in place.
     * @param int $devRateBytesPerSec Apache dev throttle (0 = unlimited).
     * @return void
     * @throws \RuntimeException When the client aborted (`download.client_aborted`).
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function emitChunk(string $chunk, int &$bytesSent, bool &$aborted, int $devRateBytesPerSec = 0): void
    {
        if ($aborted) {
            throw new \RuntimeException('download.client_aborted');
        }
        if ($chunk === '') {
            return;
        }

        $offset = 0;
        $total = strlen($chunk);
        while ($offset < $total) {
            if (connection_aborted()) {
                $aborted = true;
                throw new \RuntimeException('download.client_aborted');
            }
            $piece = substr($chunk, $offset, 65536);
            echo $piece;
            $pieceLen = strlen($piece);
            $bytesSent += $pieceLen;
            if ($devRateBytesPerSec > 0 && $pieceLen > 0) {
                usleep((int) round($pieceLen * 1_000_000 / $devRateBytesPerSec));
            }
            if (function_exists('flush')) {
                @flush();
            }
            $offset += $pieceLen;
            if (connection_aborted()) {
                $aborted = true;
                throw new \RuntimeException('download.client_aborted');
            }
        }
    }

    /**
     * @brief Resolve Apache dev throttle (B/s) for /dl/* after mod_rewrite to index.php.
     * @return int Bytes per second (0 = unlimited).
     * @date 2026-11-29
     * @author Stephane H.
     */
    private function resolveDevDownloadRateBytesPerSec(): int
    {
        foreach (['DOWNLOAD_DEV_RATE_BYTES_PER_SEC', 'REDIRECT_DOWNLOAD_DEV_RATE_BYTES_PER_SEC'] as $key) {
            $raw = $_SERVER[$key] ?? null;
            if ($raw === null || $raw === '' || !is_numeric($raw)) {
                continue;
            }

            return (int) $raw;
        }

        return 0;
    }

    /**
     * @brief Apply shared response headers.
     * @param Response $response Response object.
     * @param DownloadResourceInterface $resource Resource.
     * @param string $etag Strong ETag.
     * @param \DateTimeImmutable $lastModified Last-Modified.
     * @param bool $supportsRanges Whether Accept-Ranges: bytes.
     * @param bool $withDisposition Whether to set Content-Disposition.
     * @param string $disposition attachment or inline.
     * @return void
     * @date 2026-11-02
     * @author Stephane H.
     */
    private function applyCommonHeaders(
        Response $response,
        DownloadResourceInterface $resource,
        string $etag,
        \DateTimeImmutable $lastModified,
        bool $supportsRanges,
        bool $withDisposition,
        string $disposition,
    ): void {
        $response->headers->set('Content-Type', $resource->getMimeType());
        $response->headers->set('ETag', $etag);
        $response->headers->set('Last-Modified', $lastModified->setTimezone(new \DateTimeZone('GMT'))->format('D, d M Y H:i:s').' GMT');
        $response->headers->set('Cache-Control', 'private, no-transform, no-store');
        $response->headers->set('X-Accel-Buffering', 'no');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Accept-Ranges', $supportsRanges ? 'bytes' : 'none');

        if ($withDisposition) {
            $fileName = $resource->getFileName();
            $fallback = preg_replace('/[^A-Za-z0-9._-]+/', '_', $fileName) ?: 'download.bin';
            $mode = $disposition === HeaderUtils::DISPOSITION_INLINE
                ? HeaderUtils::DISPOSITION_INLINE
                : HeaderUtils::DISPOSITION_ATTACHMENT;
            $response->headers->set(
                'Content-Disposition',
                HeaderUtils::makeDisposition($mode, $fileName, $fallback),
            );
        }
    }

    /**
     * @brief Whether If-None-Match matches the current ETag.
     * @param Request $request HTTP request.
     * @param string $etag Current ETag.
     * @return bool
     * @date 2026-11-02
     * @author Stephane H.
     */
    private function ifNoneMatchSatisfied(Request $request, string $etag): bool
    {
        $header = $request->headers->get('If-None-Match');
        if ($header === null || $header === '') {
            return false;
        }
        if (trim($header) === '*') {
            return true;
        }

        foreach (explode(',', $header) as $part) {
            if (trim($part) === $etag) {
                return true;
            }
        }

        return false;
    }

    /**
     * @brief Whether If-Match failed (resource changed).
     * @param Request $request HTTP request.
     * @param string $etag Current ETag.
     * @return bool
     * @date 2026-11-02
     * @author Stephane H.
     */
    private function ifMatchFailed(Request $request, string $etag): bool
    {
        $header = $request->headers->get('If-Match');
        if ($header === null || $header === '') {
            return false;
        }
        if (trim($header) === '*') {
            return false;
        }
        foreach (explode(',', $header) as $part) {
            if (trim($part) === $etag) {
                return false;
            }
        }

        return true;
    }

    /**
     * @brief Whether If-Range matches current validators.
     * @param string $ifRange If-Range header value.
     * @param string $etag Current ETag.
     * @param \DateTimeImmutable $lastModified Last-Modified.
     * @return bool
     * @date 2026-11-02
     * @author Stephane H.
     */
    private function ifRangeMatches(string $ifRange, string $etag, \DateTimeImmutable $lastModified): bool
    {
        $trimmed = trim($ifRange);
        if ($trimmed === $etag) {
            return true;
        }
        $ts = strtotime($trimmed);
        if ($ts === false) {
            return false;
        }

        return $ts >= $lastModified->getTimestamp();
    }
}
