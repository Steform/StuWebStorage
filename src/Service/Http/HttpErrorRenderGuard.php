<?php

declare(strict_types=1);

namespace App\Service\Http;

/**
 * @brief Test hook that simulates a Twig render failure for critical-fallback contracts.
 * @date 2026-12-06
 * @author Stephane H.
 */
final class HttpErrorRenderGuard
{
    /**
     * @brief When true, the next error page render throws before Twig runs.
     */
    public bool $forceRenderFailure = false;

    /**
     * @brief Throw once when a simulated render failure is armed.
     * @param void No input parameter.
     * @return void
     * @throws \RuntimeException When {@see forceRenderFailure} is enabled.
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function assertRenderable(): void
    {
        if (!$this->forceRenderFailure) {
            return;
        }

        $this->forceRenderFailure = false;

        throw new \RuntimeException('http_error.critical.render_simulation');
    }
}