<?php

declare(strict_types=1);

namespace App\Tests\Functional\Files;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Tests\Stub\TestUserProvider;
use PHPUnit\Framework\Assert;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * @brief HTTP contract for /files admin query restriction and /admin/files non-regression.
 * @date 2026-05-06
 * @author Stephane H.
 */
final class FilesIndexAdminQueryRestrictionTest extends WebTestCase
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
     * @brief /files must redirect to canonical root when admin_context is present.
     * @return void
     * @date 2026-05-06
     * @author Stephane H.
     */
    public function testFilesRejectsAdminContextQueryParam(): void
    {
        $this->assertCanonicalFilesRedirect('/files?admin_context=1');
    }

    /**
     * @brief /files must redirect to canonical root when admin_view_scope is present.
     * @return void
     * @date 2026-05-06
     * @author Stephane H.
     */
    public function testFilesRejectsAdminViewScopeQueryParam(): void
    {
        $this->assertCanonicalFilesRedirect('/files?admin_view_scope=all');
    }

    /**
     * @brief /files must redirect to canonical root when view_scope=all is present.
     * @return void
     * @date 2026-05-06
     * @author Stephane H.
     */
    public function testFilesRejectsViewScopeAllQueryParam(): void
    {
        $this->assertCanonicalFilesRedirect('/files?view_scope=all');
    }

    /**
     * @brief /files must redirect to canonical root for combined forbidden params.
     * @return void
     * @date 2026-05-06
     * @author Stephane H.
     */
    public function testFilesRejectsCombinedForbiddenQueryParams(): void
    {
        $this->assertCanonicalFilesRedirect('/files?admin_context=1&admin_view_scope=all&view_scope=all');
    }

    /**
     * @brief Bare /files for share-send users must not be redirected by admin query restriction.
     * @return void
     * @date 2026-05-06
     * @author Stephane H.
     */
    public function testFilesWithoutForbiddenParamsDoesNotRedirectToCanonicalRoot(): void
    {
        $client = static::createClient();
        $this->login($client, $this->requirePersistedUser(['ROLE_SHARE', 'ROLE_SHARE_SEND']));
        $client->request('GET', '/files');
        $response = $client->getResponse();

        Assert::assertFalse($response->isRedirect(), 'Bare /files must not be redirected by admin query restriction. Location: '.(string) $response->headers->get('Location'));
        Assert::assertSame('', (string) $response->headers->get('Location'));
    }

    /**
     * @brief /admin/files behavior must remain unchanged by /files query restriction.
     * @return void
     * @date 2026-05-06
     * @author Stephane H.
     */
    public function testAdminFilesRouteStillRedirectsToCanonicalAdminScope(): void
    {
        $client = static::createClient();
        $this->login($client, $this->requirePersistedUser(['ROLE_ADMIN']));
        $client->request('GET', '/admin/files');
        $response = $client->getResponse();

        Assert::assertSame(302, $response->getStatusCode());
        $location = (string) $response->headers->get('Location');
        Assert::assertStringContainsString('/admin/files', $location);
        Assert::assertStringContainsString('admin_view_scope=', $location);
    }

    /**
     * @brief Authenticated /files request with a forbidden query must 302 to the canonical root.
     *
     * @param string $uri Request path and query.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function assertCanonicalFilesRedirect(string $uri): void
    {
        $client = static::createClient();
        $this->login($client, $this->requirePersistedUser(['ROLE_SHARE']));
        $client->request('GET', $uri);
        $response = $client->getResponse();

        Assert::assertSame(302, $response->getStatusCode());
        $location = (string) $response->headers->get('Location');
        Assert::assertStringContainsString('/files', $location);
        Assert::assertNull(parse_url($location, PHP_URL_QUERY));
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
