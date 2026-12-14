/**
 * @brief Keep the remember-me proof in this browser and restore the session with it.
 * @date 2026-12-10
 * @author Stephane H.
 */
(function () {
    var proofPattern = /^[0-9a-f]{64}$/;
    if (document.cookie.indexOf('RMCLEAR=') !== -1) {
        localStorage.removeItem('rm-proof');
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
