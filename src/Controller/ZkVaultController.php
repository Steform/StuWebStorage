<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Folder;
use App\Entity\SharedFile;
use App\Entity\User;
use App\Entity\ZkFileGrantKey;
use App\Entity\ZkFileKey;
use App\Repository\FolderShareGrantRepository;
use App\Repository\ShareGrantRepository;
use App\Service\File\ZkEnvelope;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * @brief Stores vault and share envelopes. It never accepts the secret or a file key.
 * @date 2026-12-10
 * @author Stephane H.
 */
final class ZkVaultController extends AbstractController
{
    private const AWAITING_RECOVERY = 'zk_vault_awaiting_recovery';
    /**
     * @brief Wire persistence for vault and share envelopes.
     * @param EntityManagerInterface $entityManager Doctrine entity manager.
     * @param ShareGrantRepository $shareGrantRepository File grant lookup.
     * @param FolderShareGrantRepository $folderShareGrantRepository Folder grant lookup.
     * @return void
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ShareGrantRepository $shareGrantRepository,
        private readonly FolderShareGrantRepository $folderShareGrantRepository,
    ) {
    }

    /**
     * @brief Return the stored vault parameters. The script fingerprint is computed in the browser.
     * @param Request $request HTTP request. The session may still be waiting for the recovery step.
     * @return JsonResponse
     * @date 2026-12-10
     * @author Stephane H.
     */
    #[Route('/account/zk-vault', name: 'zk_vault_show', methods: ['GET'])]
    #[IsGranted('ROLE_USER')]
    public function show(Request $request): JsonResponse
    {
        $user = $this->currentUser();
        $body = [
            'status' => 'ok',
            'configured' => $user->hasZkVault(),
        ];
        if ($this->isAwaitingRecovery($request)) {
            $body['awaitingRecovery'] = true;
        }
        if ($user->hasZkVault()) {
            $body['salt'] = $user->getZkVaultSalt();
            $body['memoryKiB'] = $user->getZkVaultMemoryKib();
            $body['iterations'] = $user->getZkVaultIterations();
            $body['parallelism'] = $user->getZkVaultParallelism();
            $body['wrap'] = $user->getZkVaultWrap();
            $body['x25519Public'] = $user->getZkX25519Public();
            $body['x25519PrivateWrap'] = $user->getZkX25519PrivateWrap();
        }

        return new JsonResponse($body);
    }

    /**
     * @brief Whether this session still has to confirm the recovery key.
     * @param Request $request HTTP request.
     * @return bool
     * @date 2026-12-14
     * @author Stephane H.
     */
    private function isAwaitingRecovery(Request $request): bool
    {
        return $request->hasSession() && $request->getSession()->get(self::AWAITING_RECOVERY) === true;
    }

    /**
     * @brief Explain the vault secret in a few sentences. Opened from the create step.
     * @return Response
     * @date 2026-12-14
     * @author Stephane H.
     */
    #[Route('/account/zk-vault/help/secret', name: 'zk_vault_help_secret', methods: ['GET'])]
    #[IsGranted('ROLE_USER')]
    public function helpSecret(): Response
    {
        return $this->render('account/zk_vault_secret_help.html.twig');
    }

    /**
     * @brief Explain where to keep the recovery key.
     * @return Response
     * @date 2026-12-14
     * @author Stephane H.
     */
    #[Route('/account/zk-vault/help/recovery', name: 'zk_vault_help_recovery', methods: ['GET'])]
    #[IsGranted('ROLE_USER')]
    public function helpRecovery(): Response
    {
        return $this->render('account/zk_vault_recovery_help.html.twig');
    }

    /**
     * @brief Explain the optional page check. It does not unlock the vault.
     * @return Response
     * @date 2026-12-14
     * @author Stephane H.
     */
    #[Route('/account/zk-vault/help/verify', name: 'zk_vault_help_verify', methods: ['GET'])]
    #[IsGranted('ROLE_USER')]
    public function helpVerify(): Response
    {
        return $this->render('account/zk_vault_verify_help.html.twig');
    }

    /**
     * @brief Store a new vault envelope. A second call is refused so an existing vault is not replaced blindly.
     * @param Request $request HTTP request. The secret must be absent.
     * @return JsonResponse
     * @date 2026-12-10
     * @author Stephane H.
     */
    #[Route('/account/zk-vault', name: 'zk_vault_store', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function store(Request $request): JsonResponse
    {
        if (!$this->isCsrfTokenValid('zk_vault', (string) $request->request->get('_csrf_token', ''))) {
            return new JsonResponse(['status' => 'error', 'message' => 'files.flash.csrf_invalid'], 403);
        }
        $rejected = $this->rejectSecretFields($request);
        if ($rejected instanceof JsonResponse) {
            return $rejected;
        }
        $user = $this->currentUser();
        if ($user->hasZkVault()) {
            return new JsonResponse(['status' => 'error', 'message' => 'zk.vault_exists'], 409);
        }
        try {
            $salt = ZkEnvelope::decode((string) $request->request->get('salt', ''));
            $memory = (int) $request->request->get('memoryKiB', 0);
            $iterations = (int) $request->request->get('iterations', 0);
            $parallelism = (int) $request->request->get('parallelism', 0);
            ZkEnvelope::assertKdf($memory, $iterations, $parallelism, $salt);
            $wrapRaw = ZkEnvelope::decode((string) $request->request->get('wrap', ''));
            ZkEnvelope::assertWrap($wrapRaw);
            $public = trim((string) $request->request->get('x25519Public', ''));
            $privateWrap = trim((string) $request->request->get('x25519PrivateWrap', ''));
            if ($public !== '' || $privateWrap !== '') {
                ZkEnvelope::assertPublicKey(ZkEnvelope::decode($public));
                ZkEnvelope::assertWrap(ZkEnvelope::decode($privateWrap));
            } else {
                $public = '';
                $privateWrap = '';
            }
        } catch (\InvalidArgumentException) {
            return new JsonResponse(['status' => 'error', 'message' => 'zk.framing_invalid'], 400);
        }
        $user->setZkVault(
            (string) $request->request->get('salt', ''),
            $memory,
            $iterations,
            $parallelism,
            (string) $request->request->get('wrap', ''),
            $public !== '' ? $public : null,
            $privateWrap !== '' ? $privateWrap : null,
        );
        $this->entityManager->flush();
        $request->getSession()->set(self::AWAITING_RECOVERY, true);

        return new JsonResponse(['status' => 'ok']);
    }

    /**
     * @brief Mark the recovery key as stored. The vault envelope stays.
     * @param Request $request HTTP request.
     * @return JsonResponse
     * @date 2026-12-14
     * @author Stephane H.
     */
    #[Route('/account/zk-vault/confirm', name: 'zk_vault_confirm', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function confirmRecovery(Request $request): JsonResponse
    {
        if (!$this->isCsrfTokenValid('zk_vault', (string) $request->request->get('_csrf_token', ''))) {
            return new JsonResponse(['status' => 'error', 'message' => 'files.flash.csrf_invalid'], 403);
        }
        $request->getSession()->remove(self::AWAITING_RECOVERY);

        return new JsonResponse(['status' => 'ok']);
    }

    /**
     * @brief Drop a vault that was created and not yet confirmed on the recovery step.
     * @param Request $request HTTP request.
     * @return JsonResponse
     * @date 2026-12-14
     * @author Stephane H.
     */
    #[Route('/account/zk-vault/cancel', name: 'zk_vault_cancel', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function cancelUnconfirmed(Request $request): JsonResponse
    {
        if (!$this->isCsrfTokenValid('zk_vault', (string) $request->request->get('_csrf_token', ''))) {
            return new JsonResponse(['status' => 'error', 'message' => 'files.flash.csrf_invalid'], 403);
        }
        if (!$this->isAwaitingRecovery($request)) {
            return new JsonResponse(['status' => 'error', 'message' => 'zk.vault_exists'], 409);
        }
        $this->currentUser()->clearZkVault();
        $this->entityManager->flush();
        $request->getSession()->remove(self::AWAITING_RECOVERY);

        return new JsonResponse(['status' => 'ok']);
    }

    /**
     * @brief Return the owner wrap or the caller's recipient envelope.
     * @param int $id Shared file identifier.
     * @return JsonResponse
     * @date 2026-12-10
     * @author Stephane H.
     */
    #[Route('/files/{id}/zk-key', name: 'zk_file_key_show', methods: ['GET'], requirements: ['id' => '\d+'])]
    #[IsGranted('ROLE_USER')]
    public function showFileKey(int $id): JsonResponse
    {
        $file = $this->zkFile($id);
        if (!$file instanceof SharedFile) {
            return new JsonResponse(['status' => 'error', 'message' => 'zk.framing_invalid'], 404);
        }
        $userId = (int) $this->currentUser()->getId();
        if ($file->getOwnerUserId() === $userId) {
            $row = $this->ownerKey($id);
            if (!$row instanceof ZkFileKey) {
                return new JsonResponse(['status' => 'error', 'message' => 'zk.key_missing'], 409);
            }

            return new JsonResponse(['status' => 'ok', 'role' => 'owner', 'wrap' => $row->getOwnerWrap()]);
        }
        $grant = $this->entityManager->getRepository(ZkFileGrantKey::class)->findOneBy([
            'sharedFileId' => $id,
            'granteeUserId' => $userId,
        ]);
        if (!$grant instanceof ZkFileGrantKey) {
            return new JsonResponse(['status' => 'error', 'message' => 'zk.key_missing'], 404);
        }

        return new JsonResponse(['status' => 'ok', 'role' => 'grantee', 'envelope' => $grant->getEnvelope()]);
    }

    /**
     * @brief Store one recipient envelope posted by the file owner.
     * @param Request $request HTTP request.
     * @param int $id Shared file identifier.
     * @return JsonResponse
     * @date 2026-12-10
     * @author Stephane H.
     */
    #[Route('/files/{id}/zk-grants', name: 'zk_file_grant_store', methods: ['POST'], requirements: ['id' => '\d+'])]
    #[IsGranted('ROLE_SHARE_SEND')]
    public function storeGrant(Request $request, int $id): JsonResponse
    {
        if (!$this->isCsrfTokenValid('files_upload', (string) $request->request->get('_csrf_token', ''))) {
            return new JsonResponse(['status' => 'error', 'message' => 'files.flash.csrf_invalid'], 403);
        }
        $rejected = $this->rejectSecretFields($request);
        if ($rejected instanceof JsonResponse) {
            return $rejected;
        }
        $file = $this->ownedZkFile($id);
        if (!$file instanceof SharedFile) {
            return new JsonResponse(['status' => 'error', 'message' => 'zk.framing_invalid'], 404);
        }
        $granteeId = (int) $request->request->get('grantee_user_id', 0);
        if (!$this->granteeMayReceive($file, $granteeId)) {
            return new JsonResponse(['status' => 'error', 'message' => 'files.flash.grant_invalid'], 403);
        }
        try {
            $raw = ZkEnvelope::decode((string) $request->request->get('envelope', ''));
            ZkEnvelope::assertGrantEnvelope($raw);
        } catch (\InvalidArgumentException) {
            return new JsonResponse(['status' => 'error', 'message' => 'zk.framing_invalid'], 400);
        }
        $encoded = (string) $request->request->get('envelope', '');
        $existing = $this->entityManager->getRepository(ZkFileGrantKey::class)->findOneBy([
            'sharedFileId' => $id,
            'granteeUserId' => $granteeId,
        ]);
        if ($existing instanceof ZkFileGrantKey) {
            $existing->setEnvelope($encoded);
        } else {
            $this->entityManager->persist(new ZkFileGrantKey($id, $granteeId, $encoded));
        }
        $this->entityManager->flush();

        return new JsonResponse(['status' => 'ok']);
    }

    /**
     * @brief Store or clear the share-password envelope. The password itself is refused.
     * @param Request $request HTTP request.
     * @param int $id Shared file identifier.
     * @return JsonResponse
     * @date 2026-12-10
     * @author Stephane H.
     */
    #[Route('/files/{id}/zk-share-password', name: 'zk_share_password_store', methods: ['POST'], requirements: ['id' => '\d+'])]
    #[IsGranted('ROLE_SHARE_SEND')]
    public function storeSharePassword(Request $request, int $id): JsonResponse
    {
        if (!$this->isCsrfTokenValid('files_upload', (string) $request->request->get('_csrf_token', ''))) {
            return new JsonResponse(['status' => 'error', 'message' => 'files.flash.csrf_invalid'], 403);
        }
        $rejected = $this->rejectSecretFields($request);
        if ($rejected instanceof JsonResponse) {
            return $rejected;
        }
        if (!$this->ownedZkFile($id) instanceof SharedFile) {
            return new JsonResponse(['status' => 'error', 'message' => 'zk.framing_invalid'], 404);
        }
        $row = $this->ownerKey($id);
        if (!$row instanceof ZkFileKey) {
            return new JsonResponse(['status' => 'error', 'message' => 'zk.key_missing'], 409);
        }
        if ((string) $request->request->get('clear', '') === '1') {
            $row->clearSharePasswordWrap();
            $this->entityManager->flush();

            return new JsonResponse(['status' => 'ok']);
        }
        try {
            $salt = ZkEnvelope::decode((string) $request->request->get('salt', ''));
            $memory = (int) $request->request->get('memoryKiB', 0);
            $iterations = (int) $request->request->get('iterations', 0);
            $parallelism = (int) $request->request->get('parallelism', 0);
            ZkEnvelope::assertKdf($memory, $iterations, $parallelism, $salt);
            ZkEnvelope::assertWrap(ZkEnvelope::decode((string) $request->request->get('wrap', '')));
        } catch (\InvalidArgumentException) {
            return new JsonResponse(['status' => 'error', 'message' => 'zk.framing_invalid'], 400);
        }
        $row->setSharePasswordWrap(
            (string) $request->request->get('salt', ''),
            $memory,
            $iterations,
            $parallelism,
            (string) $request->request->get('wrap', ''),
        );
        $this->entityManager->flush();

        return new JsonResponse(['status' => 'ok']);
    }

    /**
     * @brief List public keys of the accounts that currently have this file.
     * @param int $id Shared file identifier.
     * @return JsonResponse
     * @date 2026-12-10
     * @author Stephane H.
     */
    #[Route('/files/{id}/zk-recipients', name: 'zk_file_recipients', methods: ['GET'], requirements: ['id' => '\d+'])]
    #[IsGranted('ROLE_SHARE_SEND')]
    public function fileRecipients(int $id): JsonResponse
    {
        $file = $this->ownedZkFile($id);
        if (!$file instanceof SharedFile) {
            return new JsonResponse(['status' => 'error', 'message' => 'zk.framing_invalid'], 404);
        }
        $ids = [];
        foreach ($this->shareGrantRepository->findActiveBySharedFile($id) as $grant) {
            $ids[] = $grant->getGranteeUserId();
        }
        $folder = $file->getFolder();
        if ($folder !== null && $folder->getId() !== null) {
            foreach ($this->folderShareGrantRepository->findActiveByFolder((int) $folder->getId()) as $grant) {
                $ids[] = $grant->getGranteeUserId();
            }
        }

        return new JsonResponse(['status' => 'ok', 'recipients' => $this->publicKeys($ids)]);
    }

    /**
     * @brief List public keys of the accounts that currently have this folder.
     * @param int $id Folder identifier.
     * @return JsonResponse
     * @date 2026-12-10
     * @author Stephane H.
     */
    #[Route('/files/folder/{id}/zk-recipients', name: 'zk_folder_recipients', methods: ['GET'], requirements: ['id' => '\d+'])]
    #[IsGranted('ROLE_SHARE_SEND')]
    public function folderRecipients(int $id): JsonResponse
    {
        $folder = $this->entityManager->find(Folder::class, $id);
        if (!$folder instanceof Folder || $folder->getOwnerUserId() !== (int) $this->currentUser()->getId()) {
            return new JsonResponse(['status' => 'error', 'message' => 'zk.framing_invalid'], 404);
        }
        $ids = [];
        foreach ($this->folderShareGrantRepository->findActiveByFolder($id) as $grant) {
            $ids[] = $grant->getGranteeUserId();
        }

        return new JsonResponse(['status' => 'ok', 'recipients' => $this->publicKeys($ids)]);
    }

    /**
     * @brief Refuse a body that tries to send a secret or a raw key.
     * @param Request $request HTTP request.
     * @return JsonResponse|null
     * @date 2026-12-10
     * @author Stephane H.
     */
    private function rejectSecretFields(Request $request): ?JsonResponse
    {
        foreach (['secret', 'password', 'vault_key', 'vaultKey', 'file_key', 'fileKey'] as $name) {
            if ($request->request->has($name)) {
                return new JsonResponse(['status' => 'error', 'message' => 'zk.framing_invalid'], 400);
            }
        }

        return null;
    }

    /**
     * @brief Authenticated user.
     * @return User
     * @date 2026-12-10
     * @author Stephane H.
     */
    private function currentUser(): User
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }

    /**
     * @brief ZK01 file, or null.
     * @param int $id Shared file identifier.
     * @return SharedFile|null
     * @date 2026-12-10
     * @author Stephane H.
     */
    private function zkFile(int $id): ?SharedFile
    {
        $file = $this->entityManager->find(SharedFile::class, $id);

        return $file instanceof SharedFile && $file->isZk01() ? $file : null;
    }

    /**
     * @brief ZK01 file owned by the caller, or null.
     * @param int $id Shared file identifier.
     * @return SharedFile|null
     * @date 2026-12-10
     * @author Stephane H.
     */
    private function ownedZkFile(int $id): ?SharedFile
    {
        $file = $this->zkFile($id);
        if (!$file instanceof SharedFile || $file->getOwnerUserId() !== (int) $this->currentUser()->getId()) {
            return null;
        }

        return $file;
    }

    /**
     * @brief Owner envelope row.
     * @param int $id Shared file identifier.
     * @return ZkFileKey|null
     * @date 2026-12-10
     * @author Stephane H.
     */
    private function ownerKey(int $id): ?ZkFileKey
    {
        $row = $this->entityManager->getRepository(ZkFileKey::class)->findOneBy(['sharedFileId' => $id]);

        return $row instanceof ZkFileKey ? $row : null;
    }

    /**
     * @brief Whether this account already has the file or its folder.
     * @param SharedFile $file Shared file.
     * @param int $granteeId Recipient identifier.
     * @return bool
     * @date 2026-12-10
     * @author Stephane H.
     */
    private function granteeMayReceive(SharedFile $file, int $granteeId): bool
    {
        $fileId = (int) $file->getId();
        if ($granteeId < 1 || $granteeId === $file->getOwnerUserId()) {
            return false;
        }
        if ($this->shareGrantRepository->hasGrantForUser($fileId, $granteeId)) {
            return true;
        }
        $folder = $file->getFolder();
        if ($folder === null || $folder->getId() === null) {
            return false;
        }
        foreach ($this->folderShareGrantRepository->findActiveByFolder((int) $folder->getId()) as $grant) {
            if ($grant->getGranteeUserId() === $granteeId) {
                return true;
            }
        }

        return false;
    }

    /**
     * @brief Public keys for a set of user identifiers.
     * @param array<int, int> $userIds User identifiers.
     * @return list<array{userId: int, publicKey: string|null}>
     * @date 2026-12-10
     * @author Stephane H.
     */
    private function publicKeys(array $userIds): array
    {
        $rows = [];
        foreach (array_values(array_unique($userIds)) as $userId) {
            $user = $this->entityManager->find(User::class, $userId);
            $rows[] = [
                'userId' => $userId,
                'publicKey' => $user instanceof User ? $user->getZkX25519Public() : null,
            ];
        }

        return $rows;
    }
}
