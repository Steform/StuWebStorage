<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use Doctrine\ORM\Events;

/**
 * @brief Drop persistent remember-me rows when the password, the email or the session version changes.
 * @date 2026-12-10
 * @author Stephane H.
 */
#[AsDoctrineListener(event: Events::preUpdate)]
final class RememberMeTokenRevocationSubscriber
{
    /**
     * @brief Wire the database connection that stores rememberme_token.
     * @param Connection $connection Doctrine DBAL connection.
     * @return void
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * @brief Delete every remember-me series for the account that just changed.
     * @param PreUpdateEventArgs $args Doctrine pre-update event.
     * @return void
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function preUpdate(PreUpdateEventArgs $args): void
    {
        $user = $args->getObject();
        if (!$user instanceof User) {
            return;
        }
        if (!$args->hasChangedField('password') && !$args->hasChangedField('sessionVersion') && !$args->hasChangedField('email')) {
            return;
        }

        $names = [$user->getUserIdentifier()];
        if ($args->hasChangedField('email')) {
            $previous = $args->getOldValue('email');
            if (is_string($previous) && $previous !== '') {
                $names[] = $previous;
            }
        }
        foreach (array_unique($names) as $name) {
            $this->connection->executeStatement(
                'DELETE FROM rememberme_token WHERE username = :username',
                ['username' => $name],
            );
        }
    }
}
