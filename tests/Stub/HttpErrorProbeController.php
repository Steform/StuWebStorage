<?php

declare(strict_types=1);

namespace App\Tests\Stub;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * @brief Test-only route that raises a chosen HTTP error. Not registered outside the test environment.
 * @date 2026-12-06
 * @author Stephane H.
 */
final class HttpErrorProbeController
{
    /**
     * @brief Raise the requested status, or a plain runtime exception when the code is 0.
     * @param int $code HTTP status to raise. Zero raises a runtime exception.
     * @return Response Never returned.
     * @date 2026-12-06
     * @author Stephane H.
     */
    #[Route('/_test/http-error/{code}', name: 'test_http_error_probe', requirements: ['code' => '\d+'], methods: ['GET'])]
    public function raise(int $code): Response
    {
        if ($code === 0) {
            throw new \RuntimeException('http_error.probe.runtime');
        }

        throw new HttpException($code, 'http_error.probe.http');
    }

    /**
     * @brief Raise an HTTP error chained with a previous runtime cause.
     * @return Response Never returned.
     * @date 2026-12-06
     * @author Stephane H.
     */
    #[Route('/_test/http-error/chain', name: 'test_http_error_chain', methods: ['GET'])]
    public function chained(): Response
    {
        $previous = new \RuntimeException('http_error.probe.inner_cause');
        throw new HttpException(Response::HTTP_INTERNAL_SERVER_ERROR, 'http_error.probe.outer_http', $previous);
    }

    /**
     * @brief Raise an error whose message embeds a DSN-like connection string.
     * @return Response Never returned.
     * @date 2026-12-06
     * @author Stephane H.
     */
    #[Route('/_test/http-error/secret-message', name: 'test_http_error_secret_message', methods: ['GET'])]
    public function secretMessage(): Response
    {
        throw new HttpException(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            'probe failed for mysql://db_user:db_pass@127.0.0.1/main',
        );
    }
}
