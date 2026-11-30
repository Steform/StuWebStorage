<?php

declare(strict_types=1);

namespace App\Service\File;

/**
 * @brief Size-weighted upload/encrypt progress. One implementation, shared with public/js/upload-work.js.
 * @date 2026-11-30
 * @author Stephane H.
 */
final class UploadWorkProgress
{
    /**
     * @brief Clamp a reported count to the plaintext size, or project a ciphertext tick onto that size.
     * @param int $plainSize Expected plaintext size in bytes. Zero yields zero.
     * @param int $reported Reported byte count. Negative values are treated as zero.
     * @param bool $reportedIsCipher When true, $reported is ciphertext progress and $cipherTotal is its length.
     * @param int $cipherTotal Ciphertext length. Used only when $reportedIsCipher is true.
     * @return int Plaintext bytes in the inclusive range [0, $plainSize].
     * @date 2026-11-30
     * @author Stephane H.
     */
    public static function boundedPlain(int $plainSize, int $reported, bool $reportedIsCipher = false, int $cipherTotal = 0): int
    {
        if ($plainSize < 1) {
            return 0;
        }
        $reported = max(0, $reported);
        if ($reportedIsCipher) {
            if ($cipherTotal < 1) {
                return 0;
            }
            $reported = min($cipherTotal, $reported);

            return (int) min($plainSize, intdiv($plainSize * $reported, $cipherTotal));
        }

        return min($plainSize, $reported);
    }

    /**
     * @brief Primary percent of one item: half upload, half encrypt, weighted by its plaintext size.
     * @param int $plainSize Expected plaintext size. Zero is outside the lot total and reads as finished.
     * @param int $uploadBytes Accepted upload bytes.
     * @param int $encryptBytes Encrypted plaintext bytes.
     * @return int Integer percent in 0..100.
     * @date 2026-11-30
     * @author Stephane H.
     */
    public static function itemPercent(int $plainSize, int $uploadBytes, int $encryptBytes): int
    {
        if ($plainSize < 1) {
            return 100;
        }
        $upload = self::boundedPlain($plainSize, $uploadBytes, false, 0);
        $encrypt = self::boundedPlain($plainSize, $encryptBytes, false, 0);
        $percent = intdiv(100 * ($upload + $encrypt), 2 * $plainSize);

        return (int) min(100, $percent);
    }

    /**
     * @brief Secondary phase percents. They do not replace the primary item percent.
     * @param int $plainSize Expected plaintext size. Zero reads as both phases finished.
     * @param int $uploadBytes Accepted upload bytes.
     * @param int $encryptBytes Encrypted plaintext bytes.
     * @return array{upload: int, encrypt: int}
     * @date 2026-11-30
     * @author Stephane H.
     */
    public static function phasePercents(int $plainSize, int $uploadBytes, int $encryptBytes): array
    {
        if ($plainSize < 1) {
            return ['upload' => 100, 'encrypt' => 100];
        }
        $upload = self::boundedPlain($plainSize, $uploadBytes, false, 0);
        $encrypt = self::boundedPlain($plainSize, $encryptBytes, false, 0);

        return [
            'upload' => (int) min(100, intdiv(100 * $upload, $plainSize)),
            'encrypt' => (int) min(100, intdiv(100 * $encrypt, $plainSize)),
        ];
    }

    /**
     * @brief Lot progress from item counters. A stored percent is ignored. Pending items stay in the denominator.
     * @param list<array<string, mixed>> $items Items with expectedBytes, uploadBytes, encryptBytes. Optional encryptIsCipher and cipherTotal.
     * @param string $status Lot status. Only `done` turns an all-zero lot into 100.
     * @return array{workDone: int, workTotal: int, percent: int}
     * @date 2026-11-30
     * @author Stephane H.
     */
    public static function summarize(array $items, string $status): array
    {
        $workDone = 0;
        $workTotal = 0;
        foreach ($items as $item) {
            if (!\is_array($item)) {
                continue;
            }
            $size = max(0, (int) ($item['expectedBytes'] ?? $item['expected_bytes'] ?? 0));
            if ($size < 1) {
                continue;
            }
            $upload = self::boundedPlain($size, (int) ($item['uploadBytes'] ?? $item['upload_bytes'] ?? 0), false, 0);
            $encryptIsCipher = !empty($item['encryptIsCipher']);
            $cipherTotal = (int) ($item['cipherTotal'] ?? 0);
            $encrypt = self::boundedPlain(
                $size,
                (int) ($item['encryptBytes'] ?? $item['encrypt_bytes'] ?? 0),
                $encryptIsCipher,
                $cipherTotal,
            );
            $workTotal += 2 * $size;
            $workDone += $upload + $encrypt;
        }
        if ($workTotal > 0) {
            $percent = (int) min(100, intdiv(100 * $workDone, $workTotal));
        } elseif ($status === 'done') {
            $percent = 100;
        } else {
            $percent = 0;
        }

        return [
            'workDone' => $workDone,
            'workTotal' => $workTotal,
            'percent' => $percent,
        ];
    }
}
