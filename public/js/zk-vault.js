/**
 * Vault unlock. The secret and the vault key stay in this page.
 *
 * @date 2026-12-10
 * @author Stephane H.
 */
(function (root) {
    'use strict';

    var MEMORY_KIB = 19456;
    var ITERATIONS = 2;
    var vaultRecord = null;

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

    /**
     * @brief Whether vault crypto can run. Production HTTP stays false.
     * @return {boolean}
     * @date 2026-12-14
     * @author Stephane H.
     */
    function hasVaultSubtle() {
        return !!(root.crypto && root.crypto.subtle) || !!root.ZkDevSubtle;
    }

    /**
     * @brief Argon2id of the vault secret or a share password.
     * @param {string} secret Secret typed in this page.
     * @param {Uint8Array} salt 16-byte salt.
     * @return {Promise<Uint8Array>}
     * @date 2026-12-10
     * @author Stephane H.
     */
    function argon(secret, salt) {
        if (!root.hashwasm || typeof root.hashwasm.argon2id !== 'function') {
            return Promise.reject(new Error('zk.argon_unavailable'));
        }

        return root.hashwasm.argon2id({
            password: secret,
            salt: salt,
            parallelism: 1,
            iterations: ITERATIONS,
            memorySize: MEMORY_KIB,
            hashLength: 32,
            outputType: 'binary'
        }).then(function (bytes) {
            return new Uint8Array(bytes);
        });
    }

    /**
     * @brief Upload CSRF token already rendered for this page.
     * @return {string}
     * @date 2026-12-10
     * @author Stephane H.
     */
    function uploadCsrf() {
        var input = root.document.querySelector('#files-upload-form input[name="_csrf_token"]');

        return input ? input.value : '';
    }

    /**
     * @brief Store a share-password envelope. The password is not posted.
     * @param {number} fileId Shared file id.
     * @param {string} csrf Upload CSRF token.
     * @param {string} password Password kept in this page.
     * @return {Promise<void>}
     * @date 2026-12-10
     * @author Stephane H.
     */
    function storeSharePassword(fileId, csrf, password) {
        var salt = new Uint8Array(16);
        root.crypto.getRandomValues(salt);

        return argon(password, salt).then(function (derived) {
            return root.Zk01.publicFragment(fileId).then(function (fragment) {
                return root.Zk01.wrapBytes(
                    derived,
                    root.Zk01.base64UrlToBytes(fragment),
                    new TextEncoder().encode('zk-share-password')
                );
            }).then(function (wrap) {
                var body = new FormData();
                body.append('_csrf_token', csrf);
                body.append('salt', root.Zk01.base64Url(salt));
                body.append('memoryKiB', String(MEMORY_KIB));
                body.append('iterations', String(ITERATIONS));
                body.append('parallelism', '1');
                body.append('wrap', wrap);

                return root.fetch('/files/' + String(fileId) + '/zk-share-password', {
                    method: 'POST',
                    body: body,
                    credentials: 'same-origin',
                    headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' }
                }).then(function (response) {
                    if (!response.ok) {
                        throw new Error('zk.share_failed');
                    }
                });
            });
        });
    }

    /**
     * @brief Open a file key from a share-password envelope.
     * @param {string} password Password typed on the public page.
     * @param {{salt: string, wrap: string}} share Stored envelope parameters.
     * @return {Promise<Uint8Array>}
     * @date 2026-12-10
     * @author Stephane H.
     */
    function openSharePassword(password, share) {
        return argon(password, root.Zk01.base64UrlToBytes(share.salt)).then(function (derived) {
            return root.Zk01.unwrapBytes(
                derived,
                share.wrap,
                new TextEncoder().encode('zk-share-password')
            );
        });
    }

    /**
     * @brief Build an X25519 key pair and wrap the private key with the vault key.
     * @param {Uint8Array} vaultKey Vault key.
     * @return {Promise<{publicKey: string, privateWrap: string}|null>}
     * @date 2026-12-10
     * @author Stephane H.
     */
    function createIdentity(vaultKey) {
        var generate;
        try {
            generate = webSubtle().generateKey({ name: 'X25519' }, true, ['deriveBits']);
        } catch (error) {
            return Promise.resolve(null);
        }

        return Promise.resolve(generate).then(function (pair) {
            return webSubtle().exportKey('raw', pair.publicKey).then(function (pub) {
                return webSubtle().exportKey('raw', pair.privateKey).then(function (priv) {
                    return root.Zk01.wrapBytes(
                        vaultKey,
                        new Uint8Array(priv),
                        new TextEncoder().encode('x25519-private')
                    ).then(function (privateWrap) {
                        return {
                            publicKey: root.Zk01.base64Url(new Uint8Array(pub)),
                            privateWrap: privateWrap
                        };
                    });
                });
            });
        }).catch(function () {
            return null;
        });
    }

    /**
     * @brief Absolute URL of a script tag whose src contains the given path.
     * @param {string} path Path fragment without the cache query string.
     * @return {string} Empty when this page did not load that script.
     * @date 2026-12-10
     * @author Stephane H.
     */
    function servedScriptUrl(path) {
        var nodes = root.document.querySelectorAll('script[src]');
        var index;
        for (index = 0; index < nodes.length; index++) {
            var src = nodes[index].getAttribute('src') || '';
            if (src.indexOf(path) !== -1) {
                return nodes[index].src || '';
            }
        }

        return '';
    }

    /**
     * @brief Lower-case hex of a SHA-256 digest.
     * @param {Uint8Array} bytes Raw digest bytes.
     * @return {string}
     * @date 2026-12-10
     * @author Stephane H.
     */
    function bytesToHex(bytes) {
        var hex = '';
        var alphabet = '0123456789abcdef';
        var index;
        for (index = 0; index < bytes.length; index++) {
            hex += alphabet.charAt(bytes[index] >> 4);
            hex += alphabet.charAt(bytes[index] & 15);
        }
        if (hex.length !== 64) {
            throw new Error('zk.fingerprint_missing');
        }

        return hex;
    }

    /**
     * @brief SHA-256 of the vault scripts as this tab received them.
     * The query string is not hashed. An empty body or a failed fetch rejects.
     * @return {Promise<string>} Lower-case hex of the concatenated response bodies.
     * @date 2026-12-10
     * @author Stephane H.
     */
    function receivedScriptFingerprint() {
        var paths = [
            'js/vendor/hash-wasm-argon2-4.12.0.js',
            'js/zk01.js',
            'js/zk-vault.js'
        ];
        var urls = [];
        var index;
        for (index = 0; index < paths.length; index++) {
            var url = servedScriptUrl(paths[index]);
            if (url === '') {
                return Promise.reject(new Error('zk.fingerprint_missing'));
            }
            urls.push(url);
        }

        return Promise.all(urls.map(function (url) {
            return root.fetch(url, { credentials: 'same-origin' }).then(function (response) {
                if (!response.ok) {
                    throw new Error('zk.fingerprint_missing');
                }

                return response.arrayBuffer();
            });
        })).then(function (buffers) {
            var total = 0;
            var cursor;
            for (cursor = 0; cursor < buffers.length; cursor++) {
                if (!buffers[cursor] || buffers[cursor].byteLength === 0) {
                    throw new Error('zk.fingerprint_missing');
                }
                total += buffers[cursor].byteLength;
            }
            var joined = new Uint8Array(total);
            var offset = 0;
            for (cursor = 0; cursor < buffers.length; cursor++) {
                joined.set(new Uint8Array(buffers[cursor]), offset);
                offset += buffers[cursor].byteLength;
            }
            if (!hasVaultSubtle()) {
                throw new Error('zk.fingerprint_missing');
            }

            return webSubtle().digest('SHA-256', joined);
        }).then(function (digest) {
            return bytesToHex(new Uint8Array(digest));
        });
    }

    /**
     * @brief Show the fingerprint and unlock or create the vault.
     * @return {void}
     * @date 2026-12-10
     * @author Stephane H.
     */
    function boot() {
        var modal = root.document.getElementById('zk-vault-modal');
        if (!modal || !root.Zk01 || !root.bootstrap) {
            return;
        }
        var checkModal = root.document.getElementById('zk-vault-check-modal');
        var hashNode = checkModal ? checkModal.querySelector('[data-zk-fingerprint]') : null;
        var checkError = checkModal ? checkModal.querySelector('[data-zk-check-error]') : null;
        var verifyButton = modal.querySelector('[data-zk-verify]');
        var checkDialog = checkModal ? root.bootstrap.Modal.getOrCreateInstance(checkModal) : null;
        var secretNew = modal.querySelector('[data-zk-secret-new]');
        var secretConfirm = modal.querySelector('[data-zk-secret-confirm]');
        var continueButton = modal.querySelector('[data-zk-continue]');
        var finishButton = modal.querySelector('[data-zk-finish]');
        var cancelButton = modal.querySelector('[data-zk-cancel]');
        var laterButton = modal.querySelector('[data-zk-later]');
        var copyButton = modal.querySelector('[data-zk-copy]');
        var recoveryLost = modal.querySelector('[data-zk-recovery-lost]');
        var recoveryStored = false;
        var createStep = modal.querySelector('[data-zk-create-step="1"]');
        var createNext = modal.querySelector('[data-zk-create-step="2"]');
        var unlockPanel = modal.querySelector('[data-zk-unlock-panel]');
        var secretInput = modal.querySelector('[data-zk-secret]');
        var recoveryInput = modal.querySelector('[data-zk-recovery-input]');
        var submit = modal.querySelector('[data-zk-submit]');
        var errorBox = modal.querySelector('[data-zk-error]');
        var recoveryBox = modal.querySelector('[data-zk-recovery-box]');
        var recoveryCode = modal.querySelector('[data-zk-recovery-code]');
        var recoveryCheck = modal.querySelector('[data-zk-recovery-check]');
        var csrf = modal.querySelector('[data-zk-csrf]');
        var openedKeyText = '';
        var dialog = root.bootstrap.Modal.getOrCreateInstance(modal);
        var reopen = root.document.getElementById('zk-vault-reopen');
        if (reopen) {
            reopen.addEventListener('click', function () {
                reopen.classList.add('d-none');
                dialog.show();
            });
        }
        modal.addEventListener('hidden.bs.modal', function () {
            if (secretNew) {
                secretNew.value = '';
            }
            if (secretConfirm) {
                secretConfirm.value = '';
            }
            clearKeepChoice();
            showVaultMode();
            if (reopen && !root.Zk01.hasVaultKey()) {
                reopen.classList.remove('d-none');
            }
        });

        /**
         * @brief Uncheck every keep box so the next opening starts blank.
         * @return {void}
         * @date 2026-12-14
         * @author Stephane H.
         */
        function clearKeepChoice() {
            var boxes = modal.querySelectorAll('[data-zk-keep]');
            var index;
            for (index = 0; index < boxes.length; index++) {
                boxes[index].checked = false;
            }
        }

        /**
         * @brief Account id of this files page. Empty on godview, where the vault is not restored.
         * @return {string}
         * @date 2026-12-14
         * @author Stephane H.
         */
        function currentUserId() {
            var live = root.document.getElementById('files-live-region');
            if (!live || live.getAttribute('data-zk-vault') !== '1') {
                return '';
            }

            return String(live.getAttribute('data-files-admin-session-user-id') || '').trim();
        }

        /**
         * @brief Storage name for one account. Another account does not read this entry.
         * @param {string} userId Account id.
         * @return {string}
         * @date 2026-12-14
         * @author Stephane H.
         */
        function keepStorageName(userId) {
            return 'zk-vault-keep.' + userId;
        }

        /**
         * @brief Whether a visible keep box is checked.
         * @return {boolean}
         * @date 2026-12-14
         * @author Stephane H.
         */
        function keepChosen() {
            var boxes = modal.querySelectorAll('[data-zk-keep]');
            var index;
            for (index = 0; index < boxes.length; index++) {
                if (boxes[index].checked) {
                    return true;
                }
            }

            return false;
        }

        /**
         * @brief Remember the opened vault key bytes. The typed secret is not stored.
         * @param {Uint8Array} rawBytes 32-byte vault key.
         * @return {void}
         * @date 2026-12-14
         * @author Stephane H.
         */
        function noteOpenedKey(rawBytes) {
            openedKeyText = root.Zk01.base64Url(rawBytes);
        }

        /**
         * @brief Write or drop this account's opened key. A missing box removes the stored key.
         * @return {void}
         * @date 2026-12-14
         * @author Stephane H.
         */
        function persistKeepChoice() {
            var userId = currentUserId();
            if (userId === '' || !root.localStorage) {
                return;
            }
            try {
                if (!keepChosen() || openedKeyText === '') {
                    root.localStorage.removeItem(keepStorageName(userId));

                    return;
                }
                root.localStorage.setItem(keepStorageName(userId), openedKeyText);
            } catch (ignore) {
            }
        }

        /**
         * @brief Drop this account's opened key after the vault creation is abandoned.
         * @return {void}
         * @date 2026-12-14
         * @author Stephane H.
         */
        function forgetKeptKey() {
            var userId = currentUserId();
            if (userId === '' || !root.localStorage) {
                return;
            }
            try {
                root.localStorage.removeItem(keepStorageName(userId));
            } catch (ignore) {
            }
        }

        /**
         * @brief Read a 32-byte opened key for this account. Anything else is ignored.
         * @param {string} userId Account id.
         * @return {Uint8Array|null}
         * @date 2026-12-14
         * @author Stephane H.
         */
        function readKeptKey(userId) {
            if (userId === '' || !root.localStorage) {
                return null;
            }
            var stored = '';
            try {
                stored = String(root.localStorage.getItem(keepStorageName(userId)) || '').trim();
            } catch (ignore) {
                return null;
            }
            if (stored === '') {
                return null;
            }
            try {
                var bytes = root.Zk01.base64UrlToBytes(stored);
                if (!bytes || bytes.byteLength !== 32) {
                    return null;
                }

                return bytes;
            } catch (ignore) {
                return null;
            }
        }

        function showError(text) {
            if (!errorBox) {
                return;
            }
            errorBox.textContent = text || '';
            errorBox.classList.toggle('d-none', !text);
        }

        /**
         * @brief Whether the received fingerprint is shown and the comparison box is checked.
         * @return {boolean}
         * @date 2026-12-10
         * @author Stephane H.
         */
        /**
         * @brief Two matching secrets of at least 12 characters.
         * @return {boolean}
         * @date 2026-12-14
         * @author Stephane H.
         */
        function createSecretReady() {
            var first = secretNew ? secretNew.value : '';
            var second = secretConfirm ? secretConfirm.value : '';

            return first.length >= 12 && first === second;
        }

        /**
         * @brief Enable Continuer only when the two secrets match and are long enough.
         * @return {void}
         * @date 2026-12-14
         * @author Stephane H.
         */
        function syncCreateContinue() {
            if (continueButton) {
                continueButton.disabled = !createSecretReady();
            }
        }

        /**
         * @brief Show the secret step. Nothing is stored.
         * @return {void}
         * @date 2026-12-14
         * @author Stephane H.
         */
        function showCreateStep() {
            if (createStep) {
                createStep.classList.remove('d-none');
            }
            if (createNext) {
                createNext.classList.add('d-none');
            }
            if (continueButton) {
                continueButton.classList.remove('d-none');
            }
            syncCreateContinue();
        }

        /**
         * @brief Show the next step without creating the vault.
         * @return {void}
         * @date 2026-12-14
         * @author Stephane H.
         */
        function showCreateNext() {
            if (!createSecretReady()) {
                syncCreateContinue();

                return;
            }
            var secret = secretNew ? secretNew.value : '';
            if (continueButton) {
                continueButton.disabled = true;
            }
            create(secret, csrf ? csrf.value : '').then(function () {
                recoveryStored = true;
                revealRecoveryStep(true);
            }).catch(function () {
                recoveryStored = false;
                if (!hasVaultSubtle()) {
                    syncCreateContinue();
                    showError(modal.getAttribute('data-msg-insecure') || '');

                    return;
                }
                revealRecoveryStep(false);
                showError(modal.getAttribute('data-msg-failed') || '');
            });
        }

        /**
         * @brief Show the recovery step. Plus tard is hidden. Terminer waits for the checkbox.
         * @param {boolean} withKey Whether the one-time key is on screen.
         * @return {void}
         * @date 2026-12-14
         * @author Stephane H.
         */
        function revealRecoveryStep(withKey) {
            if (createStep) {
                createStep.classList.add('d-none');
            }
            if (createNext) {
                createNext.classList.remove('d-none');
            }
            if (unlockPanel) {
                unlockPanel.classList.add('d-none');
            }
            if (laterButton) {
                laterButton.classList.add('d-none');
            }
            if (continueButton) {
                continueButton.classList.add('d-none');
            }
            if (submit) {
                submit.classList.add('d-none');
            }
            if (cancelButton) {
                cancelButton.classList.remove('d-none');
            }
            if (finishButton) {
                finishButton.classList.remove('d-none');
            }
            if (recoveryBox) {
                recoveryBox.classList.toggle('d-none', !withKey);
            }
            if (recoveryLost) {
                recoveryLost.classList.toggle('d-none', withKey);
            }
            if (!withKey && recoveryCheck) {
                recoveryCheck.checked = false;
            }
            syncFinish();
        }

        /**
         * @brief Terminer stays inactive until the key is visible and the box is checked.
         * @return {void}
         * @date 2026-12-14
         * @author Stephane H.
         */
        function syncFinish() {
            var key = recoveryCode ? String(recoveryCode.textContent || '').trim() : '';
            if (finishButton) {
                finishButton.disabled = key === '' || !(recoveryCheck && recoveryCheck.checked);
            }
        }

        /**
         * @brief Post a vault form with the page CSRF token.
         * @param {string} url Path.
         * @param {string} token CSRF token.
         * @return {Promise<void>}
         * @date 2026-12-14
         * @author Stephane H.
         */
        function postVault(url, token) {
            var body = new FormData();
            body.append('_csrf_token', token);

            return root.fetch(url, {
                method: 'POST',
                body: body,
                credentials: 'same-origin',
                headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' }
            }).then(function (response) {
                if (!response.ok) {
                    throw new Error('zk.vault_store_failed');
                }
            });
        }

        /**
         * @brief Creation form when no vault exists. Unlock form otherwise.
         * @return {void}
         * @date 2026-12-14
         * @author Stephane H.
         */
        function showVaultMode() {
            var creating = !(vaultRecord && vaultRecord.configured);
            if (unlockPanel) {
                unlockPanel.classList.toggle('d-none', creating);
            }
            if (createStep) {
                createStep.classList.toggle('d-none', !creating);
            }
            if (createNext) {
                createNext.classList.add('d-none');
            }
            if (continueButton) {
                continueButton.classList.toggle('d-none', !creating);
            }
            if (laterButton) {
                laterButton.classList.toggle('d-none', !creating);
            }
            if (cancelButton) {
                cancelButton.classList.add('d-none');
            }
            if (finishButton) {
                finishButton.classList.add('d-none');
            }
            if (submit) {
                submit.classList.toggle('d-none', creating);
                submit.disabled = false;
                submit.textContent = vaultRecord && vaultRecord.configured
                    ? (modal.getAttribute('data-label-unlock') || '')
                    : (modal.getAttribute('data-label-create') || '');
            }
            syncCreateContinue();
        }

        /**
         * @brief Open the optional check. A missing fingerprint stays in that window.
         * @return {void}
         * @date 2026-12-14
         * @author Stephane H.
         */
        function showOptionalCheck() {
            if (!checkDialog) {
                return;
            }
            if (hashNode) {
                hashNode.textContent = '';
            }
            if (checkError) {
                checkError.textContent = '';
                checkError.classList.add('d-none');
            }
            checkDialog.show();
            receivedScriptFingerprint().then(function (fingerprint) {
                if (hashNode) {
                    hashNode.textContent = String(fingerprint || '');
                }
            }).catch(function () {
                if (hashNode) {
                    hashNode.textContent = '';
                }
                if (checkError) {
                    var checkBody = checkModal ? checkModal.querySelector('[data-msg-fingerprint]') : null;
                    checkError.textContent = checkBody ? (checkBody.getAttribute('data-msg-fingerprint') || '') : '';
                    checkError.classList.remove('d-none');
                }
            });
        }

        if (verifyButton) {
            verifyButton.addEventListener('click', showOptionalCheck);
        }
        if (secretNew) {
            secretNew.addEventListener('input', syncCreateContinue);
        }
        if (secretConfirm) {
            secretConfirm.addEventListener('input', syncCreateContinue);
        }
        if (continueButton) {
            continueButton.addEventListener('click', showCreateNext);
        }

        root.fetch('/account/zk-vault', {
            credentials: 'same-origin',
            headers: { Accept: 'application/json' }
        }).then(function (response) {
            if (!response.ok) {
                throw new Error('zk.vault_unavailable');
            }

            return response.json();
        }).then(function (record) {
            vaultRecord = record || {};
            showVaultMode();
            if (vaultRecord.awaitingRecovery) {
                revealRecoveryStep(false);
                showError('');
                dialog.show();

                return null;
            }
            var kept = vaultRecord.configured ? readKeptKey(currentUserId()) : null;
            if (kept) {
                root.Zk01.setVaultKey(kept);
                noteOpenedKey(kept);

                return root.Zk01.openIdentity(vaultRecord.x25519PrivateWrap).then(function () {
                    if (reopen) {
                        reopen.classList.add('d-none');
                    }
                }, function () {
                    root.Zk01.setVaultKey(null);
                    openedKeyText = '';
                    showError('');
                    dialog.show();
                });
            }
            showError('');
            dialog.show();
        }).catch(function () {
            showError(modal.getAttribute('data-msg-failed') || '');
            dialog.show();
        });

        if (submit) {
            submit.addEventListener('click', function () {
                var secret = secretInput ? secretInput.value : '';
                if (secret === '') {
                    return;
                }
                submit.disabled = true;
                var action = vaultRecord && vaultRecord.configured ? unlock(secret) : create(secret, csrf ? csrf.value : '');
                action.then(function (created) {
                    if (secretInput) {
                        secretInput.value = '';
                    }
                    submit.disabled = false;
                    if (!created) {
                        persistKeepChoice();
                        dialog.hide();
                    }
                }).catch(function () {
                    submit.disabled = false;
                    showError(modal.getAttribute('data-msg-failed') || '');
                });
            });
        }

        if (recoveryCheck) {
            recoveryCheck.addEventListener('change', syncFinish);
        }
        /**
         * @brief Copy the recovery key. The clipboard API is absent on HTTP, so a selection is used there.
         * @param {string} key Recovery key text.
         * @return {void}
         * @date 2026-12-14
         * @author Stephane H.
         */
        function copyRecoveryKey(key) {
            if (root.navigator.clipboard && root.navigator.clipboard.writeText) {
                root.navigator.clipboard.writeText(key);

                return;
            }
            var area = root.document.createElement('textarea');
            area.value = key;
            area.setAttribute('readonly', '');
            root.document.body.appendChild(area);
            area.select();
            root.document.execCommand('copy');
            area.remove();
        }

        if (copyButton) {
            copyButton.addEventListener('click', function () {
                var key = recoveryCode ? String(recoveryCode.textContent || '').trim() : '';
                if (key === '') {
                    return;
                }
                copyRecoveryKey(key);
            });
        }
        if (cancelButton) {
            cancelButton.addEventListener('click', function () {
                var token = csrf ? csrf.value : '';
                var drop = recoveryStored || (vaultRecord && vaultRecord.awaitingRecovery)
                    ? postVault('/account/zk-vault/cancel', token)
                    : Promise.resolve();
                drop.then(function () {
                    root.Zk01.setVaultKey(null);
                    if (vaultRecord) {
                        vaultRecord.configured = false;
                        vaultRecord.awaitingRecovery = false;
                    }
                    recoveryStored = false;
                    if (recoveryCode) {
                        recoveryCode.textContent = '';
                    }
                    forgetKeptKey();
                    dialog.hide();
                }).catch(function () {
                    showError(modal.getAttribute('data-msg-failed') || '');
                });
            });
        }
        if (finishButton) {
            finishButton.addEventListener('click', function () {
                if (finishButton.disabled) {
                    return;
                }
                postVault('/account/zk-vault/confirm', csrf ? csrf.value : '').then(function () {
                    if (vaultRecord) {
                        vaultRecord.awaitingRecovery = false;
                    }
                    recoveryStored = false;
                    persistKeepChoice();
                    dialog.hide();
                }).catch(function () {
                    showError(modal.getAttribute('data-msg-failed') || '');
                });
            });
        }

        if (recoveryInput) {
            recoveryInput.addEventListener('change', function () {
                var raw = root.Zk01.base64UrlToBytes(recoveryInput.value.trim());
                recoveryInput.value = '';
                if (raw.byteLength !== 32) {
                    showError(modal.getAttribute('data-msg-failed') || '');

                    return;
                }
                root.Zk01.setVaultKey(raw);
                noteOpenedKey(raw);
                root.Zk01.openIdentity(vaultRecord && vaultRecord.x25519PrivateWrap).then(function () {
                    persistKeepChoice();
                    dialog.hide();
                }).catch(function () {
                    showError(modal.getAttribute('data-msg-failed') || '');
                });
            });
        }

        /**
         * @brief Create the vault envelope and show the recovery code once.
         * @param {string} secret Vault secret.
         * @param {string} token CSRF token.
         * @return {Promise<void>}
         * @date 2026-12-10
         * @author Stephane H.
         */
        function create(secret, token) {
            var salt = new Uint8Array(16);
            var vaultKey = new Uint8Array(32);
            root.crypto.getRandomValues(salt);
            root.crypto.getRandomValues(vaultKey);

            return argon(secret, salt).then(function (derived) {
                return createIdentity(vaultKey).then(function (identity) {
                    return root.Zk01.wrapBytes(derived, vaultKey, new TextEncoder().encode('vault-key')).then(function (wrap) {
                        var body = new FormData();
                        body.append('_csrf_token', token);
                        body.append('salt', root.Zk01.base64Url(salt));
                        body.append('memoryKiB', String(MEMORY_KIB));
                        body.append('iterations', String(ITERATIONS));
                        body.append('parallelism', '1');
                        body.append('wrap', wrap);
                        if (identity) {
                            body.append('x25519Public', identity.publicKey);
                            body.append('x25519PrivateWrap', identity.privateWrap);
                        }

                        return root.fetch('/account/zk-vault', {
                            method: 'POST',
                            body: body,
                            credentials: 'same-origin',
                            headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' }
                        }).then(function (response) {
                            if (!response.ok) {
                                throw new Error('zk.vault_store_failed');
                            }
                            root.Zk01.setVaultKey(vaultKey);
                            noteOpenedKey(vaultKey);
                            vaultRecord.configured = true;
                            vaultRecord.awaitingRecovery = true;
                            vaultRecord.x25519PrivateWrap = identity ? identity.privateWrap : '';
                            if (recoveryCode) {
                                recoveryCode.textContent = root.Zk01.base64Url(vaultKey);
                            }

                            return root.Zk01.openIdentity(vaultRecord.x25519PrivateWrap).then(function () {
                                return true;
                            }, function () {
                                return true;
                            });
                        });
                    });
                });
            });
        }

        /**
         * @brief Open an existing vault from the secret.
         * @param {string} secret Vault secret.
         * @return {Promise<void>}
         * @date 2026-12-10
         * @author Stephane H.
         */
        function unlock(secret) {
            return argon(secret, root.Zk01.base64UrlToBytes(vaultRecord.salt)).then(function (derived) {
                return root.Zk01.unwrapBytes(derived, vaultRecord.wrap, new TextEncoder().encode('vault-key'));
            }).then(function (vaultKey) {
                root.Zk01.setVaultKey(vaultKey);
                noteOpenedKey(vaultKey);

                return root.Zk01.openIdentity(vaultRecord.x25519PrivateWrap);
            }).then(function () {
                return false;
            });
        }
    }

    /**
     * @brief Decrypt a ZK01 file in the browser and open it.
     * @param {Element} trigger Preview control.
     * @return {void}
     * @date 2026-12-10
     * @author Stephane H.
     */
    function runZkPreview(trigger) {
        var live = root.document.getElementById('files-live-region');
        if (!root.Zk01) {
            return;
        }
        var fileId = parseInt(trigger.getAttribute('data-files-download-id') || '0', 10);
        var bytes = parseInt(trigger.getAttribute('data-files-byte-size') || '0', 10);
        var name = trigger.getAttribute('data-files-download-name') || 'file';
        var kind = trigger.getAttribute('data-zk-kind') || '';
        var template = live ? (live.getAttribute('data-files-download-grant-url-template') || '') : '';
        var csrf = live ? (live.getAttribute('data-files-download-grant-csrf') || '') : '';
        var failed = live ? (live.getAttribute('data-msg-zk-preview-failed') || '') : '';
        var locked = live ? (live.getAttribute('data-msg-vault-locked') || '') : '';
        root.Zk01.previewOwned(fileId, template.replace('999999', String(fileId)), csrf, name, bytes, kind).catch(function (error) {
            var code = error && error.message ? String(error.message) : '';
            if (live) {
                live.textContent = code === 'zk.vault_locked' ? (locked || code) : (failed || code || 'zk.preview_failed');
            }
        });
    }

    root.document.addEventListener('click', function (event) {
        var button = event.target && event.target.closest ? event.target.closest('[data-zk-preview]') : null;
        if (!button) {
            return;
        }
        event.preventDefault();
        event.stopPropagation();
        event.stopImmediatePropagation();
        runZkPreview(button);
    }, true);

    root.document.addEventListener('keydown', function (event) {
        if (event.key !== 'Enter' && event.key !== ' ') {
            return;
        }
        var active = root.document.activeElement;
        if (!active || !active.hasAttribute || !active.hasAttribute('data-zk-preview')) {
            return;
        }
        event.preventDefault();
        event.stopPropagation();
        event.stopImmediatePropagation();
        runZkPreview(active);
    }, true);

    if (root.document.readyState === 'loading') {
        root.document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }

    root.ZkSharePassword = {
        store: storeSharePassword,
        open: openSharePassword,
        uploadCsrf: uploadCsrf
    };
}(window));
