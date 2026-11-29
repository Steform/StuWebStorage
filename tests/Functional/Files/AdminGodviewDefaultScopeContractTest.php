<?php

declare(strict_types=1);

namespace App\Tests\Functional\Files;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\Admin\AdminGodviewSessionStateService;
use App\Tests\Stub\TestUserProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * @brief Contract and HTTP checks for bare /admin/files session memory and fallback all-users redirect.
 * @date 2026-05-04
 * @author Stephane H.
 */
final class AdminGodviewDefaultScopeContractTest extends WebTestCase
{
    /**
     * @brief Reset in-memory test users between scenarios.
     *
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    protected function tearDown(): void
    {
        TestUserProvider::reset();
        parent::tearDown();
    }

    /**
     * @brief Read repository file contents as a raw string.
     * @param string $relativePath Path relative to repository root.
     * @return string
     * @date 2026-05-04
     * @author Stephane H.
     */
    private function readSource(string $relativePath): string
    {
        $path = dirname(__DIR__, 3).'/'.$relativePath;

        return is_readable($path) ? (string) file_get_contents($path) : '';
    }

    /**
     * @brief FilesController must wire session godview redirect and persistence helpers.
     * @return void
     * @date 2026-05-04
     * @author Stephane H.
     */
    public function testControllerDeclaresGodviewSessionMemoryFlow(): void
    {
        $src = $this->readSource('src/Controller/FilesController.php');

        self::assertStringContainsString(AdminGodviewSessionStateService::class, $src);
        self::assertStringContainsString('maybeRedirectAdminGodviewFromSessionMemory', $src);
        self::assertStringContainsString('persistAdminGodviewStateFromViewData', $src);
        self::assertStringContainsString('isAdminGodviewViewScopeQueryOmitted', $src);
    }

    /**
     * @brief Service file must exist with session key and validation API.
     * @return void
     * @date 2026-05-04
     * @author Stephane H.
     */
    public function testAdminGodviewSessionStateServiceFileExists(): void
    {
        $src = $this->readSource('src/Service/Admin/AdminGodviewSessionStateService.php');

        self::assertStringContainsString('admin_godview.last_state', $src);
        self::assertStringContainsString('function isValidRememberedState', $src);
        self::assertStringContainsString('function buildRedirectQueryFromState', $src);
    }

    /**
     * @brief Bare /admin/files with empty session must 302 to all-users scope.
     * @return void
     * @date 2026-05-04
     * @author Stephane H.
     */
    public function testBareAdminFilesRedirectsToAllUsersWhenNoSessionMemory(): void
    {
        $client = static::createClient();
        $this->login($client, $this->requirePersistedUser(['ROLE_ADMIN']));
        $client->request('GET', '/admin/files');
        $response = $client->getResponse();

        self::assertSame(302, $response->getStatusCode());
        $location = (string) $response->headers->get('Location');
        self::assertStringContainsString('admin_view_scope=all', $location);
        self::assertStringContainsString('view_scope=all', $location);
    }

    /**
     * @brief Bare /admin/files must follow remembered owner drilldown when session contains valid state.
     * @return void
     * @date 2026-05-04
     * @author Stephane H.
     */
    public function testBareAdminFilesRedirectsToRememberedSubjectWhenSessionPrimed(): void
    {
        $client = static::createClient();
        $adminUser = $this->requirePersistedUser(['ROLE_ADMIN']);
        $subjectId = (int) $adminUser->getId();
        self::assertGreaterThan(0, $subjectId);
        $this->login($client, $adminUser);

        $session = $client->getSession();
        self::assertNotNull($session);
        /** @var AdminGodviewSessionStateService $godviewState */
        $godviewState = static::getContainer()->get(AdminGodviewSessionStateService::class);
        $godviewState->rememberState($session, 'owner', 'user', $subjectId, $subjectId, null);
        $session->save();

        $client->request('GET', '/admin/files');
        $response = $client->getResponse();

        self::assertSame(302, $response->getStatusCode());
        $location = (string) $response->headers->get('Location');
        self::assertStringContainsString('admin_view_scope=owner', $location);
        self::assertStringContainsString('view_scope=user', $location);
        self::assertStringContainsString('subject_user='.$subjectId, $location);
    }

    /**
     * @brief partial=1 must not trigger session memory redirect (fragment fetch).
     * @return void
     * @date 2026-05-04
     * @author Stephane H.
     */
    public function testPartialAdminFilesDoesNotRedirectForOmittedAdminViewScope(): void
    {
        $client = static::createClient();
        $this->login($client, $this->requirePersistedUser(['ROLE_ADMIN']));
        $client->request('GET', '/admin/files?partial=1');
        $response = $client->getResponse();

        self::assertNotSame(302, $response->getStatusCode(), 'partial=1 must not 302 for bare admin_view_scope omission');
    }

    /**
     * @brief Return one persisted user matching every required role.
     *
     * @param string[] $requiredRoles Required role names stored on the user.
     * @return User
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function requirePersistedUser(array $requiredRoles): User
    {
        /** @var UserRepository $userRepository */
        $userRepository = static::getContainer()->get(UserRepository::class);
        foreach ($userRepository->findAll() as $candidate) {
            $roles = $candidate->getRoles();
            $matches = true;
            foreach ($requiredRoles as $requiredRole) {
                if (!\in_array($requiredRole, $roles, true)) {
                    $matches = false;
                    break;
                }
            }
            if ($matches) {
                return $candidate;
            }
        }

        self::fail('No persisted user with roles: '.implode(', ', $requiredRoles));
    }

    /**
     * @brief Authenticate a detached copy of a persisted user through the test firewall.
     *
     * @param KernelBrowser $client HTTP client.
     * @param User $persisted Persisted account.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function login(KernelBrowser $client, User $persisted): void
    {
        $user = (new User())
            ->setEmail($persisted->getEmail())
            ->setPseudonym($persisted->getPseudonym())
            ->setPassword('test')
            ->setRoles($persisted->getRoles())
            ->setActive(true)
            ->setSetupConfirmed(true)
            ->setTotpEnabled(false);
        $id = new \ReflectionProperty(User::class, 'id');
        $id->setValue($user, $persisted->getId());
        TestUserProvider::register($user);
        $client->loginUser($user, 'main');
    }
}
