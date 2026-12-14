<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Service\File\FileEncryptionKey;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * @brief Refuse HTTP requests and console commands when the file encryption key is not 32 bytes.
 */
final class FileEncryptionKeySubscriber implements EventSubscriberInterface
{
    /**
     * @brief Resolve the configured key once, before a request or a command runs.
     * @param string $encryptionKey Value of APP_FILE_ENCRYPTION_KEY.
     * @return void
     * @throws \InvalidArgumentException When the key is not 32 raw bytes or 64 hexadecimal characters.
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function __construct(string $encryptionKey)
    {
        FileEncryptionKey::parse($encryptionKey);
    }

    /**
     * @brief The key was already checked while building this subscriber.
     * @return void
     * @date 2026-12-09
     * @author Stephane H.
     */
    public function onGuard(): void
    {
    }

    /**
     * @brief Return subscribed events map.
     * @return array<string, array{0: string, 1: int}>
     * @date 2026-12-09
     * @author Stephane H.
     */
    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => ['onGuard', 512],
            ConsoleEvents::COMMAND => ['onGuard', 512],
        ];
    }
}
