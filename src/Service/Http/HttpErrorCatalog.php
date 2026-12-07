<?php

declare(strict_types=1);

namespace App\Service\Http;

/**
 * @brief Map an HTTP status to the public error page, or to the safe fallback.
 * @date 2026-12-06
 * @author Stephane H.
 */
final class HttpErrorCatalog
{
    public const ACTION_HOME = 'home';

    public const ACTION_BACK = 'back';

    public const ACTION_RETRY = 'retry';

    public const ACTION_LOGIN = 'login';

    /**
     * @var list<int>
     */
    public const DEDICATED_STATUS_CODES = [
        400,
        401,
        403,
        404,
        405,
        408,
        409,
        413,
        418,
        422,
        429,
        500,
        501,
        502,
        503,
        504,
    ];

    /**
     * @brief Resolve the public page for a status code.
     * @param int $statusCode HTTP status. Values outside 400–599 become the dedicated 500 page.
     * @return HttpErrorPage Page definition. The status on the page is the one to send.
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function resolve(int $statusCode): HttpErrorPage
    {
        $dedicated = $this->dedicated($statusCode);
        if ($dedicated instanceof HttpErrorPage) {
            return $dedicated;
        }

        if ($statusCode >= 500 && $statusCode <= 599) {
            return $this->fallback($statusCode, true);
        }

        if ($statusCode >= 400 && $statusCode <= 499) {
            return $this->fallback($statusCode, false);
        }

        return $this->dedicated(500) ?? $this->fallback(500, true);
    }

    /**
     * @brief Build the dedicated page for a catalogued status.
     * @param int $statusCode Catalogued HTTP status.
     * @return HttpErrorPage|null Null when the status has no dedicated copy.
     * @date 2026-12-06
     * @author Stephane H.
     */
    private function dedicated(int $statusCode): ?HttpErrorPage
    {
        $actions = match ($statusCode) {
            400, 403, 404, 405, 501 => [self::ACTION_HOME, self::ACTION_BACK],
            401 => [self::ACTION_LOGIN, self::ACTION_HOME],
            408, 500, 502, 503, 504 => [self::ACTION_RETRY, self::ACTION_HOME],
            409, 413, 422 => [self::ACTION_BACK, self::ACTION_HOME],
            418, 429 => [self::ACTION_HOME],
            default => null,
        };

        if ($actions === null) {
            return null;
        }

        return new HttpErrorPage(
            statusCode: $statusCode,
            titleKey: 'http_error.codes.'.$statusCode.'.title',
            messageKey: 'http_error.codes.'.$statusCode.'.message',
            icon: $this->iconFor($statusCode),
            actions: $actions,
            showReference: $statusCode >= 500,
            fallback: false,
        );
    }

    /**
     * @brief Build the generic page used for a status that has no dedicated copy.
     * @param int $statusCode Real HTTP status to keep on the response.
     * @param bool $serverError True for the 5xx family.
     * @return HttpErrorPage Fallback page definition.
     * @date 2026-12-06
     * @author Stephane H.
     */
    private function fallback(int $statusCode, bool $serverError): HttpErrorPage
    {
        $family = $serverError ? 'server' : 'client';

        return new HttpErrorPage(
            statusCode: $statusCode,
            titleKey: 'http_error.fallback.'.$family.'.title',
            messageKey: 'http_error.fallback.'.$family.'.message',
            icon: $serverError ? 'exclamation-octagon' : 'exclamation-circle',
            actions: $serverError
                ? [self::ACTION_RETRY, self::ACTION_HOME]
                : [self::ACTION_HOME, self::ACTION_BACK],
            showReference: $serverError,
            fallback: true,
        );
    }

    /**
     * @brief Pick the Bootstrap icon name for a dedicated status.
     * @param int $statusCode Catalogued HTTP status.
     * @return string Icon name without the `bi` prefix.
     * @date 2026-12-06
     * @author Stephane H.
     */
    private function iconFor(int $statusCode): string
    {
        return match ($statusCode) {
            400 => 'exclamation-triangle',
            401 => 'person-lock',
            403 => 'shield-lock',
            404 => 'search',
            405 => 'sign-stop',
            408 => 'hourglass',
            409 => 'arrow-left-right',
            413 => 'file-earmark-zip',
            418 => 'cup-hot',
            422 => 'clipboard-x',
            429 => 'speedometer2',
            501 => 'slash-circle',
            502 => 'wifi-off',
            503 => 'tools',
            504 => 'clock-history',
            default => 'exclamation-octagon',
        };
    }
}
