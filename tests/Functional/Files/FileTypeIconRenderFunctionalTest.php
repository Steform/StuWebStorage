<?php

declare(strict_types=1);

namespace App\Tests\Functional\Files;

use App\Entity\SharedFile;
use App\Entity\User;
use App\Repository\UserRepository;
use App\Tests\Stub\TestUserProvider;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Assert;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * @brief HTTP contract ensuring /files renders file type icons without server errors.
 *
 * @date 2026-06-24
 * @author Stephane H.
 */
final class FileTypeIconRenderFunctionalTest extends WebTestCase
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
     * @brief /files listing must render UX file type icons without HTTP 500.
     *
     * @return void
     * @date 2026-06-24
     * @author Stephane H.
     */
    public function testFilesIndexRendersFileTypeIcons(): void
    {
        $client = static::createClient();
        $user = $this->requirePersistedUser(['ROLE_SHARE', 'ROLE_SHARE_SEND']);
        $sharedFile = $this->persistOwnedFile($user);

        try {
            $this->login($client, $user);
            $client->request('GET', '/files');
            $response = $client->getResponse();

            Assert::assertLessThan(
                500,
                $response->getStatusCode(),
                'Files index must not fail when rendering file type icons. Body: '.substr((string) $response->getContent(), 0, 500),
            );
            Assert::assertSame(Response::HTTP_OK, $response->getStatusCode());
            Assert::assertStringContainsString(
                'files-type-icon',
                (string) $response->getContent(),
                'Files index markup should include rendered UX file type icons.',
            );
        } finally {
            $this->deleteOwnedFile($sharedFile);
        }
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

    /**
     * @brief Insert one private file owned by the given user so the listing renders an icon.
     *
     * @param User $owner File owner.
     * @return SharedFile
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function persistOwnedFile(User $owner): SharedFile
    {
        $sharedFile = new SharedFile(
            (int) $owner->getId(),
            '/tmp/phpunit-icon-render.txt',
            'private',
            'phpunit-icon-'.bin2hex(random_bytes(8)),
            'phpunit-icon.txt',
            12,
        );
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($sharedFile);
        $entityManager->flush();

        return $sharedFile;
    }

    /**
     * @brief Remove the file seeded for the icon render assertion.
     *
     * @param SharedFile $sharedFile Seeded file.
     * @return void
     * @date 2026-11-27
     * @author Stephane H.
     */
    private function deleteOwnedFile(SharedFile $sharedFile): void
    {
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $managed = $entityManager->find(SharedFile::class, $sharedFile->getId());
        if ($managed instanceof SharedFile) {
            $entityManager->remove($managed);
            $entityManager->flush();
        }
    }
}
