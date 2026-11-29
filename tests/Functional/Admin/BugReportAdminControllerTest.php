<?php

namespace App\Tests\Functional\Admin;

use App\Controller\Admin\BugReportAdminController;
use App\Entity\BugReport;
use App\Entity\User;
use App\Repository\BugReportRepository;
use App\Service\BugReport\BugReportScreenshotStorage;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

class BugReportAdminControllerTest extends TestCase
{
    private string $screenshotProjectDir;

    protected function setUp(): void
    {
        $this->screenshotProjectDir = sys_get_temp_dir().'/bug-report-phpunit-'.bin2hex(random_bytes(4));
        mkdir($this->screenshotProjectDir.'/var/bug-reports', 0775, true);
    }

    protected function tearDown(): void
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->screenshotProjectDir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $fileInfo) {
            if ($fileInfo->isDir()) {
                rmdir($fileInfo->getPathname());
            } else {
                unlink($fileInfo->getPathname());
            }
        }
        @rmdir($this->screenshotProjectDir);
        parent::tearDown();
    }

    /**
     * @return BugReportScreenshotStorage
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function makeScreenshotStorage(): BugReportScreenshotStorage
    {
        return new BugReportScreenshotStorage($this->screenshotProjectDir);
    }
    /**
     * @brief Ensure admin listing renders existing bug reports.
     * @param void No input parameter.
     * @return void
     * @date 2026-05-06
     * @author Stephane H.
     */
    public function testIndexRendersBugReportList(): void
    {
        $reporter = (new User())->setEmail('reporter@example.com')->setPseudonym('reporter')->setRoles(['ROLE_USER']);
        $this->setUserId($reporter, 3);
        $report = new BugReport($reporter, 'Action', 'Observed', null, 'files_index', '/files', null, 'fr', 'dark', null, null, null, null, null, null, null);

        $repository = $this->createMock(BugReportRepository::class);
        $repository->expects(self::once())
            ->method('findForAdminList')
            ->with('', '', '', null, null, false)
            ->willReturn([$report]);
        $security = $this->createMock(Security::class);
        $csrfTokenManager = $this->createMock(CsrfTokenManagerInterface::class);
        $csrfTokenManager->method('getToken')->willReturn(new CsrfToken('id', 'token'));
        $screenshotStorage = $this->makeScreenshotStorage();
        $controller = new BugReportAdminController($repository, $screenshotStorage, $security, $csrfTokenManager);
        $twig = new Environment(new ArrayLoader([
            'admin/bug_reports/index.html.twig' => '{{ reports|length }}',
        ]));

        $response = $controller->index($twig, Request::create('/admin/bug-reports'));

        self::assertSame('1', (string) $response->getContent());
    }

    /**
     * @brief Ensure status update resolves ticket and persists changes.
     * @param void No input parameter.
     * @return void
     * @date 2026-05-06
     * @author Stephane H.
     */
    public function testUpdateStatusResolvesTicket(): void
    {
        $reporter = (new User())->setEmail('reporter@example.com')->setPseudonym('reporter')->setRoles(['ROLE_USER']);
        $resolver = (new User())->setEmail('admin@example.com')->setPseudonym('admin')->setRoles(['ROLE_ADMIN']);
        $this->setUserId($reporter, 3);
        $this->setUserId($resolver, 1);
        $report = new BugReport($reporter, 'Action', 'Observed', null, 'files_index', '/files', null, 'fr', 'dark', null, null, null, null, null, null, null);

        $repository = $this->createMock(BugReportRepository::class);
        $repository->method('find')->with(10)->willReturn($report);
        $repository->expects(self::once())->method('save')->with($report);
        $security = $this->createMock(Security::class);
        $security->method('getUser')->willReturn($resolver);
        $csrfTokenManager = $this->createMock(CsrfTokenManagerInterface::class);
        $csrfTokenManager->method('isTokenValid')->willReturn(true);
        $screenshotStorage = $this->makeScreenshotStorage();
        $controller = new BugReportAdminController($repository, $screenshotStorage, $security, $csrfTokenManager);

        $response = $controller->updateStatus(Request::create('/admin/bug-reports/10/status', 'POST', [
            '_csrf_token' => 'valid',
            'status' => 'resolved',
        ]), 10);

        self::assertSame(BugReport::STATUS_RESOLVED, $report->getStatus());
        self::assertSame(302, $response->getStatusCode());
    }

    /**
     * @brief Ensure archive is rejected when ticket is not resolved.
     * @param void No input parameter.
     * @return void
     * @date 2026-06-26
     * @author Stephane H.
     */
    public function testArchiveIsRejectedWhenTicketIsNotResolved(): void
    {
        $reporter = (new User())->setEmail('reporter@example.com')->setPseudonym('reporter')->setRoles(['ROLE_USER']);
        $admin = (new User())->setEmail('admin@example.com')->setPseudonym('admin')->setRoles(['ROLE_ADMIN']);
        $this->setUserId($reporter, 3);
        $this->setUserId($admin, 1);
        $report = new BugReport($reporter, 'Action', 'Observed', null, 'files_index', '/files', null, 'fr', 'dark', null, null, null, null, null, null, null);

        $repository = $this->createMock(BugReportRepository::class);
        $repository->method('find')->with(10)->willReturn($report);
        $repository->expects(self::never())->method('save');
        $security = $this->createMock(Security::class);
        $security->method('getUser')->willReturn($admin);
        $csrfTokenManager = $this->createMock(CsrfTokenManagerInterface::class);
        $csrfTokenManager->method('isTokenValid')->willReturn(true);
        $screenshotStorage = $this->makeScreenshotStorage();
        $controller = new BugReportAdminController($repository, $screenshotStorage, $security, $csrfTokenManager);

        $response = $controller->archive(Request::create('/admin/bug-reports/10/archive', 'POST', [
            '_csrf_token' => 'valid',
        ]), 10);

        self::assertSame(302, $response->getStatusCode());
        self::assertFalse($report->isArchived());
    }

    /**
     * @brief Ensure archive persists when ticket is resolved.
     * @param void No input parameter.
     * @return void
     * @date 2026-06-26
     * @author Stephane H.
     */
    public function testArchivePersistsWhenTicketIsResolved(): void
    {
        $reporter = (new User())->setEmail('reporter@example.com')->setPseudonym('reporter')->setRoles(['ROLE_USER']);
        $admin = (new User())->setEmail('admin@example.com')->setPseudonym('admin')->setRoles(['ROLE_ADMIN']);
        $this->setUserId($reporter, 3);
        $this->setUserId($admin, 1);
        $report = new BugReport($reporter, 'Action', 'Observed', null, 'files_index', '/files', null, 'fr', 'dark', null, null, null, null, null, null, null);
        $report->markResolved($admin);

        $repository = $this->createMock(BugReportRepository::class);
        $repository->method('find')->with(10)->willReturn($report);
        $repository->expects(self::once())->method('save')->with($report);
        $security = $this->createMock(Security::class);
        $security->method('getUser')->willReturn($admin);
        $csrfTokenManager = $this->createMock(CsrfTokenManagerInterface::class);
        $csrfTokenManager->method('isTokenValid')->willReturn(true);
        $screenshotStorage = $this->makeScreenshotStorage();
        $controller = new BugReportAdminController($repository, $screenshotStorage, $security, $csrfTokenManager);

        $response = $controller->archive(Request::create('/admin/bug-reports/10/archive', 'POST', [
            '_csrf_token' => 'valid',
            'archive_reason' => 'Done',
        ]), 10);

        self::assertSame(302, $response->getStatusCode());
        self::assertTrue($report->isArchived());
        self::assertSame('Done', $report->getArchiveReason());
    }

    /**
     * @brief Ensure screenshot route returns 404 when file is missing.
     * @param void No input parameter.
     * @return void
     * @date 2026-06-26
     * @author Stephane H.
     */
    public function testScreenshotReturnsNotFoundWhenFileIsMissing(): void
    {
        $reporter = (new User())->setEmail('reporter@example.com')->setPseudonym('reporter')->setRoles(['ROLE_USER']);
        $report = new BugReport($reporter, 'Action', 'Observed', null, 'files_index', '/files', null, 'fr', 'dark', null, null, null, null, null, null, null);
        $this->setBugReportId($report, 10);

        $repository = $this->createMock(BugReportRepository::class);
        $repository->method('find')->with(10)->willReturn($report);
        $screenshotStorage = $this->makeScreenshotStorage();
        $security = $this->createMock(Security::class);
        $csrfTokenManager = $this->createMock(CsrfTokenManagerInterface::class);
        $controller = new BugReportAdminController($repository, $screenshotStorage, $security, $csrfTokenManager);

        $response = $controller->screenshot(10);

        self::assertSame(404, $response->getStatusCode());
    }

    /**
     * @brief Ensure screenshot route streams file when available.
     * @param void No input parameter.
     * @return void
     * @date 2026-06-26
     * @author Stephane H.
     */
    public function testScreenshotStreamsFileWhenAvailable(): void
    {
        $reporter = (new User())->setEmail('reporter@example.com')->setPseudonym('reporter')->setRoles(['ROLE_USER']);
        $report = new BugReport($reporter, 'Action', 'Observed', null, 'files_index', '/files', null, 'fr', 'dark', null, null, null, null, null, null, null);
        $this->setBugReportId($report, 10);
        $report->attachScreenshot('var/bug-reports/10.jpg', 'image/jpeg', 4);

        $absolutePath = $this->screenshotProjectDir.'/var/bug-reports/10.jpg';
        file_put_contents($absolutePath, 'fake');

        $repository = $this->createMock(BugReportRepository::class);
        $repository->method('find')->with(10)->willReturn($report);
        $screenshotStorage = $this->makeScreenshotStorage();
        $security = $this->createMock(Security::class);
        $csrfTokenManager = $this->createMock(CsrfTokenManagerInterface::class);
        $controller = new BugReportAdminController($repository, $screenshotStorage, $security, $csrfTokenManager);

        $response = $controller->screenshot(10);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('image/jpeg', $response->headers->get('Content-Type'));

    }

    /**
     * @brief Set private user identifier for tests.
     * @param User $user Target user object.
     * @param int $id Identifier value.
     * @return void
     * @date 2026-05-06
     * @author Stephane H.
     */
    private function setUserId(User $user, int $id): void
    {
        $reflection = new \ReflectionClass($user);
        $property = $reflection->getProperty('id');
        $property->setAccessible(true);
        $property->setValue($user, $id);
    }

    /**
     * @brief Set private bug report identifier for tests.
     * @param BugReport $report Target bug report.
     * @param int $id Identifier value.
     * @return void
     * @date 2026-06-26
     * @author Stephane H.
     */
    private function setBugReportId(BugReport $report, int $id): void
    {
        $reflection = new \ReflectionClass($report);
        $property = $reflection->getProperty('id');
        $property->setAccessible(true);
        $property->setValue($report, $id);
    }
}
