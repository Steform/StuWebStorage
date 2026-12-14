/**
 * @brief Keep the remember-me proof in this browser and restore the session with it.
 * @date 2026-12-10
 * @author Stephane H.
 */
(function () {
    var proofPattern = /^[0-9a-f]{64}$/;

    /**
     * @brief Drop every kept vault key on this origin. Logout has no account id left to target.
     * @return {void}
     * @date 2026-12-14
     * @author Stephane H.
     */
    function forgetKeptVaultKeys() {
        var prefix = 'zk-vault-keep.';
        var names = [];
        var index;
        var name;
        try {
            for (index = 0; index < localStorage.length; index++) {
                name = localStorage.key(index);
                if (name && name.indexOf(prefix) === 0) {
                    names.push(name);
                }
            }
            for (index = 0; index < names.length; index++) {
                localStorage.removeItem(names[index]);
            }
        } catch (ignore) {
        }
    }

    if (document.cookie.indexOf('RMCLEAR=') !== -1) {
        localStorage.removeItem('rm-proof');
        forgetKeptVaultKeys();
        document.cookie = 'RMCLEAR=; Max-Age=0; path=/';
    }
    var meta = document.querySelector('meta[name="rm-proof"]');
    if (meta && proofPattern.test(meta.content || '')) {
        localStorage.setItem('rm-proof', meta.content);
        meta.remove();
    }
    if (document.body && document.body.getAttribute('data-authenticated') === '1') {
        return;
    }
    var proof = localStorage.getItem('rm-proof');
    if (!proofPattern.test(proof || '')) {
        return;
    }
    fetch('/login/remember-proof', {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'X-Remember-Proof': proof },
    }).then(function (response) {
        if (response.ok) {
            window.location.reload();
            return;
        }
        localStorage.removeItem('rm-proof');
    });
}());
