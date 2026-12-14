/**
 * Client ciphertext for ZK01. The server never receives the file key.
 *
 * @date 2026-12-10
 * @author Stephane H.
 */
(function (root) {
    'use strict';

    var HEADER_BYTES = 32;
    var PLAIN_CHUNK = 4194304;
    var OVERHEAD = 28;
    var vaultKey = null;
    var identityPrivate = null;

    /**
     * @brief Native WebCrypto, or the dev HTTP stand-in when the browser hides subtle.
     * @return {SubtleCrypto}
     * @date 2026-12-14
     * @author Stephane H.
     */
    function webSubtle() {
        if (root.crypto && root.crypto.subtle) {
            return root.crypto.subtle;
        }
        if (root.ZkDevSubtle) {
            return root.ZkDevSubtle;
        }
        throw new Error('zk.subtle_missing');
    }
    var PLAIN_CAP = 512 * 1024 * 1024;
    var TEXT_CAP = 20 * 1024 * 1024;

    /**
     * @brief Byte length of a ZK01 file for a plaintext size.
     * @param {number} plainTotal Plaintext length.
     * @return {number}
     * @date 2026-12-10
     * @author Stephane H.
     */
    function expectedLength(plainTotal) {
        var full = Math.floor(plainTotal / PLAIN_CHUNK);
        var remainder = plainTotal % PLAIN_CHUNK;
        var length = HEADER_BYTES + (full * (PLAIN_CHUNK + OVERHEAD));
        if (remainder !== 0) {
            length += remainder + OVERHEAD;
        }

        return length;
    }

    /**
     * @brief Encode bytes as base64url without padding.
     * @param {Uint8Array} bytes Raw bytes.
     * @return {string}
     * @date 2026-12-10
     * @author Stephane H.
     */
    function base64Url(bytes) {
        var binary = '';
        var i;
        for (i = 0; i < bytes.length; i += 1) {
            binary += String.fromCharCode(bytes[i]);
        }

        return btoa(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/g, '');
    }

    /**
     * @brief Build the 21-byte associated data of one segment.
     * @param {number} index Segment index.
     * @param {number} plainLen Plaintext length of this segment.
     * @param {number} plainTotal Plaintext length of the file.
     * @return {Uint8Array}
     * @date 2026-12-10
     * @author Stephane H.
     */
    function segmentAad(index, plainLen, plainTotal) {
        var aad = new Uint8Array(21);
        var view = new DataView(aad.buffer);
        aad[0] = 90;
        aad[1] = 75;
        aad[2] = 48;
        aad[3] = 49;
        aad[4] = 1;
        view.setUint32(5, index);
        view.setUint32(9, plainLen);
        view.setUint32(13, Math.floor(plainTotal / 4294967296));
        view.setUint32(17, plainTotal >>> 0);

        return aad;
    }

    /**
     * @brief Build the 32-byte header.
     * @param {number} plainTotal Plaintext length.
     * @return {Uint8Array}
     * @date 2026-12-10
     * @author Stephane H.
     */
    function headerBytes(plainTotal) {
        var header = new Uint8Array(HEADER_BYTES);
        var view = new DataView(header.buffer);
        header[0] = 90;
        header[1] = 75;
        header[2] = 48;
        header[3] = 49;
        header[4] = 1;
        view.setUint32(8, Math.floor(plainTotal / 4294967296));
        view.setUint32(12, plainTotal >>> 0);

        return header;
    }

    /**
     * @brief Keep a 32-byte vault key in this page only.
     * @param {Uint8Array|null} raw Key bytes, or null to lock.
     * @return {void}
     * @date 2026-12-10
     * @author Stephane H.
     */
    function setVaultKey(raw) {
        if (raw === null) {
            vaultKey = null;

            return;
        }
        if (!(raw instanceof Uint8Array) || raw.byteLength !== 32) {
            throw new Error('zk.vault_key_invalid');
        }
        vaultKey = new Uint8Array(raw);
    }

    /**
     * @brief Whether this page holds a vault key.
     * @return {boolean}
     * @date 2026-12-10
     * @author Stephane H.
     */
    function hasVaultKey() {
        return vaultKey !== null;
    }

    /**
     * @brief Prepare a plaintext File as a ZK01 byte source.
     * @param {File} file Plaintext file.
     * @return {Promise<{cipherSize: number, read: function(number, number): Promise<Blob>, wrapFor: function(number): Promise<string>}>}
     * @date 2026-12-10
     * @author Stephane H.
     */
    function prepareFile(file) {
        if (!hasVaultKey()) {
            return Promise.reject(new Error('zk.vault_locked'));
        }
        var plainTotal = file.size;
        var fileKeyRaw = new Uint8Array(32);
        root.crypto.getRandomValues(fileKeyRaw);

        return webSubtle().importKey('raw', fileKeyRaw, { name: 'AES-GCM' }, false, ['encrypt']).then(function (cryptoKey) {
            var cacheIndex = -1;
            var cacheBytes = null;

            /**
             * @brief Encrypt one plaintext segment.
             * @param {number} index Segment index.
             * @return {Promise<Uint8Array>}
             */
            function loadSegment(index) {
                if (cacheIndex === index && cacheBytes) {
                    return Promise.resolve(cacheBytes);
                }
                var plainStart = index * PLAIN_CHUNK;
                var plainLen = Math.min(PLAIN_CHUNK, plainTotal - plainStart);
                var iv = new Uint8Array(12);
                root.crypto.getRandomValues(iv);

                return file.slice(plainStart, plainStart + plainLen).arrayBuffer().then(function (plainBuffer) {
                    return webSubtle().encrypt(
                        { name: 'AES-GCM', iv: iv, additionalData: segmentAad(index, plainLen, plainTotal), tagLength: 128 },
                        cryptoKey,
                        plainBuffer
                    ).then(function (sealed) {
                        var sealedBytes = new Uint8Array(sealed);
                        var frame = new Uint8Array(12 + sealedBytes.byteLength);
                        frame.set(iv, 0);
                        frame.set(sealedBytes, 12);
                        cacheIndex = index;
                        cacheBytes = frame;

                        return frame;
                    });
                });
            }

            /**
             * @brief Read ciphertext bytes [start, end).
             * @param {number} start Inclusive offset.
             * @param {number} end Exclusive offset.
             * @return {Promise<Blob>}
             */
            function read(start, end) {
                var out = new Uint8Array(end - start);
                var cursor = start;
                var header = headerBytes(plainTotal);
                var chain = Promise.resolve();
                if (cursor < HEADER_BYTES) {
                    var headEnd = Math.min(end, HEADER_BYTES);
                    out.set(header.subarray(cursor, headEnd), 0);
                    cursor = headEnd;
                }
                function pull() {
                    if (cursor >= end) {
                        return Promise.resolve(new Blob([out]));
                    }
                    var bodyOffset = cursor - HEADER_BYTES;
                    var full = Math.floor(plainTotal / PLAIN_CHUNK);
                    var index = 0;
                    var segmentStart = 0;
                    var guard = 0;
                    while (guard < full + 2) {
                        var plainLen = index < full ? PLAIN_CHUNK : (plainTotal % PLAIN_CHUNK);
                        var frameLen = plainLen + OVERHEAD;
                        if (bodyOffset < segmentStart + frameLen) {
                            break;
                        }
                        segmentStart += frameLen;
                        index += 1;
                        guard += 1;
                    }
                    var local = bodyOffset - segmentStart;

                    return loadSegment(index).then(function (frame) {
                        var take = Math.min(frame.byteLength - local, end - cursor);
                        out.set(frame.subarray(local, local + take), cursor - start);
                        cursor += take;

                        return pull();
                    });
                }

                return chain.then(pull);
            }

            /**
             * @brief Wrap the file key for the open vault. Associated data is the decimal file id.
             * @param {number} fileId Shared file id.
             * @return {Promise<string>} Base64url envelope.
             */
            function wrapFor(fileId) {
                var iv = new Uint8Array(12);
                root.crypto.getRandomValues(iv);
                var aad = new TextEncoder().encode(String(fileId));

                return webSubtle().importKey('raw', vaultKey, { name: 'AES-GCM' }, false, ['encrypt']).then(function (wrapKey) {
                    return webSubtle().encrypt(
                        { name: 'AES-GCM', iv: iv, additionalData: aad, tagLength: 128 },
                        wrapKey,
                        fileKeyRaw
                    ).then(function (sealed) {
                        var sealedBytes = new Uint8Array(sealed);
                        var envelope = new Uint8Array(1 + 12 + sealedBytes.byteLength);
                        envelope[0] = 1;
                        envelope.set(iv, 1);
                        envelope.set(sealedBytes, 13);

                        return base64Url(envelope);
                    });
                });
            }

            return {
                cipherSize: expectedLength(plainTotal),
                read: read,
                wrapFor: wrapFor
            };
        });
    }

    /**
     * @brief POST the owner envelope after finalize.
     * @param {number} fileId Shared file id.
     * @param {string} csrf Upload CSRF token.
     * @param {function(number): Promise<string>} wrapFor Envelope builder.
     * @return {Promise<void>}
     * @date 2026-12-10
     * @author Stephane H.
     */
    function storeOwnerWrap(fileId, csrf, wrapFor) {
        return wrapFor(fileId).then(function (wrap) {
            var body = new FormData();
            body.append('_csrf_token', csrf);
            body.append('wrap', wrap);

            return root.fetch('/files/' + String(fileId) + '/zk-key', {
                method: 'POST',
                body: body,
                credentials: 'same-origin',
                headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' }
            }).then(function (response) {
                if (!response.ok) {
                    throw new Error('zk.key_store_failed');
                }
            });
        });
    }

    /**
     * @brief Decode base64url without padding.
     * @param {string} encoded Unpadded base64url.
     * @return {Uint8Array}
     * @date 2026-12-10
     * @author Stephane H.
     */
    function base64UrlToBytes(encoded) {
        var pad = encoded.length % 4;
        var b64 = encoded.replace(/-/g, '+').replace(/_/g, '/');
        if (pad > 0) {
            b64 += '===='.slice(pad);
        }
        var binary = atob(b64);
        var bytes = new Uint8Array(binary.length);
        var i;
        for (i = 0; i < binary.length; i += 1) {
            bytes[i] = binary.charCodeAt(i);
        }

        return bytes;
    }

    /**
     * @brief Keep the X25519 private key in page memory.
     * @param {CryptoKey|null} privateKey Private key, or null to forget it.
     * @return {void}
     * @date 2026-12-10
     * @author Stephane H.
     */
    function setIdentity(privateKey) {
        identityPrivate = privateKey || null;
    }

    /**
     * @brief Whether an X25519 private key is open in this page.
     * @return {boolean}
     * @date 2026-12-10
     * @author Stephane H.
     */
    function hasIdentity() {
        return identityPrivate !== null;
    }

    /**
     * @brief AES-GCM wrap. WebCrypto appends the tag to the ciphertext.
     * @param {Uint8Array} keyRaw 32-byte key.
     * @param {Uint8Array} plain Raw plaintext.
     * @param {Uint8Array} aad Associated data.
     * @return {Promise<string>} Base64url envelope.
     * @date 2026-12-10
     * @author Stephane H.
     */
    function wrapBytes(keyRaw, plain, aad) {
        var iv = new Uint8Array(12);
        root.crypto.getRandomValues(iv);

        return webSubtle().importKey('raw', keyRaw, { name: 'AES-GCM' }, false, ['encrypt']).then(function (key) {
            return webSubtle().encrypt(
                { name: 'AES-GCM', iv: iv, additionalData: aad, tagLength: 128 },
                key,
                plain
            ).then(function (sealed) {
                var sealedBytes = new Uint8Array(sealed);
                var envelope = new Uint8Array(1 + 12 + sealedBytes.byteLength);
                envelope[0] = 1;
                envelope.set(iv, 1);
                envelope.set(sealedBytes, 13);

                return base64Url(envelope);
            });
        });
    }

    /**
     * @brief Open an AES-GCM envelope.
     * @param {Uint8Array} keyRaw 32-byte key.
     * @param {string} wrap Base64url envelope.
     * @param {Uint8Array} aad Associated data.
     * @return {Promise<Uint8Array>}
     * @date 2026-12-10
     * @author Stephane H.
     */
    function unwrapBytes(keyRaw, wrap, aad) {
        var raw = base64UrlToBytes(wrap);
        var iv = raw.subarray(1, 13);
        var sealed = raw.subarray(13);

        return webSubtle().importKey('raw', keyRaw, { name: 'AES-GCM' }, false, ['decrypt']).then(function (key) {
            return webSubtle().decrypt(
                { name: 'AES-GCM', iv: iv, additionalData: aad, tagLength: 128 },
                key,
                sealed
            ).then(function (plain) {
                return new Uint8Array(plain);
            });
        });
    }

    /**
     * @brief Pull exactly n bytes from a stream reader.
     * @param {ReadableStreamDefaultReader} reader Stream reader.
     * @param {{chunks: Uint8Array[]}} state Buffered leftovers.
     * @param {number} size Byte count.
     * @return {Promise<Uint8Array>}
     * @date 2026-12-10
     * @author Stephane H.
     */
    function readExact(reader, state, size) {
        function take() {
            var have = 0;
            var i;
            for (i = 0; i < state.chunks.length; i += 1) {
                have += state.chunks[i].byteLength;
            }
            if (have < size) {
                return reader.read().then(function (step) {
                    if (step.done) {
                        throw new Error('zk.framing_invalid');
                    }
                    state.chunks.push(step.value);

                    return take();
                });
            }
            var out = new Uint8Array(size);
            var filled = 0;
            while (filled < size) {
                var head = state.chunks[0];
                var need = size - filled;
                if (head.byteLength <= need) {
                    out.set(head, filled);
                    filled += head.byteLength;
                    state.chunks.shift();
                } else {
                    out.set(head.subarray(0, need), filled);
                    state.chunks[0] = head.subarray(need);
                    filled += need;
                }
            }

            return out;
        }

        return take();
    }

    /**
     * @brief Decrypt a ZK01 body into a writable file or a Blob.
     * @param {ReadableStream} body Ciphertext stream.
     * @param {Uint8Array} fileKey 32-byte file key.
     * @param {FileSystemWritableFileStream|null} writable Destination, or null to build a Blob.
     * @param {function(string, number)|null} onProgress Phase and percent, or null.
     * @return {Promise<Blob|null>}
     * @date 2026-12-10
     * @author Stephane H.
     */
    function decryptBody(body, fileKey, writable, onProgress) {
        var reader = body.getReader();
        var state = { chunks: [] };
        var parts = [];

        return webSubtle().importKey('raw', fileKey, { name: 'AES-GCM' }, false, ['decrypt']).then(function (aes) {
            return readExact(reader, state, HEADER_BYTES).then(function (header) {
                var view = new DataView(header.buffer, header.byteOffset, header.byteLength);
                var plainTotal = (view.getUint32(8) * 4294967296) + view.getUint32(12);
                var remaining = plainTotal;
                var index = 0;

                function next() {
                    if (remaining <= 0) {
                        if (writable) {
                            return writable.close().then(function () {
                                return null;
                            });
                        }

                        return new Blob(parts);
                    }
                    var segPlain = remaining > PLAIN_CHUNK ? PLAIN_CHUNK : remaining;
                    var frameLen = 12 + segPlain + 16;

                    return readExact(reader, state, frameLen).then(function (frame) {
                        var iv = frame.subarray(0, 12);
                        var sealed = frame.subarray(12);

                        if (typeof onProgress === 'function' && plainTotal > 0) {
                            var donePlain = plainTotal - remaining;
                            onProgress('decrypt', Math.min(99, Math.round(donePlain * 100 / plainTotal)));
                        }

                        return webSubtle().decrypt({
                            name: 'AES-GCM',
                            iv: iv,
                            additionalData: segmentAad(index, segPlain, plainTotal),
                            tagLength: 128
                        }, aes, sealed).then(function (plain) {
                            var bytes = new Uint8Array(plain);
                            remaining -= segPlain;
                            index += 1;
                            if (writable) {
                                return writable.write(bytes).then(next);
                            }
                            parts.push(bytes);

                            return next();
                        });
                    });
                }

                return next();
            });
        });
    }

    /**
     * @brief Save plaintext. Above 512 MiB this requires the file-picker API.
     * @param {string} url Ciphertext URL, grant included.
     * @param {string} fileName Suggested file name.
     * @param {Uint8Array} fileKey 32-byte file key.
     * @param {number} plainBytes Plaintext length.
     * @param {boolean} silent When true, return the blob without starting a download.
     * @param {function(string, number)|null} onProgress Phase and percent, or null.
     * @return {Promise<Blob|null>}
     * @date 2026-12-10
     * @author Stephane H.
     */
    function saveDecryptedDownload(url, fileName, fileKey, plainBytes, silent, onProgress) {
        var open = Promise.resolve(null);
        if (plainBytes > PLAIN_CAP) {
            if (typeof root.showSaveFilePicker !== 'function') {
                return Promise.reject(new Error('zk.too_large'));
            }
            open = root.showSaveFilePicker({ suggestedName: fileName }).then(function (handle) {
                return handle.createWritable();
            });
        }

        return open.then(function (writable) {
            return root.fetch(url, { credentials: 'same-origin' }).then(function (response) {
                if (!response.ok || !response.body) {
                    throw new Error('zk.download_failed');
                }
                var cipherTotal = parseInt(response.headers.get('content-length') || '0', 10);
                var cipherRead = 0;
                var source = response.body.getReader();
                var tracked = new ReadableStream({
                    pull: function (controller) {
                        return source.read().then(function (step) {
                            if (step.done) {
                                controller.close();

                                return;
                            }
                            cipherRead += step.value.byteLength;
                            if (typeof onProgress === 'function') {
                                var receivePercent = cipherTotal > 0
                                    ? Math.min(99, Math.round(cipherRead * 100 / cipherTotal))
                                    : 0;
                                onProgress('receive', receivePercent);
                            }
                            controller.enqueue(step.value);
                        });
                    }
                });
                if (typeof onProgress === 'function') {
                    onProgress('receive', 0);
                }

                return decryptBody(tracked, fileKey, writable, onProgress).then(function (blob) {
                    if (blob && !silent) {
                        var link = root.document.createElement('a');
                        link.href = URL.createObjectURL(blob);
                        link.download = fileName;
                        root.document.body.appendChild(link);
                        link.click();
                        link.remove();
                    }

                    return blob;
                });
            });
        });
    }

    /**
     * @brief Resolve the file key from the owner wrap or the recipient envelope.
     * @param {number} fileId Shared file id.
     * @return {Promise<Uint8Array>}
     * @date 2026-12-10
     * @author Stephane H.
     */
    function fileKeyFor(fileId) {
        if (!vaultKey) {
            return Promise.reject(new Error('zk.vault_locked'));
        }

        return root.fetch('/files/' + String(fileId) + '/zk-key', {
            credentials: 'same-origin',
            headers: { Accept: 'application/json' }
        }).then(function (response) {
            return response.json().then(function (json) {
                if (!response.ok) {
                    throw new Error((json && json.message) || 'zk.key_missing');
                }
                if (json.role === 'owner') {
                    return unwrapBytes(vaultKey, json.wrap, new TextEncoder().encode(String(fileId)));
                }
                if (!identityPrivate) {
                    throw new Error('zk.x25519_unavailable');
                }
                var raw = base64UrlToBytes(json.envelope);
                var ephPub = raw.subarray(0, 32);
                var iv = raw.subarray(32, 44);
                var tag = raw.subarray(44, 60);
                var cipher = raw.subarray(60);
                var sealed = new Uint8Array(cipher.byteLength + tag.byteLength);
                sealed.set(cipher, 0);
                sealed.set(tag, cipher.byteLength);

                return webSubtle().importKey('raw', ephPub, { name: 'X25519' }, true, []).then(function (pub) {
                    return webSubtle().deriveBits({ name: 'X25519', public: pub }, identityPrivate, 256);
                }).then(function (shared) {
                    return webSubtle().importKey('raw', shared, 'HKDF', false, ['deriveBits']);
                }).then(function (hkdf) {
                    return webSubtle().deriveBits({
                        name: 'HKDF',
                        hash: 'SHA-256',
                        salt: ephPub,
                        info: new TextEncoder().encode('sws-zk-file-key')
                    }, hkdf, 256);
                }).then(function (aesRaw) {
                    return webSubtle().importKey('raw', aesRaw, { name: 'AES-GCM' }, false, ['decrypt']);
                }).then(function (aes) {
                    return webSubtle().decrypt({
                        name: 'AES-GCM',
                        iv: iv,
                        additionalData: new TextEncoder().encode(String(fileId)),
                        tagLength: 128
                    }, aes, sealed);
                }).then(function (plain) {
                    return new Uint8Array(plain);
                });
            });
        });
    }

    /**
     * @brief Base64url of the file key, for the URL fragment.
     * @param {number} fileId Shared file id.
     * @return {Promise<string>}
     * @date 2026-12-10
     * @author Stephane H.
     */
    function publicFragment(fileId) {
        return fileKeyFor(fileId).then(function (key) {
            return base64Url(key);
        });
    }

    /**
     * @brief Mint a download grant, then decrypt.
     * @param {number} fileId Shared file id.
     * @param {string} tokenUrl Grant endpoint.
     * @param {string} csrf CSRF token.
     * @param {string} fileName File name.
     * @param {number} plainBytes Plaintext length.
     * @param {boolean} silent When true, return the blob without starting a download.
     * @param {function(string, number)|null} onProgress Phase and percent, or null.
     * @return {Promise<Blob|null>}
     * @date 2026-12-10
     * @author Stephane H.
     */
    function saveOwnedDownload(fileId, tokenUrl, csrf, fileName, plainBytes, silent, onProgress) {
        var body = new URLSearchParams();
        body.append('_csrf_token', csrf);

        return fileKeyFor(fileId).then(function (key) {
            return root.fetch(tokenUrl, {
                method: 'POST',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    Accept: 'application/json',
                    'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8'
                },
                body: body.toString(),
                credentials: 'same-origin'
            }).then(function (response) {
                return response.json().then(function (json) {
                    if (!response.ok || !json || json.status !== 'ok') {
                        throw new Error((json && json.message) || 'download.grant_failed');
                    }
                    var grant = json.download_grant || json.download_token || '';
                    var downloadUrl = json.download_url || '';
                    if (grant && downloadUrl.indexOf('g=') < 0) {
                        downloadUrl += (downloadUrl.indexOf('?') >= 0 ? '&' : '?') + 'g=' + encodeURIComponent(grant);
                    }

                    return saveDecryptedDownload(downloadUrl, fileName, key, plainBytes, silent, onProgress);
                });
            });
        });
    }

    /**
     * @brief Decrypt into a blob URL for preview, within the size cap.
     * @param {number} fileId Shared file id.
     * @param {string} tokenUrl Grant endpoint.
     * @param {string} csrf CSRF token.
     * @param {string} fileName File name.
     * @param {number} plainBytes Plaintext length.
     * @param {string} kind Preview kind.
     * @return {Promise<void>}
     * @date 2026-12-10
     * @author Stephane H.
     */
    function previewOwned(fileId, tokenUrl, csrf, fileName, plainBytes, kind) {
        var cap = kind === 'text' ? TEXT_CAP : PLAIN_CAP;
        if (plainBytes > cap) {
            return Promise.reject(new Error('zk.too_large'));
        }

        return saveOwnedDownload(fileId, tokenUrl, csrf, fileName, plainBytes, true).then(function (blob) {
            if (!blob) {
                return;
            }
            var url = URL.createObjectURL(blob);
            root.open(url, '_blank', 'noopener');
        });
    }

    /**
     * @brief Encrypt plaintext with an existing 32-byte file key.
     * @param {Uint8Array} plainBytes UTF-8 plaintext.
     * @param {Uint8Array} fileKeyRaw File key.
     * @return {Promise<Uint8Array>}
     * @date 2026-12-10
     * @author Stephane H.
     */
    function encryptBytes(plainBytes, fileKeyRaw) {
        var plainTotal = plainBytes.byteLength;
        var cipher = new Uint8Array(expectedLength(plainTotal));
        cipher.set(headerBytes(plainTotal), 0);

        return webSubtle().importKey('raw', fileKeyRaw, { name: 'AES-GCM' }, false, ['encrypt']).then(function (cryptoKey) {
            var index = 0;
            var cursor = HEADER_BYTES;

            function next() {
                if (index * PLAIN_CHUNK >= plainTotal && plainTotal !== 0) {
                    return cipher;
                }
                if (plainTotal === 0) {
                    return cipher;
                }
                var plainStart = index * PLAIN_CHUNK;
                var plainLen = Math.min(PLAIN_CHUNK, plainTotal - plainStart);
                if (plainLen <= 0) {
                    return cipher;
                }
                var iv = new Uint8Array(12);
                root.crypto.getRandomValues(iv);

                return webSubtle().encrypt(
                    { name: 'AES-GCM', iv: iv, additionalData: segmentAad(index, plainLen, plainTotal), tagLength: 128 },
                    cryptoKey,
                    plainBytes.subarray(plainStart, plainStart + plainLen)
                ).then(function (sealed) {
                    var sealedBytes = new Uint8Array(sealed);
                    cipher.set(iv, cursor);
                    cipher.set(sealedBytes, cursor + 12);
                    cursor += 12 + sealedBytes.byteLength;
                    index += 1;

                    return next();
                });
            }

            return next();
        });
    }

    /**
     * @brief CRC-32 (IEEE) of a byte array.
     * @param {Uint8Array} bytes Input.
     * @return {number}
     * @date 2026-12-10
     * @author Stephane H.
     */
    function crc32(bytes) {
        var table = crc32.table;
        if (!table) {
            table = new Uint32Array(256);
            var i;
            var c;
            var k;
            for (i = 0; i < 256; i += 1) {
                c = i;
                for (k = 0; k < 8; k += 1) {
                    c = (c & 1) ? (0xedb88320 ^ (c >>> 1)) : (c >>> 1);
                }
                table[i] = c >>> 0;
            }
            crc32.table = table;
        }
        var crc = 0xffffffff;
        var n;
        for (n = 0; n < bytes.length; n += 1) {
            crc = table[(crc ^ bytes[n]) & 0xff] ^ (crc >>> 8);
        }

        return (crc ^ 0xffffffff) >>> 0;
    }

    /**
     * @brief Write a little-endian unsigned integer.
     * @param {Uint8Array} out Destination.
     * @param {number} offset Offset.
     * @param {number} value Value.
     * @param {number} width Byte width 2 or 4.
     * @return {void}
     * @date 2026-12-10
     * @author Stephane H.
     */
    function writeLe(out, offset, value, width) {
        var i;
        for (i = 0; i < width; i += 1) {
            out[offset + i] = (value >>> (8 * i)) & 0xff;
        }
    }

    /**
     * @brief Build an uncompressed ZIP from named plaintext files.
     * @param {Array<{name: string, bytes: Uint8Array}>} files Entries.
     * @return {Blob}
     * @date 2026-12-10
     * @author Stephane H.
     */
    function zipStore(files) {
        var locals = [];
        var centrals = [];
        var offset = 0;
        var now = new Date();
        var dosTime = (now.getHours() << 11) | (now.getMinutes() << 5) | Math.floor(now.getSeconds() / 2);
        var dosDate = ((now.getFullYear() - 1980) << 9) | ((now.getMonth() + 1) << 5) | now.getDate();
        files.forEach(function (file) {
            var nameBytes = new TextEncoder().encode(file.name.replace(/\\/g, '/'));
            var data = file.bytes;
            var crc = crc32(data);
            var local = new Uint8Array(30 + nameBytes.byteLength);
            writeLe(local, 0, 0x04034b50, 4);
            writeLe(local, 4, 20, 2);
            writeLe(local, 6, 0x0800, 2);
            writeLe(local, 8, 0, 2);
            writeLe(local, 10, dosTime, 2);
            writeLe(local, 12, dosDate, 2);
            writeLe(local, 14, crc, 4);
            writeLe(local, 18, data.byteLength, 4);
            writeLe(local, 22, data.byteLength, 4);
            writeLe(local, 26, nameBytes.byteLength, 2);
            writeLe(local, 28, 0, 2);
            local.set(nameBytes, 30);
            var central = new Uint8Array(46 + nameBytes.byteLength);
            writeLe(central, 0, 0x02014b50, 4);
            writeLe(central, 4, 20, 2);
            writeLe(central, 6, 20, 2);
            writeLe(central, 8, 0x0800, 2);
            writeLe(central, 10, 0, 2);
            writeLe(central, 12, dosTime, 2);
            writeLe(central, 14, dosDate, 2);
            writeLe(central, 16, crc, 4);
            writeLe(central, 20, data.byteLength, 4);
            writeLe(central, 24, data.byteLength, 4);
            writeLe(central, 28, nameBytes.byteLength, 2);
            writeLe(central, 42, offset, 4);
            central.set(nameBytes, 46);
            locals.push(local, data);
            centrals.push(central);
            offset += local.byteLength + data.byteLength;
        });
        var centralSize = 0;
        centrals.forEach(function (part) {
            centralSize += part.byteLength;
        });
        var eocd = new Uint8Array(22);
        writeLe(eocd, 0, 0x06054b50, 4);
        writeLe(eocd, 8, files.length, 2);
        writeLe(eocd, 10, files.length, 2);
        writeLe(eocd, 12, centralSize, 4);
        writeLe(eocd, 16, offset, 4);
        var parts = locals.concat(centrals);
        parts.push(eocd);

        return new Blob(parts, { type: 'application/zip' });
    }

    /**
     * @brief Download a Blob under a file name.
     * @param {Blob} blob File body.
     * @param {string} fileName Name.
     * @return {void}
     * @date 2026-12-10
     * @author Stephane H.
     */
    function triggerBlobDownload(blob, fileName) {
        var link = root.document.createElement('a');
        link.href = URL.createObjectURL(blob);
        link.download = fileName;
        root.document.body.appendChild(link);
        link.click();
        link.remove();
    }

    /**
     * @brief Fetch plaintext for one archive entry, decrypting ZK01 in this page.
     * @param {{fileId: number, entryName: string, size: number, storageFormat: string}} entry Manifest row.
     * @param {string} tokenUrl Grant URL.
     * @param {string} csrf CSRF token.
     * @return {Promise<{name: string, bytes: Uint8Array}>}
     * @date 2026-12-10
     * @author Stephane H.
     */
    function loadZipEntry(entry, tokenUrl, csrf) {
        if (entry.storageFormat === 'zk01') {
            return saveOwnedDownload(entry.fileId, tokenUrl, csrf, entry.entryName, entry.size, true).then(function (blob) {
                if (!blob) {
                    throw new Error('zk.download_failed');
                }

                return blob.arrayBuffer().then(function (buffer) {
                    return { name: entry.entryName, bytes: new Uint8Array(buffer) };
                });
            });
        }
        var body = new URLSearchParams();
        body.append('_csrf_token', csrf);

        return root.fetch(tokenUrl, {
            method: 'POST',
            headers: {
                'X-Requested-With': 'XMLHttpRequest',
                Accept: 'application/json',
                'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8'
            },
            body: body.toString(),
            credentials: 'same-origin'
        }).then(function (response) {
            return response.json().then(function (json) {
                if (!response.ok || !json || json.status !== 'ok') {
                    throw new Error((json && json.message) || 'download.grant_failed');
                }
                var grant = json.download_grant || json.download_token || '';
                var downloadUrl = json.download_url || '';
                if (grant && downloadUrl.indexOf('g=') < 0) {
                    downloadUrl += (downloadUrl.indexOf('?') >= 0 ? '&' : '?') + 'g=' + encodeURIComponent(grant);
                }

                return root.fetch(downloadUrl, { credentials: 'same-origin' }).then(function (fileResponse) {
                    if (!fileResponse.ok) {
                        throw new Error('zk.download_failed');
                    }

                    return fileResponse.arrayBuffer().then(function (buffer) {
                        return { name: entry.entryName, bytes: new Uint8Array(buffer) };
                    });
                });
            });
        });
    }

    /**
     * @brief Assemble a ZIP in the browser for a selection that includes ZK01 files.
     * @param {Array<{fileId: number, entryName: string, size: number, storageFormat: string}>} entries Manifest.
     * @param {number} totalBytes Sum of plaintext sizes.
     * @param {string} fileName ZIP name.
     * @param {string} tokenTemplate Grant URL with 999999.
     * @param {string} csrf CSRF token.
     * @return {Promise<void>}
     * @date 2026-12-10
     * @author Stephane H.
     */
    function zipSelection(entries, totalBytes, fileName, tokenTemplate, csrf) {
        var rows = (entries || []).slice();
        var live = root.document.getElementById('files-live-region');
        var vaultOn = live && live.getAttribute('data-zk-vault') === '1';
        if (!hasVaultKey()) {
            rows = rows.filter(function (row) {
                return row.storageFormat !== 'zk01';
            });
            if (rows.length === 0) {
                return Promise.reject(new Error(vaultOn ? 'zk.vault_locked' : 'zk.server_blind'));
            }
        }
        if (totalBytes > PLAIN_CAP) {
            var zkSum = 0;
            rows.forEach(function (row) {
                zkSum += Number(row.size) || 0;
            });
            if (zkSum > PLAIN_CAP) {
                return Promise.reject(new Error('zk.too_large'));
            }
        }

        var chain = Promise.resolve([]);
        rows.forEach(function (entry) {
            chain = chain.then(function (acc) {
                var url = tokenTemplate.replace('999999', String(entry.fileId));

                return loadZipEntry(entry, url, csrf).then(function (part) {
                    acc.push(part);

                    return acc;
                });
            });
        });

        return chain.then(function (parts) {
            triggerBlobDownload(zipStore(parts), fileName || 'files-selection.zip');
        });
    }

    /**
     * @brief Wrap the file key to each recipient public key and store the envelopes.
     * @param {number} fileId Shared file id.
     * @param {string} csrf Upload CSRF token.
     * @param {string} recipientsUrl Recipient list URL.
     * @return {Promise<void>}
     * @date 2026-12-10
     * @author Stephane H.
     */
    function shareStoredFile(fileId, csrf, recipientsUrl) {
        return fileKeyFor(fileId).then(function (fileKey) {
            return root.fetch(recipientsUrl, {
                credentials: 'same-origin',
                headers: { Accept: 'application/json' }
            }).then(function (response) {
                return response.json().then(function (json) {
                    if (!response.ok) {
                        throw new Error('zk.share_failed');
                    }
                    var rows = (json && json.recipients) || [];
                    var chain = Promise.resolve();
                    rows.forEach(function (row) {
                        chain = chain.then(function () {
                            if (!row.publicKey) {
                                return;
                            }

                            return wrapForRecipient(fileId, fileKey, row.publicKey).then(function (envelope) {
                                var body = new FormData();
                                body.append('_csrf_token', csrf);
                                body.append('grantee_user_id', String(row.userId));
                                body.append('envelope', envelope);

                                return root.fetch('/files/' + String(fileId) + '/zk-grants', {
                                    method: 'POST',
                                    body: body,
                                    credentials: 'same-origin',
                                    headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' }
                                }).then(function (stored) {
                                    if (!stored.ok) {
                                        throw new Error('zk.share_failed');
                                    }
                                });
                            });
                        });
                    });

                    return chain;
                });
            });
        });
    }

    /**
     * @brief X25519 plus HKDF wrap of a file key.
     * @param {number} fileId Shared file id, used as associated data.
     * @param {Uint8Array} fileKey File key.
     * @param {string} publicKeyB64 Recipient public key, base64url.
     * @return {Promise<string>}
     * @date 2026-12-10
     * @author Stephane H.
     */
    function wrapForRecipient(fileId, fileKey, publicKeyB64) {
        var pubBytes = base64UrlToBytes(publicKeyB64);

        return webSubtle().generateKey({ name: 'X25519' }, true, ['deriveBits']).then(function (pair) {
            return webSubtle().exportKey('raw', pair.publicKey).then(function (eph) {
                var ephPub = new Uint8Array(eph);

                return webSubtle().importKey('raw', pubBytes, { name: 'X25519' }, true, []).then(function (pub) {
                    return webSubtle().deriveBits({ name: 'X25519', public: pub }, pair.privateKey, 256);
                }).then(function (shared) {
                    return webSubtle().importKey('raw', shared, 'HKDF', false, ['deriveBits']);
                }).then(function (hkdf) {
                    return webSubtle().deriveBits({
                        name: 'HKDF',
                        hash: 'SHA-256',
                        salt: ephPub,
                        info: new TextEncoder().encode('sws-zk-file-key')
                    }, hkdf, 256);
                }).then(function (aesRaw) {
                    var iv = new Uint8Array(12);
                    root.crypto.getRandomValues(iv);

                    return webSubtle().importKey('raw', aesRaw, { name: 'AES-GCM' }, false, ['encrypt']).then(function (aes) {
                        return webSubtle().encrypt({
                            name: 'AES-GCM',
                            iv: iv,
                            additionalData: new TextEncoder().encode(String(fileId)),
                            tagLength: 128
                        }, aes, fileKey).then(function (sealedBuf) {
                            var sealed = new Uint8Array(sealedBuf);
                            var tag = sealed.subarray(sealed.byteLength - 16);
                            var cipher = sealed.subarray(0, sealed.byteLength - 16);
                            var envelope = new Uint8Array(32 + 12 + 16 + 32);
                            envelope.set(ephPub, 0);
                            envelope.set(iv, 32);
                            envelope.set(tag, 44);
                            envelope.set(cipher, 60);

                            return base64Url(envelope);
                        });
                    });
                });
            });
        });
    }

    /**
     * @brief Open an X25519 private key wrapped by the vault key.
     * @param {string} wrap Base64url envelope.
     * @return {Promise<void>}
     * @date 2026-12-10
     * @author Stephane H.
     */
    function openIdentity(wrap) {
        if (!wrap) {
            setIdentity(null);

            return Promise.resolve();
        }

        return unwrapBytes(vaultKey, wrap, new TextEncoder().encode('x25519-private')).then(function (raw) {
            return webSubtle().importKey('raw', raw, { name: 'X25519' }, false, ['deriveBits']);
        }).then(function (key) {
            setIdentity(key);
        });
    }

    root.Zk01 = {
        expectedLength: expectedLength,
        setVaultKey: setVaultKey,
        hasVaultKey: hasVaultKey,
        prepareFile: prepareFile,
        storeOwnerWrap: storeOwnerWrap,
        setIdentity: setIdentity,
        hasIdentity: hasIdentity,
        openIdentity: openIdentity,
        wrapBytes: wrapBytes,
        unwrapBytes: unwrapBytes,
        base64Url: base64Url,
        base64UrlToBytes: base64UrlToBytes,
        publicFragment: publicFragment,
        fileKeyFor: fileKeyFor,
        saveDecryptedDownload: saveDecryptedDownload,
        saveOwnedDownload: saveOwnedDownload,
        previewOwned: previewOwned,
        shareStoredFile: shareStoredFile,
        encryptBytes: encryptBytes,
        zipSelection: zipSelection
    };
}(window));
