/**
 * @brief Dev-only WebCrypto stand-in. Production pages do not load this file.
 * Browsers hide crypto.subtle on http:// origins that are not localhost.
 * AES-GCM, HKDF-SHA-256 and X25519 match the native operations the vault uses.
 *
 * @date 2026-12-14
 * @author Stephane H.
 */
(function (root) {
    'use strict';

    if (!root.nacl || !root.nacl.scalarMult) {
        return;
    }

    var SBOX = [
        99, 124, 119, 123, 242, 107, 111, 197, 48, 1, 103, 43, 254, 215, 171, 118,
        202, 130, 201, 125, 250, 89, 71, 240, 173, 212, 162, 175, 156, 164, 114, 192,
        183, 253, 147, 38, 54, 63, 247, 204, 52, 165, 229, 241, 113, 216, 49, 21,
        4, 199, 35, 195, 24, 150, 5, 154, 7, 18, 128, 226, 235, 39, 178, 117,
        9, 131, 44, 26, 27, 110, 90, 160, 82, 59, 214, 179, 41, 227, 47, 132,
        83, 209, 0, 237, 32, 252, 177, 91, 106, 203, 190, 57, 74, 76, 88, 207,
        208, 239, 170, 251, 67, 77, 51, 133, 69, 249, 2, 127, 80, 60, 159, 168,
        81, 163, 64, 143, 146, 157, 56, 245, 188, 182, 218, 33, 16, 255, 243, 210,
        205, 12, 19, 236, 95, 151, 68, 23, 196, 167, 126, 61, 100, 93, 25, 115,
        96, 129, 79, 220, 34, 42, 144, 136, 70, 238, 184, 20, 222, 94, 11, 219,
        224, 50, 58, 10, 73, 6, 36, 92, 194, 211, 172, 98, 145, 149, 228, 121,
        231, 200, 55, 109, 141, 213, 78, 169, 108, 86, 244, 234, 101, 122, 174, 8,
        186, 120, 37, 46, 28, 166, 180, 198, 232, 221, 116, 31, 75, 189, 139, 138,
        112, 62, 181, 102, 72, 3, 246, 14, 97, 53, 87, 185, 134, 193, 29, 158,
        225, 248, 152, 17, 105, 217, 142, 148, 155, 30, 135, 233, 206, 85, 40, 223,
        140, 161, 137, 13, 191, 230, 66, 104, 65, 153, 45, 15, 176, 84, 187, 22
    ];
    var RCON = [0, 1, 2, 4, 8, 16, 32, 64, 128, 27, 54];

    /**
     * @brief Copy a buffer view into a fresh byte array.
     * @param {BufferSource|null} input Raw bytes.
     * @return {Uint8Array}
     * @date 2026-12-14
     * @author Stephane H.
     */
    function bytesOf(input) {
        if (!input) {
            return new Uint8Array(0);
        }
        if (input instanceof Uint8Array) {
            return new Uint8Array(input);
        }

        return new Uint8Array(input);
    }

    /**
     * @brief XOR two equal blocks into the first.
     * @param {Uint8Array} left Block updated in place.
     * @param {Uint8Array} right Block to mix in.
     * @return {void}
     * @date 2026-12-14
     * @author Stephane H.
     */
    function xorBlock(left, right) {
        var index;
        for (index = 0; index < left.length; index++) {
            left[index] ^= right[index];
        }
    }

    /**
     * @brief Expand a 32-byte AES-256 key into round keys.
     * @param {Uint8Array} key 32-byte key.
     * @return {Uint8Array} 240-byte schedule.
     * @date 2026-12-14
     * @author Stephane H.
     */
    function expandKey(key) {
        var schedule = new Uint8Array(240);
        var index;
        var temp = new Uint8Array(4);
        schedule.set(key);
        var bytes = 32;
        var rconIndex = 1;
        while (bytes < 240) {
            temp[0] = schedule[bytes - 4];
            temp[1] = schedule[bytes - 3];
            temp[2] = schedule[bytes - 2];
            temp[3] = schedule[bytes - 1];
            if (bytes % 32 === 0) {
                var carry = temp[0];
                temp[0] = SBOX[temp[1]] ^ RCON[rconIndex];
                temp[1] = SBOX[temp[2]];
                temp[2] = SBOX[temp[3]];
                temp[3] = SBOX[carry];
                rconIndex += 1;
            } else if (bytes % 32 === 16) {
                temp[0] = SBOX[temp[0]];
                temp[1] = SBOX[temp[1]];
                temp[2] = SBOX[temp[2]];
                temp[3] = SBOX[temp[3]];
            }
            for (index = 0; index < 4; index++) {
                schedule[bytes] = schedule[bytes - 32] ^ temp[index];
                bytes += 1;
            }
        }

        return schedule;
    }

    /**
     * @brief Encrypt one 16-byte block with AES-256.
     * @param {Uint8Array} schedule Expanded key.
     * @param {Uint8Array} block 16-byte block.
     * @return {Uint8Array}
     * @date 2026-12-14
     * @author Stephane H.
     */
    function encryptBlock(schedule, block) {
        var state = new Uint8Array(block);
        var round;
        var column;
        var row;
        addRound(state, schedule, 0);
        for (round = 1; round < 14; round++) {
            for (row = 0; row < 16; row++) {
                state[row] = SBOX[state[row]];
            }
            shiftRows(state);
            mixColumns(state);
            addRound(state, schedule, round);
        }
        for (row = 0; row < 16; row++) {
            state[row] = SBOX[state[row]];
        }
        shiftRows(state);
        addRound(state, schedule, 14);

        return state;
    }

    /**
     * @brief XOR a round key into the state.
     * @param {Uint8Array} state AES state.
     * @param {Uint8Array} schedule Expanded key.
     * @param {number} round Round index.
     * @return {void}
     * @date 2026-12-14
     * @author Stephane H.
     */
    function addRound(state, schedule, round) {
        var index;
        var offset = round * 16;
        for (index = 0; index < 16; index++) {
            state[index] ^= schedule[offset + index];
        }
    }

    /**
     * @brief Shift AES rows.
     * @param {Uint8Array} state AES state.
     * @return {void}
     * @date 2026-12-14
     * @author Stephane H.
     */
    function shiftRows(state) {
        var tmp = state[1];
        state[1] = state[5];
        state[5] = state[9];
        state[9] = state[13];
        state[13] = tmp;
        tmp = state[2];
        state[2] = state[10];
        state[10] = tmp;
        tmp = state[6];
        state[6] = state[14];
        state[14] = tmp;
        tmp = state[15];
        state[15] = state[11];
        state[11] = state[7];
        state[7] = state[3];
        state[3] = tmp;
    }

    /**
     * @brief Mix AES columns.
     * @param {Uint8Array} state AES state.
     * @return {void}
     * @date 2026-12-14
     * @author Stephane H.
     */
    function mixColumns(state) {
        var column;
        for (column = 0; column < 4; column++) {
            var offset = column * 4;
            var a0 = state[offset];
            var a1 = state[offset + 1];
            var a2 = state[offset + 2];
            var a3 = state[offset + 3];
            state[offset] = mul(a0, 2) ^ mul(a1, 3) ^ a2 ^ a3;
            state[offset + 1] = a0 ^ mul(a1, 2) ^ mul(a2, 3) ^ a3;
            state[offset + 2] = a0 ^ a1 ^ mul(a2, 2) ^ mul(a3, 3);
            state[offset + 3] = mul(a0, 3) ^ a1 ^ a2 ^ mul(a3, 2);
        }
    }

    /**
     * @brief Multiply a byte by 2 or 3 in GF(2^8).
     * @param {number} value Byte.
     * @param {number} factor 2 or 3.
     * @return {number}
     * @date 2026-12-14
     * @author Stephane H.
     */
    function mul(value, factor) {
        var doubled = (value << 1) ^ ((value & 0x80) ? 0x1b : 0);
        if (factor === 2) {
            return doubled & 255;
        }

        return (doubled ^ value) & 255;
    }

    /**
     * @brief Multiply two GHASH blocks.
     * @param {Uint8Array} x First block.
     * @param {Uint8Array} y Second block.
     * @return {Uint8Array}
     * @date 2026-12-14
     * @author Stephane H.
     */
    function ghashMul(x, y) {
        var product = new Uint8Array(16);
        var value = new Uint8Array(y);
        var byteIndex;
        var bit;
        for (byteIndex = 0; byteIndex < 16; byteIndex++) {
            for (bit = 0; bit < 8; bit++) {
                if ((x[byteIndex] >>> (7 - bit)) & 1) {
                    xorBlock(product, value);
                }
                var lsb = value[15] & 1;
                var index;
                for (index = 15; index > 0; index--) {
                    value[index] = ((value[index] >>> 1) | ((value[index - 1] & 1) << 7)) & 255;
                }
                value[0] = (value[0] >>> 1) & 255;
                if (lsb) {
                    value[0] ^= 0xe1;
                }
            }
        }

        return product;
    }

    /**
     * @brief GHASH of associated data and ciphertext.
     * @param {Uint8Array} hashSubkey AES of the zero block.
     * @param {Uint8Array} aad Associated data.
     * @param {Uint8Array} cipher Ciphertext without the tag.
     * @return {Uint8Array}
     * @date 2026-12-14
     * @author Stephane H.
     */
    function ghash(hashSubkey, aad, cipher) {
        var state = new Uint8Array(16);
        absorb(state, hashSubkey, aad);
        absorb(state, hashSubkey, cipher);
        var lengths = new Uint8Array(16);
        writeUint64(lengths, 0, aad.length * 8);
        writeUint64(lengths, 8, cipher.length * 8);
        xorBlock(state, lengths);

        return ghashMul(state, hashSubkey);
    }

    /**
     * @brief Fold padded 16-byte chunks into a GHASH state.
     * @param {Uint8Array} state Running GHASH state.
     * @param {Uint8Array} hashSubkey Hash subkey.
     * @param {Uint8Array} data Bytes to absorb.
     * @return {void}
     * @date 2026-12-14
     * @author Stephane H.
     */
    function absorb(state, hashSubkey, data) {
        var offset = 0;
        while (offset < data.length) {
            var block = new Uint8Array(16);
            var size = Math.min(16, data.length - offset);
            block.set(data.subarray(offset, offset + size));
            xorBlock(state, block);
            var next = ghashMul(state, hashSubkey);
            state.set(next);
            offset += 16;
        }
    }

    /**
     * @brief Write a bit length as a big-endian 64-bit integer.
     * @param {Uint8Array} target 16-byte length block.
     * @param {number} offset Start offset.
     * @param {number} bits Bit count. Vault payloads stay inside 53 bits.
     * @return {void}
     * @date 2026-12-14
     * @author Stephane H.
     */
    function writeUint64(target, offset, bits) {
        var index;
        for (index = 7; index >= 0; index--) {
            target[offset + index] = bits & 255;
            bits = Math.floor(bits / 256);
        }
    }

    /**
     * @brief Increment the last four bytes of a counter block.
     * @param {Uint8Array} counter 16-byte counter.
     * @return {void}
     * @date 2026-12-14
     * @author Stephane H.
     */
    function incrementCounter(counter) {
        var index;
        for (index = 15; index >= 12; index--) {
            counter[index] = (counter[index] + 1) & 255;
            if (counter[index] !== 0) {
                return;
            }
        }
    }

    /**
     * @brief AES-GCM seal or open. The tag is appended to the ciphertext.
     * @param {Uint8Array} key 32-byte key.
     * @param {Uint8Array} iv 12-byte nonce.
     * @param {Uint8Array} aad Associated data.
     * @param {Uint8Array} input Plaintext, or ciphertext including the tag when opening.
     * @param {boolean} opening True to verify and decrypt.
     * @return {Uint8Array}
     * @date 2026-12-14
     * @author Stephane H.
     */
    function aesGcm(key, iv, aad, input, opening) {
        var schedule = expandKey(key);
        var hashSubkey = encryptBlock(schedule, new Uint8Array(16));
        var counter = new Uint8Array(16);
        counter.set(iv);
        counter[15] = 1;
        var tagMask = encryptBlock(schedule, counter);
        incrementCounter(counter);
        var cipher;
        var plain;
        if (opening) {
            if (input.length < 16) {
                throw new Error('zk.gcm_tag');
            }
            cipher = input.subarray(0, input.length - 16);
            var givenTag = input.subarray(input.length - 16);
            var expect = ghash(hashSubkey, aad, cipher);
            xorBlock(expect, tagMask);
            if (!sameBytes(expect, givenTag)) {
                throw new Error('zk.gcm_tag');
            }
            plain = ctrXor(schedule, counter, cipher);

            return plain;
        }
        cipher = ctrXor(schedule, counter, input);
        var tag = ghash(hashSubkey, aad, cipher);
        xorBlock(tag, tagMask);
        var sealed = new Uint8Array(cipher.length + 16);
        sealed.set(cipher);
        sealed.set(tag, cipher.length);

        return sealed;
    }

    /**
     * @brief XOR data with AES-CTR keystream.
     * @param {Uint8Array} schedule Expanded key.
     * @param {Uint8Array} counter Counter block, incremented in place.
     * @param {Uint8Array} data Input bytes.
     * @return {Uint8Array}
     * @date 2026-12-14
     * @author Stephane H.
     */
    function ctrXor(schedule, counter, data) {
        var output = new Uint8Array(data.length);
        var offset = 0;
        while (offset < data.length) {
            var stream = encryptBlock(schedule, counter);
            incrementCounter(counter);
            var size = Math.min(16, data.length - offset);
            var index;
            for (index = 0; index < size; index++) {
                output[offset + index] = data[offset + index] ^ stream[index];
            }
            offset += size;
        }

        return output;
    }

    /**
     * @brief Constant-time enough byte compare for a 16-byte tag.
     * @param {Uint8Array} left Tag.
     * @param {Uint8Array} right Tag.
     * @return {boolean}
     * @date 2026-12-14
     * @author Stephane H.
     */
    function sameBytes(left, right) {
        if (left.length !== right.length) {
            return false;
        }
        var diff = 0;
        var index;
        for (index = 0; index < left.length; index++) {
            diff |= left[index] ^ right[index];
        }

        return diff === 0;
    }

    /**
     * @brief SHA-256 digest.
     * @param {Uint8Array} message Input bytes.
     * @return {Uint8Array} 32-byte digest.
     * @date 2026-12-14
     * @author Stephane H.
     */
    function sha256(message) {
        var k = [
            0x428a2f98, 0x71374491, 0xb5c0fbcf, 0xe9b5dba5, 0x3956c25b, 0x59f111f1, 0x923f82a4, 0xab1c5ed5,
            0xd807aa98, 0x12835b01, 0x243185be, 0x550c7dc3, 0x72be5d74, 0x80deb1fe, 0x9bdc06a7, 0xc19bf174,
            0xe49b69c1, 0xefbe4786, 0x0fc19dc6, 0x240ca1cc, 0x2de92c6f, 0x4a7484aa, 0x5cb0a9dc, 0x76f988da,
            0x983e5152, 0xa831c66d, 0xb00327c8, 0xbf597fc7, 0xc6e00bf3, 0xd5a79147, 0x06ca6351, 0x14292967,
            0x27b70a85, 0x2e1b2138, 0x4d2c6dfc, 0x53380d13, 0x650a7354, 0x766a0abb, 0x81c2c92e, 0x92722c85,
            0xa2bfe8a1, 0xa81a664b, 0xc24b8b70, 0xc76c51a3, 0xd192e819, 0xd6990624, 0xf40e3585, 0x106aa070,
            0x19a4c116, 0x1e376c08, 0x2748774c, 0x34b0bcb5, 0x391c0cb3, 0x4ed8aa4a, 0x5b9cca4f, 0x682e6ff3,
            0x748f82ee, 0x78a5636f, 0x84c87814, 0x8cc70208, 0x90befffa, 0xa4506ceb, 0xbef9a3f7, 0xc67178f2
        ];
        var hash = [
            0x6a09e667, 0xbb67ae85, 0x3c6ef372, 0xa54ff53a, 0x510e527f, 0x9b05688c, 0x1f83d9ab, 0x5be0cd19
        ];
        var bitLength = message.length * 8;
        var paddedLength = ((message.length + 9 + 63) >> 6) << 6;
        var padded = new Uint8Array(paddedLength);
        padded.set(message);
        padded[message.length] = 0x80;
        var index;
        for (index = 0; index < 8; index++) {
            padded[paddedLength - 1 - index] = (bitLength / Math.pow(256, index)) & 255;
        }
        var offset;
        for (offset = 0; offset < padded.length; offset += 64) {
            var w = new Array(64);
            for (index = 0; index < 16; index++) {
                w[index] = (padded[offset + index * 4] << 24) | (padded[offset + index * 4 + 1] << 16) | (padded[offset + index * 4 + 2] << 8) | padded[offset + index * 4 + 3];
            }
            for (index = 16; index < 64; index++) {
                var s0 = rotr(w[index - 15], 7) ^ rotr(w[index - 15], 18) ^ (w[index - 15] >>> 3);
                var s1 = rotr(w[index - 2], 17) ^ rotr(w[index - 2], 19) ^ (w[index - 2] >>> 10);
                w[index] = (w[index - 16] + s0 + w[index - 7] + s1) | 0;
            }
            var a = hash[0];
            var b = hash[1];
            var c = hash[2];
            var d = hash[3];
            var e = hash[4];
            var f = hash[5];
            var g = hash[6];
            var h = hash[7];
            for (index = 0; index < 64; index++) {
                s1 = rotr(e, 6) ^ rotr(e, 11) ^ rotr(e, 25);
                var ch = (e & f) ^ ((~e) & g);
                var temp1 = (h + s1 + ch + k[index] + w[index]) | 0;
                s0 = rotr(a, 2) ^ rotr(a, 13) ^ rotr(a, 22);
                var maj = (a & b) ^ (a & c) ^ (b & c);
                var temp2 = (s0 + maj) | 0;
                h = g;
                g = f;
                f = e;
                e = (d + temp1) | 0;
                d = c;
                c = b;
                b = a;
                a = (temp1 + temp2) | 0;
            }
            hash[0] = (hash[0] + a) | 0;
            hash[1] = (hash[1] + b) | 0;
            hash[2] = (hash[2] + c) | 0;
            hash[3] = (hash[3] + d) | 0;
            hash[4] = (hash[4] + e) | 0;
            hash[5] = (hash[5] + f) | 0;
            hash[6] = (hash[6] + g) | 0;
            hash[7] = (hash[7] + h) | 0;
        }
        var out = new Uint8Array(32);
        for (index = 0; index < 8; index++) {
            out[index * 4] = (hash[index] >>> 24) & 255;
            out[index * 4 + 1] = (hash[index] >>> 16) & 255;
            out[index * 4 + 2] = (hash[index] >>> 8) & 255;
            out[index * 4 + 3] = hash[index] & 255;
        }

        return out;
    }

    /**
     * @brief Rotate a 32-bit word right.
     * @param {number} value Word.
     * @param {number} bits Shift count.
     * @return {number}
     * @date 2026-12-14
     * @author Stephane H.
     */
    function rotr(value, bits) {
        return (value >>> bits) | (value << (32 - bits));
    }

    /**
     * @brief HMAC-SHA-256.
     * @param {Uint8Array} key HMAC key.
     * @param {Uint8Array} message Message.
     * @return {Uint8Array}
     * @date 2026-12-14
     * @author Stephane H.
     */
    function hmacSha256(key, message) {
        var block = new Uint8Array(64);
        var material = key.length > 64 ? sha256(key) : key;
        block.set(material);
        var outer = new Uint8Array(64);
        var inner = new Uint8Array(64);
        var index;
        for (index = 0; index < 64; index++) {
            outer[index] = block[index] ^ 0x5c;
            inner[index] = block[index] ^ 0x36;
        }
        var innerMessage = new Uint8Array(64 + message.length);
        innerMessage.set(inner);
        innerMessage.set(message, 64);
        var innerHash = sha256(innerMessage);
        var outerMessage = new Uint8Array(64 + 32);
        outerMessage.set(outer);
        outerMessage.set(innerHash, 64);

        return sha256(outerMessage);
    }

    /**
     * @brief HKDF-SHA-256, one block is enough for a 32-byte vault key.
     * @param {Uint8Array} ikm Input keying material.
     * @param {Uint8Array} salt Salt. Empty becomes 32 zero bytes.
     * @param {Uint8Array} info Info.
     * @param {number} length Output length in bytes.
     * @return {Uint8Array}
     * @date 2026-12-14
     * @author Stephane H.
     */
    function hkdf(ikm, salt, info, length) {
        var usedSalt = salt.length ? salt : new Uint8Array(32);
        var prk = hmacSha256(usedSalt, ikm);
        var input = new Uint8Array(info.length + 1);
        input.set(info);
        input[info.length] = 1;
        var okm = hmacSha256(prk, input);

        return okm.subarray(0, length);
    }

    /**
     * @brief Build a key object the vault scripts can pass back into deriveBits.
     * @param {string} name Algorithm name.
     * @param {Uint8Array} raw Key bytes.
     * @param {string} type Key type.
     * @param {boolean} extractable Whether exportKey is allowed.
     * @param {string[]} usages Allowed operations.
     * @return {object}
     * @date 2026-12-14
     * @author Stephane H.
     */
    function makeKey(name, raw, type, extractable, usages) {
        return {
            type: type,
            extractable: extractable,
            usages: usages,
            algorithm: { name: name },
            raw: raw
        };
    }

    /**
     * @brief Read the algorithm name from a string or an object.
     * @param {string|object} algorithm WebCrypto algorithm.
     * @return {string}
     * @date 2026-12-14
     * @author Stephane H.
     */
    function algorithmName(algorithm) {
        if (typeof algorithm === 'string') {
            return algorithm;
        }

        return algorithm && algorithm.name ? algorithm.name : '';
    }

    var subtle = {
        /**
         * @brief Import a raw key.
         * @param {string} format Must be raw.
         * @param {BufferSource} keyData Key bytes.
         * @param {string|object} algorithm Algorithm.
         * @param {boolean} extractable Export allowed.
         * @param {string[]} usages Operations.
         * @return {Promise<object>}
         * @date 2026-12-14
         * @author Stephane H.
         */
        importKey: function (format, keyData, algorithm, extractable, usages) {
            var name = algorithmName(algorithm);
            var type = name === 'X25519' && usages.indexOf('deriveBits') === -1 ? 'public' : (name === 'X25519' ? 'private' : 'secret');
            if (name === 'X25519' && usages.length === 0) {
                type = 'public';
            }

            return Promise.resolve(makeKey(name, bytesOf(keyData), type, extractable, usages));
        },
        /**
         * @brief Export a raw key.
         * @param {string} format Must be raw.
         * @param {object} key Key object.
         * @return {Promise<ArrayBuffer>}
         * @date 2026-12-14
         * @author Stephane H.
         */
        exportKey: function (format, key) {
            return Promise.resolve(key.raw.buffer.slice(key.raw.byteOffset, key.raw.byteOffset + key.raw.byteLength));
        },
        /**
         * @brief Generate an X25519 key pair.
         * @param {object} algorithm Algorithm.
         * @param {boolean} extractable Export allowed.
         * @param {string[]} usages Operations.
         * @return {Promise<object>}
         * @date 2026-12-14
         * @author Stephane H.
         */
        generateKey: function (algorithm, extractable, usages) {
            var secret = new Uint8Array(32);
            root.crypto.getRandomValues(secret);
            var pub = root.nacl.scalarMult.base(secret);

            return Promise.resolve({
                privateKey: makeKey('X25519', secret, 'private', extractable, usages),
                publicKey: makeKey('X25519', pub, 'public', true, [])
            });
        },
        /**
         * @brief X25519 or HKDF-SHA-256.
         * @param {object} algorithm Algorithm parameters.
         * @param {object} baseKey Base key.
         * @param {number} length Length in bits.
         * @return {Promise<ArrayBuffer>}
         * @date 2026-12-14
         * @author Stephane H.
         */
        deriveBits: function (algorithm, baseKey, length) {
            var bytes;
            if (algorithm.name === 'X25519') {
                bytes = root.nacl.scalarMult(baseKey.raw, algorithm.public.raw);
            } else {
                bytes = hkdf(baseKey.raw, bytesOf(algorithm.salt), bytesOf(algorithm.info), length / 8);
            }

            return Promise.resolve(bytes.buffer.slice(bytes.byteOffset, bytes.byteOffset + bytes.byteLength));
        },
        /**
         * @brief AES-GCM encrypt. Output is ciphertext plus the 16-byte tag.
         * @param {object} algorithm IV and associated data.
         * @param {object} key AES key.
         * @param {BufferSource} data Plaintext.
         * @return {Promise<ArrayBuffer>}
         * @date 2026-12-14
         * @author Stephane H.
         */
        encrypt: function (algorithm, key, data) {
            var sealed = aesGcm(key.raw, bytesOf(algorithm.iv), bytesOf(algorithm.additionalData), bytesOf(data), false);

            return Promise.resolve(sealed.buffer.slice(sealed.byteOffset, sealed.byteOffset + sealed.byteLength));
        },
        /**
         * @brief AES-GCM decrypt.
         * @param {object} algorithm IV and associated data.
         * @param {object} key AES key.
         * @param {BufferSource} data Ciphertext plus tag.
         * @return {Promise<ArrayBuffer>}
         * @date 2026-12-14
         * @author Stephane H.
         */
        decrypt: function (algorithm, key, data) {
            var plain = aesGcm(key.raw, bytesOf(algorithm.iv), bytesOf(algorithm.additionalData), bytesOf(data), true);

            return Promise.resolve(plain.buffer.slice(plain.byteOffset, plain.byteOffset + plain.byteLength));
        },
        /**
         * @brief SHA-256.
         * @param {string} algorithm Digest name.
         * @param {BufferSource} data Input.
         * @return {Promise<ArrayBuffer>}
         * @date 2026-12-14
         * @author Stephane H.
         */
        digest: function (algorithm, data) {
            var hash = sha256(bytesOf(data));

            return Promise.resolve(hash.buffer.slice(hash.byteOffset, hash.byteOffset + hash.byteLength));
        }
    };

    root.ZkDevSubtle = subtle;
}(typeof window !== 'undefined' ? window : this));
