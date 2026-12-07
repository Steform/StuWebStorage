<?php

declare(strict_types=1);

namespace App\Service\Http;

use Symfony\Component\HttpFoundation\Response;

/**
 * @brief Serve the static critical HTTP error page when Twig or the error controller fails.
 * @date 2026-12-06
 * @author Stephane H.
 */
final class HttpErrorCriticalFallback
{
    private const STATUS_PLACEHOLDER = '__HTTP_STATUS__';

    private const EMBEDDED_HTML = <<<'HTML'
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>StuWebStorage | __HTTP_STATUS__</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <link href="/css/http-error.css" rel="stylesheet">
</head>
<body class="bg-light text-dark theme-light">
    <header class="http-error-page__brand text-center py-4">
        <span class="d-inline-flex align-items-center gap-2 fw-semibold text-body-secondary">
            <i class="bi bi-cloud-arrow-up-fill text-primary" aria-hidden="true"></i>
            <span>StuWebStorage</span>
        </span>
    </header>
    <main class="http-error-page container" data-http-error-critical-fallback data-http-error-status="__HTTP_STATUS__">
        <section class="http-error-page__card card border-0 shadow-sm mx-auto">
            <div class="card-body text-center p-4 p-md-5">
                <div class="http-error-page__icon mb-3" aria-hidden="true">
                    <i class="bi bi-exclamation-triangle"></i>
                </div>
                <p class="http-error-page__code mb-2">__HTTP_STATUS__</p>
                <h1 class="h3 mb-3">Something went wrong</h1>
                <p class="text-body-secondary mb-4">The request could not be completed. You can try again in a moment.</p>
                <div class="d-flex flex-wrap justify-content-center gap-2">
                    <a class="btn btn-primary" href="/">Back to home</a>
                </div>
            </div>
        </section>
    </main>
</body>
</html>
HTML;

    /**
     * @brief Build the critical fallback responder.
     * @param string $projectDir Kernel project directory.
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function __construct(
        private readonly string $projectDir,
    ) {
    }

    /**
     * @brief Return the autonomous HTML page with the original HTTP status when possible.
     * @param int $statusCode Status from the primary error, or 500 when invalid.
     * @return Response Public HTML without diagnostics.
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function createResponse(int $statusCode): Response
    {
        $resolvedStatus = ($statusCode >= 400 && $statusCode <= 599) ? $statusCode : Response::HTTP_INTERNAL_SERVER_ERROR;
        $html = str_replace(self::STATUS_PLACEHOLDER, (string) $resolvedStatus, $this->loadTemplate());

        $response = new Response($html, $resolvedStatus);
        $response->headers->set('Content-Type', 'text/html; charset=UTF-8');
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    /**
     * @brief Read the static fallback file, or use the embedded minimal page.
     * @param void No input parameter.
     * @return string HTML template containing the status placeholder.
     * @date 2026-12-06
     * @author Stephane H.
     */
    private function loadTemplate(): string
    {
        $path = $this->projectDir.'/public/http-error-fallback.html';
        if (!is_readable($path)) {
            return self::EMBEDDED_HTML;
        }

        $contents = file_get_contents($path);
        if (!is_string($contents) || $contents === '') {
            return self::EMBEDDED_HTML;
        }

        return $contents;
    }
}