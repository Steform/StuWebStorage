<?php

declare(strict_types=1);

namespace App\Controller;

use App\EventSubscriber\HttpErrorLoggingSubscriber;
use App\Service\Http\HttpErrorCatalog;
use App\Service\Http\HttpErrorCriticalFallback;
use App\Service\Http\HttpErrorDiagnostics;
use App\Service\Http\HttpErrorIdGenerator;
use App\Service\Http\HttpErrorPage;
use App\Service\Http\HttpErrorRenderGuard;
use App\Service\Http\SensitiveDataRedactor;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationCredentialsNotFoundException;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @brief Render HTTP error pages for visitors and full diagnostics for administrators.
 * @date 2026-12-06
 * @author Stephane H.
 */
final class HttpErrorController extends AbstractController
{
    /**
     * @brief Build the HTTP error controller.
     * @param HttpErrorCatalog $catalog Status-to-page catalog.
     * @param HttpErrorDiagnostics $diagnostics Administrator diagnostic builder.
     * @param HttpErrorIdGenerator $errorIdGenerator Opaque reference generator.
     * @param TranslatorInterface $translator Translator.
     * @param RequestStack $requestStack Request stack, used to read the original request.
     * @param AuthorizationCheckerInterface $authorizationChecker Role checker for the admin panel.
     * @param SensitiveDataRedactor $sensitiveDataRedactor Secret redactor for retry URLs.
     * @param HttpErrorCriticalFallback $criticalFallback Autonomous page when rendering fails.
     * @param HttpErrorRenderGuard $renderGuard Optional render fault hook for tests.
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function __construct(
        private readonly HttpErrorCatalog $catalog,
        private readonly HttpErrorDiagnostics $diagnostics,
        private readonly HttpErrorIdGenerator $errorIdGenerator,
        private readonly TranslatorInterface $translator,
        private readonly RequestStack $requestStack,
        private readonly AuthorizationCheckerInterface $authorizationChecker,
        private readonly SensitiveDataRedactor $sensitiveDataRedactor,
        private readonly HttpErrorCriticalFallback $criticalFallback,
        private readonly HttpErrorRenderGuard $renderGuard,
    ) {
    }

    /**
     * @brief Render the page for an uncaught throwable.
     * @param \Throwable $exception Exception captured by the kernel.
     * @return Response HTML error page with the resolved status.
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function show(\Throwable $exception): Response
    {
        $statusCode = $exception instanceof HttpExceptionInterface
            ? $exception->getStatusCode()
            : Response::HTTP_INTERNAL_SERVER_ERROR;

        try {
            $page = $this->catalog->resolve($statusCode);
            $request = $this->originalRequest();
            $locale = $this->resolveLocale($request);
            $errorId = $this->resolveErrorId($request);
            $diagnostic = $this->canRenderAdminDiagnostic()
                ? $this->diagnostics->build($exception, $request, $page->statusCode, $errorId)
                : null;

            $this->renderGuard->assertRenderable();

            $response = $this->render('http_error/error.html.twig', [
                'status_code' => $page->statusCode,
                'title' => $this->translator->trans($page->titleKey, [], 'messages', $locale),
                'message' => $this->translator->trans($page->messageKey, [], 'messages', $locale),
                'icon' => $page->icon,
                'actions' => $this->buildActions($page, $request, $locale),
                'show_reference' => $page->showReference,
                'error_id' => $errorId,
                'reference_label' => $this->translator->trans('http_error.reference_label', [], 'messages', $locale),
                'theme' => $this->resolveTheme($request),
                'locale' => $locale,
                'diagnostic' => $diagnostic,
                'diagnostic_labels' => $diagnostic === null ? [] : $this->diagnosticLabels($locale),
            ]);
            $response->setStatusCode($page->statusCode);
            $response->headers->set('Cache-Control', 'private, no-store');

            return $response;
        } catch (\Throwable) {
            return $this->criticalFallback->createResponse($statusCode);
        }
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

    /**
     * @brief Return translated section titles for the administrator panel.
     * @param string $locale Active locale.
     * @return array<string, string>
     * @date 2026-12-06
     * @author Stephane H.
     */
    private function diagnosticLabels(string $locale): array
    {
        $keys = [
            'title',
            'error_id',
            'occurred_at',
            'http_status',
            'http_message',
            'exceptions',
            'exception_class',
            'exception_message',
            'exception_code',
            'exception_location',
            'stack_trace',
            'request',
            'request_method',
            'request_url',
            'request_query',
            'request_body',
            'request_attributes',
            'request_files',
            'request_headers',
            'client_ip',
            'user_agent',
            'routing',
            'route_name',
            'controller',
            'environment',
            'app_env',
            'php_version',
            'symfony_version',
            'locale',
            'user_id',
            'roles',
            'frame_args',
            'cause',
        ];

        $labels = [];
        foreach ($keys as $key) {
            $labels[$key] = $this->translator->trans('http_error.diagnostic.'.$key, [], 'messages', $locale);
        }

        return $labels;
    }

    /**
     * @brief Return the request that failed, not the error sub-request.
     * @param void No input parameter.
     * @return Request Original request when the stack has one.
     * @date 2026-12-06
     * @author Stephane H.
     */
    private function originalRequest(): Request
    {
        return $this->requestStack->getMainRequest()
            ?? $this->requestStack->getCurrentRequest()
            ?? Request::create('/');
    }

    /**
     * @brief Reuse the id assigned before rendering, or generate one for preview routes.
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
     * @brief Build the action buttons allowed for this page.
     * @param HttpErrorPage $page Resolved page.
     * @param Request $request Original request, used for the retry link.
     * @param string $locale Active locale.
     * @return list<array{kind: string, label: string, href: string|null, class: string}>
     * @date 2026-12-06
     * @author Stephane H.
     */
    private function buildActions(HttpErrorPage $page, Request $request, string $locale): array
    {
        $actions = [];
        foreach ($page->actions as $kind) {
            $built = $this->buildAction($kind, $request, $locale);
            if ($built !== null) {
                $actions[] = $built;
            }
        }

        foreach ($actions as $index => $action) {
            $actions[$index]['class'] = $index === 0 ? 'btn btn-primary' : 'btn btn-outline-secondary';
        }

        return $actions;
    }

    /**
     * @brief Build one action, or skip retry when the current URL is not a safe path.
     * @param string $kind Action identifier from the catalog.
     * @param Request $request Original request.
     * @param string $locale Active locale.
     * @return array{kind: string, label: string, href: string|null, class: string}|null
     * @date 2026-12-06
     * @author Stephane H.
     */
    private function buildAction(string $kind, Request $request, string $locale): ?array
    {
        $label = $this->translator->trans('http_error.actions.'.$kind, [], 'messages', $locale);
        $href = match ($kind) {
            HttpErrorCatalog::ACTION_HOME => $this->generateUrl('app_home'),
            HttpErrorCatalog::ACTION_LOGIN => $this->generateUrl('app_login'),
            HttpErrorCatalog::ACTION_RETRY => $this->safeRetryPath($request),
            default => null,
        };

        if ($kind === HttpErrorCatalog::ACTION_RETRY && $href === null) {
            return null;
        }

        return [
            'kind' => $kind,
            'label' => $label,
            'href' => $href,
            'class' => 'btn btn-primary',
        ];
    }

    /**
     * @brief Keep the retry link on a same-origin path.
     * @param Request $request Original request.
     * @return string|null Request URI, or null when it is not a single-slash path.
     * @date 2026-12-06
     * @author Stephane H.
     */
    private function safeRetryPath(Request $request): ?string
    {
        $uri = $request->getRequestUri();
        if (!str_starts_with($uri, '/') || str_starts_with($uri, '//')) {
            return null;
        }

        return $this->sensitiveDataRedactor->redact($uri, 'url');
    }

    /**
     * @brief Read a supported locale from the original request.
     * @param Request $request Original request.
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
     * @brief Read the visitor theme from the original request.
     * @param Request $request Original request.
     * @return string `light` or `dark`.
     * @date 2026-12-06
     * @author Stephane H.
     */
    private function resolveTheme(Request $request): string
    {
        $theme = strtolower(trim((string) $request->attributes->get('app_theme', 'light')));
        if (\in_array($theme, ['light', 'dark'], true)) {
            return $theme;
        }

        return 'light';
    }
}