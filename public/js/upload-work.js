/**
 * Size-weighted upload/encrypt progress.
 * The same vectors live in tests/Fixtures/upload/work-progress-vectors.json.
 * The operations center reads task.percent and does not recompute this.
 *
 * @date 2026-11-30
 * @author Stephane H.
 */
(function (root) {
    'use strict';

    /**
     * @brief Convert a finite number to a non-negative integer BigInt.
     * @param {*} value Raw counter.
     * @return {bigint}
     * @date 2026-11-30
     * @author Stephane H.
     */
    function toCount(value) {
        var number = Number(value);
        if (!isFinite(number) || number <= 0) {
            return 0n;
        }

        return BigInt(Math.floor(number));
    }

    /**
     * @brief Clamp a reported count to the plaintext size, or project a ciphertext tick onto that size.
     * @param {number} plainSize Expected plaintext size. Zero yields zero.
     * @param {number} reported Reported byte count.
     * @param {boolean} reportedIsCipher When true, reported is ciphertext progress.
     * @param {number} cipherTotal Ciphertext length. Used only when reportedIsCipher is true.
     * @return {number}
     * @date 2026-11-30
     * @author Stephane H.
     */
    function boundedPlain(plainSize, reported, reportedIsCipher, cipherTotal) {
        var size = toCount(plainSize);
        if (size <= 0n) {
            return 0;
        }
        var count = toCount(reported);
        if (reportedIsCipher) {
            var total = toCount(cipherTotal);
            if (total <= 0n) {
                return 0;
            }
            if (count > total) {
                count = total;
            }
            var projected = (size * count) / total;
            if (projected > size) {
                projected = size;
            }

            return Number(projected);
        }
        if (count > size) {
            count = size;
        }

        return Number(count);
    }

    /**
     * @brief Primary percent of one item. A zero-byte item is outside the lot total.
     * @param {number} plainSize Expected plaintext size.
     * @param {number} uploadBytes Accepted upload bytes.
     * @param {number} encryptBytes Encrypted plaintext bytes.
     * @return {number}
     * @date 2026-11-30
     * @author Stephane H.
     */
    function itemPercent(plainSize, uploadBytes, encryptBytes) {
        var size = toCount(plainSize);
        if (size <= 0n) {
            return 100;
        }
        var upload = toCount(boundedPlain(Number(size), uploadBytes, false, 0));
        var encrypt = toCount(boundedPlain(Number(size), encryptBytes, false, 0));
        var percent = (100n * (upload + encrypt)) / (2n * size);
        if (percent > 100n) {
            percent = 100n;
        }

        return Number(percent);
    }

    /**
     * @brief Secondary phase percents. They do not replace the primary item percent.
     * @param {number} plainSize Expected plaintext size. Zero reads as both phases finished.
     * @param {number} uploadBytes Accepted upload bytes.
     * @param {number} encryptBytes Encrypted plaintext bytes.
     * @return {{upload: number, encrypt: number}}
     * @date 2026-11-30
     * @author Stephane H.
     */
    function phasePercents(plainSize, uploadBytes, encryptBytes) {
        var size = toCount(plainSize);
        if (size <= 0n) {
            return { upload: 100, encrypt: 100 };
        }
        var upload = toCount(boundedPlain(Number(size), uploadBytes, false, 0));
        var encrypt = toCount(boundedPlain(Number(size), encryptBytes, false, 0));

        return {
            upload: Number((100n * upload) / size),
            encrypt: Number((100n * encrypt) / size)
        };
    }

    /**
     * @brief Lot progress from item counters. A stored percent is ignored.
     * @param {Array<object>} items Manifest items.
     * @param {string} status Lot status. Only done turns an all-zero lot into 100.
     * @return {{workDone: number, workTotal: number, percent: number}}
     * @date 2026-11-30
     * @author Stephane H.
     */
    function summarize(items, status) {
        var workDone = 0n;
        var workTotal = 0n;
        var list = Array.isArray(items) ? items : [];
        var index;
        for (index = 0; index < list.length; index += 1) {
            var item = list[index] || {};
            var size = toCount(item.expectedBytes != null ? item.expectedBytes : item.expected_bytes);
            if (size <= 0n) {
                continue;
            }
            var upload = toCount(boundedPlain(
                Number(size),
                item.uploadBytes != null ? item.uploadBytes : item.upload_bytes,
                false,
                0
            ));
            var encryptIsCipher = !!item.encryptIsCipher;
            var cipherTotal = item.cipherTotal != null ? item.cipherTotal : 0;
            var encrypt = toCount(boundedPlain(
                Number(size),
                item.encryptBytes != null ? item.encryptBytes : item.encrypt_bytes,
                encryptIsCipher,
                cipherTotal
            ));
            workTotal += 2n * size;
            workDone += upload + encrypt;
        }
        var percent = 0;
        if (workTotal > 0n) {
            var pct = (100n * workDone) / workTotal;
            if (pct > 100n) {
                pct = 100n;
            }
            percent = Number(pct);
        } else if (status === 'done') {
            percent = 100;
        }

        return {
            workDone: Number(workDone),
            workTotal: Number(workTotal),
            percent: percent
        };
    }

    root.UploadWork = {
        boundedPlain: boundedPlain,
        itemPercent: itemPercent,
        phasePercents: phasePercents,
        summarize: summarize
    };
}(typeof window !== 'undefined' ? window : globalThis));
