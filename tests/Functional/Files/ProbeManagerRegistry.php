<?php

declare(strict_types=1);

namespace App\Tests\Functional\Files;

use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use Doctrine\Persistence\ObjectRepository;
use LogicException;
use stdClass;

/**
 * @brief Registry placeholder. Probe loggers override log() and never touch Doctrine.
 * @date 2026-11-27
 * @author Stephane H.
 */
final class ProbeManagerRegistry implements ManagerRegistry
{
    /**
     * @brief Default connection name.
     * @return string
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function getDefaultConnectionName(): string
    {
        return 'default';
    }

    /**
     * @brief Unused connection handle.
     * @param string|null $name Connection name.
     * @return object
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function getConnection(?string $name = null): object
    {
        return new stdClass();
    }

    /**
     * @brief No live connections.
     * @return array<string, object>
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function getConnections(): array
    {
        return [];
    }

    /**
     * @brief No connection names.
     * @return array<string, string>
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function getConnectionNames(): array
    {
        return [];
    }

    /**
     * @brief Default manager name.
     * @return string
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function getDefaultManagerName(): string
    {
        return 'default';
    }

    /**
     * @brief Unused manager lookup.
     * @param string|null $name Manager name.
     * @return ObjectManager
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function getManager(?string $name = null): ObjectManager
    {
        throw new LogicException('unused');
    }

    /**
     * @brief No live managers.
     * @return array<string, ObjectManager>
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function getManagers(): array
    {
        return [];
    }

    /**
     * @brief Unused manager reset.
     * @param string|null $name Manager name.
     * @return ObjectManager
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function resetManager(?string $name = null): ObjectManager
    {
        throw new LogicException('unused');
    }

    /**
     * @brief No manager names.
     * @return array<string, string>
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function getManagerNames(): array
    {
        return [];
    }

    /**
     * @brief Unused repository lookup.
     * @param string $persistentObject Entity class.
     * @param string|null $persistentManagerName Manager name.
     * @return ObjectRepository
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function getRepository(string $persistentObject, ?string $persistentManagerName = null): ObjectRepository
    {
        throw new LogicException('unused');
    }

    /**
     * @brief No manager is bound to a class.
     * @param string $class Entity class.
     * @return ObjectManager|null
     * @date 2026-11-27
     * @author Stephane H.
     */
    public function getManagerForClass(string $class): ?ObjectManager
    {
        return null;
    }
}
