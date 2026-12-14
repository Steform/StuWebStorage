<?php

declare(strict_types=1);

namespace App\Service\File;

/**
 * @brief Classify on-disk ciphertext without decrypting it.
 * @date 2026-12-10
 * @author Stephane H.
 */
final class LegacyStorageFormatProbe
{
    public const CLASS_CVF3 = 'cvf3';

    public const CLASS_ZK01 = 'zk01';

    public const CLASS_CVF2 = 'cvf2';

    public const CLASS_V1 = 'v1';

    public const CLASS_UNREADABLE = 'unreadable';

    public const CLASS_MISSING = 'missing';

    /**
     * @brief Whether this class is an ancestor of the current CVF3 and ZK01 storage.
     * @param string $class One of the CLASS_* constants.
     * @return bool
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function isPurgeCandidate(string $class): bool
    {
        return $class === self::CLASS_CVF2
            || $class === self::CLASS_V1
            || $class === self::CLASS_UNREADABLE
            || $class === self::CLASS_MISSING;
    }

    /**
     * @brief Read magic bytes only.
     * @param string $storagePath Absolute path to the ciphertext file.
     * @return string
     * @date 2026-12-10
     * @author Stephane H.
     */
    public function classifyPath(string $storagePath): string
    {
        if ($storagePath === '' || !is_readable($storagePath)) {
            return self::CLASS_MISSING;
        }
        $size = filesize($storagePath);
        if ($size === false) {
            return self::CLASS_MISSING;
        }
        if ($size < 4) {
            return $this->looksLikeV1Blob($storagePath, $size) ? self::CLASS_V1 : self::CLASS_UNREADABLE;
        }

        $handle = fopen($storagePath, 'rb');
        if ($handle === false) {
            return self::CLASS_MISSING;
        }
        $magic = fread($handle, 4);
        if ($magic === Zk01Framing::MAGIC) {
            fclose($handle);

            return self::CLASS_ZK01;
        }
        if ($magic === 'CVF3') {
            fclose($handle);

            return self::CLASS_CVF3;
        }
        if ($magic === 'CVF2') {
            fclose($handle);

            return self::CLASS_CVF2;
        }
        fclose($handle);

        return $this->looksLikeV1Blob($storagePath, $size) ? self::CLASS_V1 : self::CLASS_UNREADABLE;
    }

    /**
     * @brief Heuristic for the pre-segment base64 CBC blob, read in blocks of any size.
     * @param string $storagePath Path.
     * @param int|false $size File size.
     * @return bool
     * @date 2026-12-10
     * @author Stephane H.
     */
    private function looksLikeV1Blob(string $storagePath, int|false $size): bool
    {
        if (!is_int($size) || $size < 1) {
            return false;
        }
        $handle = fopen($storagePath, 'rb');
        if ($handle === false) {
            return false;
        }
        $pending = '';
        $payloadLength = 0;
        $seenPadding = false;
        $valid = true;
        while (!feof($handle)) {
            $chunk = fread($handle, 1024 * 1024);
            if (!is_string($chunk) || $chunk === '') {
                break;
            }
            $length = strlen($chunk);
            for ($offset = 0; $offset < $length; ++$offset) {
                $char = $chunk[$offset];
                if ($char === ' ' || $char === "\n" || $char === "\r" || $char === "\t") {
                    continue;
                }
                if ($seenPadding && $char !== '=') {
                    $valid = false;
                    break 2;
                }
                if ($char === '=') {
                    $seenPadding = true;
                } elseif (strpos('ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/', $char) === false) {
                    $valid = false;
                    break 2;
                }
                $pending .= $char;
                ++$payloadLength;
                if (!$seenPadding && strlen($pending) >= 65536) {
                    $block = substr($pending, 0, 65536);
                    $pending = substr($pending, 65536);
                    if (base64_decode($block, true) === false) {
                        $valid = false;
                        break 2;
                    }
                }
            }
        }
        fclose($handle);
        if (!$valid || $payloadLength < 1 || $payloadLength % 4 !== 0) {
            return false;
        }

        return $pending === '' || base64_decode($pending, true) !== false;
    }
}