<?php

declare(strict_types=1);

namespace App\Service\Http;

/**
 * @brief Generate an opaque error reference that carries no request data.
 * @date 2026-12-06
 * @author Stephane H.
 */
final class HttpErrorIdGenerator
{
    /**
     * @brief Generate a new opaque reference.
     * @param void No input parameter.
     * @return string 32 lowercase hexadecimal characters.
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function generate(): string
    {
        return bin2hex(random_bytes(16));
    }
}
