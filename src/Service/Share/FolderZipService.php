<?php

declare(strict_types=1);

namespace App\Service\Share;

use App\Entity\Folder;

/**
 * @brief Relative path helper for virtual ZIP entry names.
 * @date 2026-11-27
 * @author Stephane H.
 */
class FolderZipService
{
    /**
     * @brief Build relative folder path from one selected root to one descendant folder.
     * @param Folder $root Selected root folder.
     * @param Folder $child Descendant folder.
     * @return string
     * @date 2026-05-07
     * @author Stephane H.
     */
    public function buildRelativeFolderPathFromRoot(Folder $root, Folder $child): string
    {
        return $this->buildRelativeFolderPath($root, $child);
    }

    /**
     * @brief Walk parents until the selected root and join folder names.
     * @param Folder $root Selected root folder.
     * @param Folder $child Descendant folder.
     * @return string
     * @date 2026-05-07
     * @author Stephane H.
     */
    private function buildRelativeFolderPath(Folder $root, Folder $child): string
    {
        if ($root->getId() === $child->getId()) {
            return $root->getName();
        }
        $parts = [$child->getName()];
        $cursor = $child->getParent();
        while ($cursor instanceof Folder && $cursor->getId() !== $root->getId()) {
            array_unshift($parts, $cursor->getName());
            $cursor = $cursor->getParent();
        }
        array_unshift($parts, $root->getName());

        return implode('/', $parts);
    }
}
