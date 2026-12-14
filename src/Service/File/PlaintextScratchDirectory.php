<?php

declare(strict_types=1);

namespace App\Service\File;

use RuntimeException;

/**
 * @brief Short-lived plaintext files kept under var/plain, mode 0700.
 * @date 2026-12-10
 * @author Stephane H.
 */
final class PlaintextScratchDirectory
{
    public const EXCEPTION_STORAGE_FAILED = 'plain.scratch_failed';

    /**
     * @brief Build the scratch directory helper.
     * @param string $projectDir Application root.
     * @return void
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function __construct(
        private readonly string $projectDir,
    ) {
    }

    /**
     * @brief Absolute path of var/plain, created at mode 0700.
     * @return string Directory path.
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function directory(): string
    {
        $directory = $this->projectDir.'/var/plain';
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException(self::EXCEPTION_STORAGE_FAILED);
        }
        if (!@chmod($directory, 0700)) {
            throw new RuntimeException(self::EXCEPTION_STORAGE_FAILED);
        }

        return $directory;
    }

    /**
     * @brief Create one empty scratch file inside var/plain.
     * @param string $prefix tempnam prefix, such as zex_ or sws_txt_edit_.
     * @return string Absolute path of the new file.
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function createFile(string $prefix): string
    {
        $path = tempnam($this->directory(), $prefix);
        if ($path === false) {
            throw new RuntimeException(self::EXCEPTION_STORAGE_FAILED);
        }

        return $path;
    }
}
