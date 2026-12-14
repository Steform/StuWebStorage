<?php

declare(strict_types=1);

namespace App\Tests\Functional\Security;

use App\Entity\User;
use App\Tests\Stub\TestUserProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * @brief The vault endpoint does not publish a script hash. The browser hashes the bytes it received.
 * @date 2026-12-10
 * @author Stephane H.
 */
final class ZkVaultScriptFingerprintContractTest extends WebTestCase
{
    /**
     * @brief Drop in-memory users between scenarios.
     * @return void
     * @date 2026-12-10
     * @author Stephane H.
     */
    protected function tearDown(): void
    {
        TestUserProvider::reset();
        parent::tearDown();
    }

    /**
     * @brief Read a repository file.
     * @param string $relativePath Path relative to the repository root.
     * @return string
     * @date 2026-12-10
     * @author Stephane H.
     */
    private function readSource(string $relativePath): string
    {
        $path = dirname(__DIR__, 3).DIRECTORY_SEPARATOR.$relativePath;

        return is_readable($path) ? (string) file_get_contents($path) : '';
    }

    /**
     * @brief PHP and the page no longer carry a server-computed script hash.
     * @return void
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function testSourcesDoNotPublishAServerScriptHash(): void
    {
        $controller = $this->readSource('src/Controller/ZkVaultController.php');
        self::assertStringNotContainsString('scriptSha256', $controller);
        self::assertStringNotContainsString('scriptFingerprint', $controller);
        self::assertStringNotContainsString("hash('sha256'", $controller);
        self::assertStringNotContainsString('public/js/zk01.js', $controller);
        self::assertStringNotContainsString('hash-wasm', $controller);

        $twig = $this->readSource('templates/files/index.html.twig');
        self::assertStringContainsString('data-zk-fingerprint></code>', $twig);
        self::assertStringContainsString('data-zk-fingerprint-compared autocomplete="off"', $twig);
        self::assertStringNotContainsString('scriptSha256', $twig);

        $script = $this->readSource('public/js/zk-vault.js');
        self::assertStringContainsString("crypto.subtle.digest('SHA-256'", $script);
        self::assertStringContainsString('js/vendor/hash-wasm-argon2-4.12.0.js', $script);
        self::assertStringContainsString("'js/zk01.js'", $script);
        self::assertStringContainsString("'js/zk-vault.js'", $script);
        self::assertStringContainsString('secretInput.disabled = !ready', $script);
        self::assertGreaterThanOrEqual(3, substr_count($script, 'if (!comparisonReady())'));
        self::assertStringContainsString('compareCheck.checked = false', $script);
        self::assertStringNotContainsString('localStorage', $script);
        self::assertStringNotContainsString('sessionStorage', $script);
        self::assertStringNotContainsString('scriptSha256', $script);

        $french = $this->readSource('translations/messages.fr.yaml');
        self::assertStringContainsString('scripts reçus par cet onglet', $french);
        self::assertStringContainsString("L''empreinte affichée est la même", $french);
        self::assertStringNotContainsString('servis par cette instance', $french);
    }

    /**
     * @brief GET /account/zk-vault returns the envelope and no script digest.
     * @return void
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function testVaultJsonOmitsTheScriptDigest(): void
    {
        TestUserProvider::reset();
        $user = (new User())
            ->setEmail('zk-script-fingerprint@example.com')
            ->setPseudonym('zk-script')
            ->setPassword('test')
            ->setRoles(['ROLE_SHARE_SEND'])
            ->setActive(true)
            ->setSetupConfirmed(true);
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, 4411);
        TestUserProvider::register($user);

        $client = static::createClient();
        $client->loginUser($user, 'main');
        $client->request('GET', '/account/zk-vault', [], [], ['HTTP_ACCEPT' => 'application/json']);
        $response = $client->getResponse();
        $payload = json_decode((string) $response->getContent(), true);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertIsArray($payload);
        self::assertSame(['status' => 'ok', 'configured' => false], $payload);
        self::assertArrayNotHasKey('scriptSha256', $payload);
        self::assertStringNotContainsString('scriptSha256', (string) $response->getContent());

        $client->request('GET', '/files');
        $page = $client->getResponse();
        $html = (string) $page->getContent();
        self::assertSame(Response::HTTP_OK, $page->getStatusCode());
        self::assertStringContainsString('data-zk-fingerprint></code>', $html);
        self::assertStringContainsString('Fingerprint of the scripts this tab received', $html);
        self::assertStringContainsString('repository release, read outside this site', $html);
        self::assertStringContainsString('data-zk-fingerprint-compared', $html);
        self::assertStringContainsString('The fingerprint shown here is the same as the repository release, read outside this site.', $html);
        self::assertStringNotContainsString('data-zk-fingerprint-compared checked', $html);
        self::assertStringContainsString('js/vendor/hash-wasm-argon2-4.12.0.js', $html);
        self::assertStringContainsString('js/zk01.js', $html);
        self::assertStringContainsString('js/zk-vault.js', $html);
        self::assertStringContainsString('data-zk-secret', $html);
        self::assertStringContainsString('disabled', $html);
        self::assertStringNotContainsString('scriptSha256', $html);
    }

    /**
     * @brief A configured vault still returns its envelope without a script digest.
     * @return void
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function testConfiguredVaultJsonOmitsTheScriptDigest(): void
    {
        TestUserProvider::reset();
        $user = (new User())
            ->setEmail('zk-script-fingerprint-open@example.com')
            ->setPseudonym('zk-script-open')
            ->setPassword('test')
            ->setRoles(['ROLE_USER'])
            ->setActive(true)
            ->setSetupConfirmed(true);
        $user->setZkVault('c2FsdA', 19456, 2, 1, 'd3JhcA', 'cHVi', 'cHJpdg');
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, 4412);
        TestUserProvider::register($user);

        $client = static::createClient();
        $client->loginUser($user, 'main');
        $client->request('GET', '/account/zk-vault', [], [], ['HTTP_ACCEPT' => 'application/json']);
        $response = $client->getResponse();
        $payload = json_decode((string) $response->getContent(), true);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertIsArray($payload);
        self::assertArrayNotHasKey('scriptSha256', $payload);
        self::assertSame('c2FsdA', $payload['salt'] ?? null);
        self::assertTrue($payload['configured'] ?? false);
    }
}
