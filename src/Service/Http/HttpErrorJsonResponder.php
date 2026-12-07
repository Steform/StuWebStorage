<?php

declare(strict_types=1);

namespace App\Service\Http;

use App\EventSubscriber\HttpErrorLoggingSubscriber;
use App\Service\Infrastructure\DatabaseConnectionGuardian;
use App\Service\Infrastructure\RuntimePermissionFailure;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationCredentialsNotFoundException;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @brief Build JSON HTTP error payloads with the same public and admin rules as the HTML page.
 * @date 2026-12-06
 * @author Stephane H.
 */
final class HttpErrorJsonResponder
{
    /**
     * @brief Build the JSON error responder.
     * @param HttpErrorCatalog $catalog Status-to-page catalog.
     * @param HttpErrorDiagnostics $diagnostics Administrator diagnostic builder.
     * @param HttpErrorIdGenerator $errorIdGenerator Opaque identifier generator.
     * @param TranslatorInterface $translator Translator.
     * @param AuthorizationCheckerInterface $authorizationChecker Role checker for diagnostics.
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function __construct(
        private readonly HttpErrorCatalog $catalog,
        private readonly HttpErrorDiagnostics $diagnostics,
        private readonly HttpErrorIdGenerator $errorIdGenerator,
        private readonly TranslatorInterface $translator,
        private readonly AuthorizationCheckerInterface $authorizationChecker,
    ) {
    }

    /**
     * @brief Create a JSON error response for XHR and API clients.
     * @param \Throwable $exception Captured throwable.
     * @param Request $request Original failed request.
     * @return JsonResponse JSON payload with the HTTP-ERR contract.
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function createResponse(\Throwable $exception, Request $request): JsonResponse
    {
        $statusCode = $this->resolveStatusCode($exception);
        $page = $this->catalog->resolve($statusCode);
        $locale = $this->resolveLocale($request);
        $errorId = $this->resolveErrorId($request);

        $payload = [
            'status' => 'error',
            'code' => $page->statusCode,
            'message' => $this->resolvePublicMessage($exception, $page, $locale, $statusCode),
        ];
        if ($page->showReference) {
            $payload['error_id'] = $errorId;
        }
        if ($this->canRenderAdminDiagnostic()) {
            $payload['diagnostic'] = $this->diagnostics->build($exception, $request, $page->statusCode, $errorId);
        }

        $response = new JsonResponse($payload, $page->statusCode);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    /**
     * @brief Whether the client asked for JSON (XHR or Accept).
     * @param Request $request HTTP request.
     * @return bool
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function wantsJson(Request $request): bool
    {
        if (strtolower((string) $request->headers->get('X-Requested-With')) === 'xmlhttprequest') {
            return true;
        }

        return str_contains((string) $request->headers->get('Accept', ''), 'application/json');
    }

    /**
     * @brief Resolve the HTTP status that should be sent to the client.
     * @param \Throwable $exception Captured throwable.
     * @return int
     * @date 2026-12-06
     * @author Stephane H.
     */
    private function resolveStatusCode(\Throwable $exception): int
    {
        if ($exception instanceof HttpExceptionInterface) {
            return $exception->getStatusCode();
        }
        if (DatabaseConnectionGuardian::matches($exception)) {
            return Response::HTTP_SERVICE_UNAVAILABLE;
        }

        return Response::HTTP_INTERNAL_SERVER_ERROR;
    }

    /**
     * @brief Resolve the translated public message for this failure.
     * @param \Throwable $exception Captured throwable.
     * @param HttpErrorPage $page Resolved public page.
     * @param string $locale Active locale.
     * @param int $statusCode Raw status before catalog normalization.
     * @return string
     * @date 2026-12-06
     * @author Stephane H.
     */
    private function resolvePublicMessage(\Throwable $exception, HttpErrorPage $page, string $locale, int $statusCode): string
    {
        if (RuntimePermissionFailure::matches($exception)) {
            return $this->translator->trans(RuntimePermissionFailure::FLASH_KEY, [], 'messages', $locale);
        }
        if (DatabaseConnectionGuardian::matches($exception)) {
            return $this->translator->trans(
                DatabaseConnectionGuardian::FLASH_KEY,
                ['%status%' => (string) $statusCode],
                'messages',
                $locale,
            );
        }

        return $this->translator->trans($page->messageKey, [], 'messages', $locale);
    }

    /**
     * @brief Reuse the id assigned before rendering, or generate one for edge routes.
     * @param Request $request Original failed request.
     * @return string Opaque error identifier.
     * @date 2026-12-06
     * @author Stephane H.
     */
    private function resolveErrorId(Request $request): string
    {
        $existing = $request->attributes->get(HttpErrorLoggingSubscriber::REQUEST_ID_ATTRIBUTE);
        if (is_string($existing) && $existing !== '') {
            return $existing;
        }

        return $this->errorIdGenerator->generate();
    }

    /**
     * @brief Read a supported locale from the request.
     * @param Request $request HTTP request.
     * @return string Two-letter locale.
     * @date 2026-12-06
     * @author Stephane H.
     */
    private function resolveLocale(Request $request): string
    {
        $locale = strtolower(substr($request->getLocale(), 0, 2));
        if (\in_array($locale, ['fr', 'en', 'de', 'lt', 'no'], true)) {
            return $locale;
        }

        return 'en';
    }

    /**
     * @brief Decide whether the administrator diagnostic may be built server-side.
     * @param void No input parameter.
     * @return bool True only when ROLE_ADMIN is granted.
     * @date 2026-12-06
     * @author Stephane H.
     */
    private function canRenderAdminDiagnostic(): bool
    {
        try {
            return $this->authorizationChecker->isGranted('ROLE_ADMIN');
        } catch (AuthenticationCredentialsNotFoundException) {
            return false;
        } catch (\Throwable) {
            return false;
        }
    }
}