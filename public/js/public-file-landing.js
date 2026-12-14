(function () {
    'use strict';

    var root = document.getElementById('public-landing-root');
    if (!root) {
        return;
    }

    var publicToken = root.getAttribute('data-public-token') || '';
    var endpointChallenge = root.getAttribute('data-endpoint-challenge') || '';
    var endpointVerify = root.getAttribute('data-endpoint-verify') || '';
    var endpointVerifyPassword = root.getAttribute('data-endpoint-verify-password') || '';
    var apiMsgs = {};
    try {
        apiMsgs = JSON.parse(root.getAttribute('data-api-msgs') || '{}');
    } catch (e) {
        apiMsgs = {};
    }

    var sendBtn = document.getElementById('public-landing-send');
    var verifyBtn = document.getElementById('public-landing-verify');
    var downloadLink = document.getElementById('public-landing-download');
    var emailInput = document.getElementById('public-landing-email');
    var codeInput = document.getElementById('public-landing-code');
    var alertBox = document.getElementById('public-landing-alert');
    var passwordSection = document.getElementById('public-landing-share-password-section');
    var passwordInput = document.getElementById('public-landing-share-password');
    var passwordBtn = document.getElementById('public-landing-submit-share-password');

    var challengeId = 0;
    var pendingZk = null;
    var preAuthToken = '';

    function msg(key, fallback) {
        return apiMsgs[key] || fallback || key;
    }

    function showAlert(text, isError) {
        if (!alertBox) {
            return;
        }
        alertBox.textContent = text;
        alertBox.className = isError ? 'alert alert-danger' : 'alert alert-success';
        alertBox.classList.remove('d-none');
    }

    function postJson(url, payload) {
        return fetch(url, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json'
            },
            body: JSON.stringify(payload),
            credentials: 'same-origin'
        }).then(function (response) {
            return response.json().catch(function () {
                return {};
            }).then(function (json) {
                return { ok: response.ok, status: response.status, json: json };
            });
        });
    }

    function revealDownload(data) {
        if (!downloadLink) {
            showAlert(msg('download.authorized', ''), false);
            return;
        }

        if (data.storageFormat === 'zk01') {
            var zkGrant = data.download_grant || '';
            var zkUrl = data.downloadUrl || '';
            if (zkGrant && zkUrl.indexOf('g=') < 0) {
                zkUrl += (zkUrl.indexOf('?') >= 0 ? '&' : '?') + 'g=' + encodeURIComponent(zkGrant);
            }
            pendingZk = {
                url: zkUrl,
                fileName: data.fileName || 'download.bin',
                bytes: Number(data.bytes) || 0,
                share: data.zkShare || null
            };
            var fragment = window.location.hash ? window.location.hash.replace(/^#/, '') : '';
            if (fragment !== '' && window.Zk01) {
                window.Zk01.saveDecryptedDownload(
                    zkUrl,
                    pendingZk.fileName,
                    window.Zk01.base64UrlToBytes(fragment),
                    pendingZk.bytes
                ).then(function () {
                    showAlert(msg('download.authorized', ''), false);
                }).catch(function () {
                    showAlert(root.getAttribute('data-msg-api-fallback') || '', true);
                });
                return;
            }
            if (pendingZk.share && passwordSection) {
                passwordSection.classList.remove('d-none');
                showAlert(msg('download.totp_ok_password_required', ''), false);
                return;
            }
            showAlert(root.getAttribute('data-msg-api-fallback') || '', true);
            return;
        }

        if (data.contentBase64) {
            var mime = data.mimeType || 'application/octet-stream';
            var binary = window.atob(data.contentBase64);
            var len = binary.length;
            var bytes = new Uint8Array(len);
            for (var i = 0; i < len; i++) {
                bytes[i] = binary.charCodeAt(i);
            }
            var blob = new Blob([bytes], { type: mime });
            downloadLink.href = URL.createObjectURL(blob);
            downloadLink.download = data.fileName || 'download.bin';
            downloadLink.classList.remove('d-none');
            showAlert(msg('download.authorized', ''), false);
            return;
        }

        var grant = data.download_grant || '';
        var url = data.downloadUrl || '';
        if (grant && url.indexOf('g=') < 0) {
            url += (url.indexOf('?') >= 0 ? '&' : '?') + 'g=' + encodeURIComponent(grant);
        }
        downloadLink.href = url;
        downloadLink.setAttribute('download', data.fileName || 'download.bin');
        downloadLink.classList.remove('d-none');
        if (window.FilesDownloadLauncher) {
            window.FilesDownloadLauncher.startNativeDownload(url, grant, data.fileName || 'download.bin');
        }
        showAlert(msg('download.authorized', ''), false);
    }

    function handleVerifyResponse(pack) {
        if (!pack.ok || !pack.json) {
            showAlert(msg(pack.json && pack.json.message, root.getAttribute('data-msg-api-fallback') || ''), true);
            return;
        }
        if (pack.json.passwordRequired) {
            preAuthToken = String(pack.json.preAuthToken || '');
            if (passwordSection) {
                passwordSection.classList.remove('d-none');
            }
            showAlert(msg('download.totp_ok_password_required', ''), false);
            return;
        }
        if (pack.json.status !== 'ok') {
            showAlert(msg(pack.json.message, ''), true);
            return;
        }
        revealDownload(pack.json);
    }

    if (sendBtn) {
        sendBtn.addEventListener('click', function () {
            var email = emailInput ? emailInput.value.trim() : '';
            if (email === '') {
                return;
            }
            postJson(endpointChallenge, {
                publicToken: publicToken,
                email: email
            }).then(function (pack) {
                if (!pack.ok) {
                    showAlert(msg(pack.json && pack.json.message, ''), true);
                    return;
                }
                challengeId = Number(pack.json.challengeId) || 0;
                if (verifyBtn) {
                    verifyBtn.disabled = challengeId < 1;
                }
                showAlert(msg('download.challenge.sent', ''), false);
            }).catch(function () {
                showAlert(root.getAttribute('data-msg-api-fallback') || '', true);
            });
        });
    }

    if (verifyBtn) {
        verifyBtn.addEventListener('click', function () {
            var code = codeInput ? codeInput.value.trim() : '';
            if (challengeId < 1 || code === '') {
                return;
            }
            postJson(endpointVerify, {
                challengeId: challengeId,
                inputCode: code
            }).then(handleVerifyResponse).catch(function () {
                showAlert(root.getAttribute('data-msg-api-fallback') || '', true);
            });
        });
    }

    if (passwordBtn) {
        passwordBtn.addEventListener('click', function () {
            var password = passwordInput ? passwordInput.value : '';
            if (pendingZk && pendingZk.share && window.ZkSharePassword && password !== '') {
                window.ZkSharePassword.open(password, pendingZk.share).then(function (key) {
                    if (passwordInput) {
                        passwordInput.value = '';
                    }
                    return window.Zk01.saveDecryptedDownload(pendingZk.url, pendingZk.fileName, key, pendingZk.bytes);
                }).then(function () {
                    showAlert(msg('download.authorized', ''), false);
                }).catch(function () {
                    showAlert(msg('download.share_password.invalid', ''), true);
                });
                return;
            }
            if (preAuthToken === '' || password === '') {
                return;
            }
            postJson(endpointVerifyPassword, {
                preAuthToken: preAuthToken,
                sharePassword: password
            }).then(handleVerifyResponse).catch(function () {
                showAlert(root.getAttribute('data-msg-api-fallback') || '', true);
            });
        });
    }
}());
