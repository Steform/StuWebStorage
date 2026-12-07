<?php

declare(strict_types=1);

namespace App\Service\Http;

/**
 * @brief Public HTTP error page definition for one status code.
 * @date 2026-12-06
 * @author Stephane H.
 */
final class HttpErrorPage
{
    /**
     * @brief Build one public error page definition.
     * @param int $statusCode HTTP status sent to the client.
     * @param string $titleKey Translation key for the public title.
     * @param string $messageKey Translation key for the public message.
     * @param string $icon Bootstrap Icons class, without the `bi` prefix.
     * @param list<string> $actions Action identifiers in display order.
     * @param bool $showReference Whether the opaque support reference is shown.
     * @param bool $fallback Whether this is the generic page for an unlisted code.
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function __construct(
        public readonly int $statusCode,
        public readonly string $titleKey,
        public readonly string $messageKey,
        public readonly string $icon,
        public readonly array $actions,
        public readonly bool $showReference,
        public readonly bool $fallback,
    ) {
    }
}
