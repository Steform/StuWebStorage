<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Http;

use App\Service\Http\HttpErrorCatalog;
use PHPUnit\Framework\TestCase;

/**
 * @brief Unit tests for the public HTTP error catalog.
 * @date 2026-12-06
 * @author Stephane H.
 */
final class HttpErrorCatalogTest extends TestCase
{
    /**
     * @brief Each listed status has its own copy, actions, and reference rule.
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function testDedicatedPagesMatchThePublicContract(): void
    {
        $catalog = new HttpErrorCatalog();
        $expectedActions = [
            400 => [HttpErrorCatalog::ACTION_HOME, HttpErrorCatalog::ACTION_BACK],
            401 => [HttpErrorCatalog::ACTION_LOGIN, HttpErrorCatalog::ACTION_HOME],
            403 => [HttpErrorCatalog::ACTION_HOME, HttpErrorCatalog::ACTION_BACK],
            404 => [HttpErrorCatalog::ACTION_HOME, HttpErrorCatalog::ACTION_BACK],
            405 => [HttpErrorCatalog::ACTION_HOME, HttpErrorCatalog::ACTION_BACK],
            408 => [HttpErrorCatalog::ACTION_RETRY, HttpErrorCatalog::ACTION_HOME],
            409 => [HttpErrorCatalog::ACTION_BACK, HttpErrorCatalog::ACTION_HOME],
            413 => [HttpErrorCatalog::ACTION_BACK, HttpErrorCatalog::ACTION_HOME],
            418 => [HttpErrorCatalog::ACTION_HOME],
            422 => [HttpErrorCatalog::ACTION_BACK, HttpErrorCatalog::ACTION_HOME],
            429 => [HttpErrorCatalog::ACTION_HOME],
            500 => [HttpErrorCatalog::ACTION_RETRY, HttpErrorCatalog::ACTION_HOME],
            501 => [HttpErrorCatalog::ACTION_HOME, HttpErrorCatalog::ACTION_BACK],
            502 => [HttpErrorCatalog::ACTION_RETRY, HttpErrorCatalog::ACTION_HOME],
            503 => [HttpErrorCatalog::ACTION_RETRY, HttpErrorCatalog::ACTION_HOME],
            504 => [HttpErrorCatalog::ACTION_RETRY, HttpErrorCatalog::ACTION_HOME],
        ];

        self::assertSame(array_keys($expectedActions), HttpErrorCatalog::DEDICATED_STATUS_CODES);

        $titleKeys = [];
        foreach ($expectedActions as $statusCode => $actions) {
            $page = $catalog->resolve($statusCode);
            self::assertSame($statusCode, $page->statusCode);
            self::assertFalse($page->fallback);
            self::assertSame($actions, $page->actions);
            self::assertSame($statusCode >= 500, $page->showReference);
            self::assertSame('http_error.codes.'.$statusCode.'.title', $page->titleKey);
            $titleKeys[] = $page->titleKey;
        }

        self::assertSame($titleKeys, array_values(array_unique($titleKeys)));
    }

    /**
     * @brief An unlisted 4xx keeps its status on the client fallback, without a reference.
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function testUnlistedClientStatusUsesFallbackWithoutReference(): void
    {
        $page = (new HttpErrorCatalog())->resolve(415);

        self::assertSame(415, $page->statusCode);
        self::assertTrue($page->fallback);
        self::assertFalse($page->showReference);
        self::assertSame(
            [HttpErrorCatalog::ACTION_HOME, HttpErrorCatalog::ACTION_BACK],
            $page->actions,
        );
        self::assertSame('http_error.fallback.client.title', $page->titleKey);
    }

    /**
     * @brief An unlisted 5xx keeps its status on the server fallback and shows a reference.
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function testUnlistedServerStatusUsesFallbackWithReference(): void
    {
        $page = (new HttpErrorCatalog())->resolve(599);

        self::assertSame(599, $page->statusCode);
        self::assertTrue($page->fallback);
        self::assertTrue($page->showReference);
        self::assertSame(
            [HttpErrorCatalog::ACTION_RETRY, HttpErrorCatalog::ACTION_HOME],
            $page->actions,
        );
    }

    /**
     * @brief A status that is not an HTTP error becomes the dedicated 500 page.
     * @return void
     * @date 2026-12-06
     * @author Stephane H.
     */
    public function testStatusOutsideErrorRangeBecomesDedicatedServerError(): void
    {
        $page = (new HttpErrorCatalog())->resolve(200);

        self::assertSame(500, $page->statusCode);
        self::assertFalse($page->fallback);
        self::assertTrue($page->showReference);
    }
}
