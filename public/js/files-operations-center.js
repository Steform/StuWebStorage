(function () {
    'use strict';

    /**
     * @brief Operations-center panel: active/history sections, badge, resume, cancel.
     * @date 2026-11-09
     * @author Stephane H.
     */

    var root = document.getElementById('files-operations-center');
    if (!root) {
        return;
    }

    var menuEl = document.getElementById('files-operations-center-menu');
    var badgeEl = document.getElementById('files-operations-center-badge');
    var listUrl = root.getAttribute('data-ops-list-url') || '/files/operations';
    var ackUrl = root.getAttribute('data-ops-ack-url') || '/files/operations/ack';
    var purgeUrl = root.getAttribute('data-ops-purge-url') || '/files/operations/purge';
    var csrf = root.getAttribute('data-ops-csrf') || '';
    var tasks = {};
    var lastBadge = 0;
    var pollTimer = 0;
    var debugRenderCount = 0;
    var debugLastRenderLog = 0;
    var renderCoalesceTimer = 0;
    var purgeInFlight = false;
    var LEGACY_ENCRYPT_TYPE = 'upload_encrypt';
    var CANONICAL_ENCRYPT_TYPE = 'file_encrypt';
    var NAV_MOBILE_MQ = '(max-width: 991.98px)';
    var navCollapseEl = document.getElementById('storageNavCollapse');
    var opsToggleEl = document.getElementById('filesOperationsCenterToggle');

    /**
     * @brief Whether the storage nav uses the mobile collapsed layout (navbar-expand-lg).
     * @return {boolean}
     * @date 2026-11-27
     * @author Stephane H.
     */
    function isMobileNavLayout() {
        return window.matchMedia(NAV_MOBILE_MQ).matches;
    }

    /**
     * @brief Return a Bootstrap Collapse instance without auto-toggling.
     * @param {HTMLElement|null} el Collapse root.
     * @return {object|null}
     * @date 2026-11-27
     * @author Stephane H.
     */
    function collapseInstance(el) {
        if (!el || !window.bootstrap || !window.bootstrap.Collapse) {
            return null;
        }

        return window.bootstrap.Collapse.getOrCreateInstance(el, { toggle: false });
    }

    /**
     * @brief Hide a Bootstrap collapse panel when it is shown.
     * @param {HTMLElement|null} el Collapse root.
     * @return {void}
     * @date 2026-11-27
     * @author Stephane H.
     */
    function hideCollapse(el) {
        var inst = collapseInstance(el);
        if (inst) {
            inst.hide();
        }
    }

    /**
     * @brief Close the operations-center panel.
     * @return {void}
     * @date 2026-11-27
     * @author Stephane H.
     */
    function closeOpsPanel() {
        hideCollapse(menuEl);
    }

    /**
     * @brief Map legacy encrypt type to public OPS type (E5.7).
     * @param {string} type Raw type.
     * @return {string}
     * @date 2026-11-27
     * @author Stephane H.
     */
    function normalizeTaskType(type) {
        var t = String(type || '');
        if (t === LEGACY_ENCRYPT_TYPE) {
            return CANONICAL_ENCRYPT_TYPE;
        }

        return t;
    }

    /**
     * @brief Whether a task belongs in the active section.
     * @param {object} task Task payload.
     * @return {boolean}
     * @date 2026-11-27
     * @author Stephane H.
     */
    function isTaskActive(task) {
        var status = String((task && task.status) || '');
        return status === 'running' || status === 'pending' || status === 'cancelling';
    }

    /**
     * @brief Whether a task belongs in the history section.
     * @param {object} task Task payload.
     * @return {boolean}
     * @date 2026-11-27
     * @author Stephane H.
     */
    function isTaskHistory(task) {
        var status = String((task && task.status) || '');
        return status === 'done' || status === 'failed' || status === 'cancelled';
    }

    /**
     * @brief Localized type label for a task.
     * @param {object} task Task payload.
     * @return {string}
     * @date 2026-11-09
     * @author Stephane H.
     */
    function typeLabel(task) {
        var canonical = normalizeTaskType(task && task.type);
        return root.getAttribute('data-type-' + canonical)
            || root.getAttribute('data-type-' + String((task && task.type) || ''))
            || canonical;
    }

    /**
     * @brief Localized terminal status label for history rows.
     * @param {object} task Task payload.
     * @return {string}
     * @date 2026-11-27
     * @author Stephane H.
     */
    function historyStatusLabel(task) {
        var status = String(task.status || '');
        if (status === 'done') {
            return root.getAttribute('data-status-done') || '';
        }
        if (status === 'failed') {
            return root.getAttribute('data-status-failed') || '';
        }
        if (status === 'cancelled') {
            return root.getAttribute('data-status-cancelled') || '';
        }

        return '';
    }

    /**
     * @brief Bootstrap badge class for a history status.
     * @param {object} task Task payload.
     * @return {string}
     * @date 2026-11-27
     * @author Stephane H.
     */
    function historyStatusBadgeClass(task) {
        var status = String(task.status || '');
        if (status === 'done') {
            return 'text-bg-success';
        }
        if (status === 'failed') {
            return 'text-bg-danger';
        }
        if (status === 'cancelled') {
            return 'text-bg-secondary';
        }

        return 'text-bg-secondary';
    }

    /**
     * @brief Progress caption for active tasks: percent or browser hint.
     * @param {object} task Task payload.
     * @return {string}
     * @date 2026-11-09
     * @author Stephane H.
     */
    function progressCaption(task) {
        if (task.type === 'download_file' || task.type === 'download_archive') {
            return '';
        }
        if (task.progressKnown === false) {
            return root.getAttribute('data-msg-browser') || '';
        }
        var percent = Number(task.percent) || 0;

        return String(percent) + '%';
    }

    /**
     * @brief Count active tasks for the badge.
     * @return {number}
     * @date 2026-11-09
     * @author Stephane H.
     */
    function activeCount() {
        var n = 0;
        Object.keys(tasks).forEach(function (id) {
            if (isTaskActive(tasks[id])) {
                n += 1;
            }
        });

        return n;
    }

    /**
     * @brief Whether status is in the OPS active or terminal enums (E5 V1).
     * @param {object} task Task payload.
     * @return {boolean}
     * @date 2026-11-27
     * @author Stephane H.
     */
    function isKnownOpsStatus(task) {
        return isTaskActive(task) || isTaskHistory(task);
    }

    /**
     * @brief Whether a task is eligible for purge-all (everything except successful done).
     * @param {object} task Task payload.
     * @return {boolean}
     * @date 2026-11-09
     * @author Stephane H.
     */
    function isPurgeEligible(task) {
        if (!isKnownOpsStatus(task)) {
            return false;
        }

        return String((task && task.status) || '') !== 'done';
    }

    /**
     * @brief Count purge-eligible tasks currently listed.
     * @return {number}
     * @date 2026-11-09
     * @author Stephane H.
     */
    function purgeEligibleCount() {
        var n = 0;
        Object.keys(tasks).forEach(function (id) {
            if (isPurgeEligible(tasks[id])) {
                n += 1;
            }
        });

        return n;
    }

    /**
     * @brief Whether the purge-all affordance should show (any row in the center).
     * @return {boolean}
     * @date 2026-11-30
     * @author Stephane H.
     */
    function centerHasAnyTasks() {
        return Object.keys(tasks).length > 0;
    }

    /**
     * @brief Sort task ids by updatedAt descending.
     * @param {string[]} ids Task ids.
     * @return {string[]}
     * @date 2026-11-27
     * @author Stephane H.
     */
    function sortIdsNewestFirst(ids) {
        return ids.sort(function (a, b) {
            return ((Number(tasks[b].updatedAt) || 0) - (Number(tasks[a].updatedAt) || 0));
        });
    }

    /**
     * @brief Open the purge confirmation modal.
     * @return {void}
     * @date 2026-11-09
     * @author Stephane H.
     */
    function openPurgeConfirm() {
        var modal = document.getElementById('opsPurgeConfirmModal');
        if (!modal || !window.bootstrap || !window.bootstrap.Modal) {
            return;
        }
        window.bootstrap.Modal.getOrCreateInstance(modal).show();
        window.setTimeout(function () {
            var confirmBtn = modal.querySelector('[data-ops-purge-confirm]');
            if (confirmBtn) {
                confirmBtn.focus();
            }
        }, 50);
    }

    /**
     * @brief POST purge-all then refresh local OPS state.
     * @return {void}
     * @date 2026-11-09
     * @author Stephane H.
     */
    function runPurgeAll() {
        if (purgeInFlight || !purgeUrl) {
            return;
        }
        purgeInFlight = true;
        var confirmModal = document.getElementById('opsPurgeConfirmModal');
        var confirmBtn = confirmModal ? confirmModal.querySelector('[data-ops-purge-confirm]') : null;
        if (confirmBtn) {
            confirmBtn.disabled = true;
        }
        var fd = new FormData();
        fd.append('_csrf_token', csrf);
        fetch(purgeUrl, {
            method: 'POST',
            body: fd,
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' }
        }).then(function (response) {
            return response.json().catch(function () {
                return {};
            }).then(function (json) {
                return { ok: response.ok, json: json || {}, status: response.status };
            });
        }).then(function (pack) {
            if (confirmModal && window.bootstrap && window.bootstrap.Modal) {
                window.bootstrap.Modal.getOrCreateInstance(confirmModal).hide();
            }
            if (!pack.ok || !pack.json || pack.json.status !== 'ok') {
                var msg = '';
                if (window.FilesHttpError && typeof window.FilesHttpError.diagnose === 'function') {
                    msg = window.FilesHttpError.diagnose(pack, {
                        server: root.getAttribute('data-msg-toast-failed') || '',
                        network: root.getAttribute('data-msg-toast-failed') || ''
                    });
                }
                if (msg && window.AppFlashToasts && typeof window.AppFlashToasts.push === 'function') {
                    window.AppFlashToasts.push(msg, 'danger');
                }
                return;
            }
            if (window.FilesOperations && typeof window.FilesOperations.abortAllLocal === 'function') {
                window.FilesOperations.abortAllLocal();
            }
            tasks = {};
            if (window.FilesOperations && typeof window.FilesOperations.dropAbsentFromServer === 'function') {
                window.FilesOperations.dropAbsentFromServer({});
            }
            (pack.json.tasks || []).forEach(function (task) {
                upsert(task);
                if (window.FilesOperations) {
                    window.FilesOperations.upsert(task);
                }
            });
            scheduleRender();
            var doneMsg = root.getAttribute('data-msg-purge-done') || '';
            if (doneMsg && window.AppFlashToasts && typeof window.AppFlashToasts.push === 'function') {
                window.AppFlashToasts.push(doneMsg, 'success');
            }
        }).catch(function () {
            if (confirmModal && window.bootstrap && window.bootstrap.Modal) {
                window.bootstrap.Modal.getOrCreateInstance(confirmModal).hide();
            }
        }).then(function () {
            purgeInFlight = false;
            if (confirmBtn) {
                confirmBtn.disabled = false;
            }
        });
    }

    /**
     * @brief Whether the task is an encrypt job (canonical or legacy type).
     * @param {object} task Task payload.
     * @return {boolean}
     * @date 2026-11-27
     * @author Stephane H.
     */
    function isEncryptTask(task) {
        return normalizeTaskType(task && task.type) === CANONICAL_ENCRYPT_TYPE;
    }

    /**
     * @brief Whether a failed encrypt row offers Réessayer.
     * @param {object} task Task payload.
     * @return {boolean}
     * @date 2026-11-27
     * @author Stephane H.
     */
    function isFailedEncryptRetry(task) {
        return isEncryptTask(task) && String(task && task.status || '') === 'failed' && !!task.retrySupported;
    }

    /**
     * @brief POST encrypt retry, then reopen the encryption progress.
     * @param {object} task Failed encrypt task.
     * @return {void}
     * @date 2026-11-27
     * @author Stephane H.
     */
    function retryFailedEncrypt(task) {
        if (!task || !window.FilesUploadEncrypt || typeof window.FilesUploadEncrypt.retryTask !== 'function') {
            return;
        }
        var live = document.getElementById('files-live-region');
        var template = (live && live.getAttribute('data-files-upload-encrypt-retry-url-template')) || '';
        window.FilesUploadEncrypt.retryTask(String(task.taskId || ''), csrf, template).then(function (pack) {
            var next = pack && pack.json && pack.json.task ? pack.json.task : null;
            if (pack && pack.ok && next && String(next.status || '') === 'running' && window.FilesOperations) {
                upsert(next);
                window.FilesOperations.upsert(next);
                closeOpsPanel();
                window.FilesOperations.resume(next.taskId);
                return;
            }
            refresh();
        });
    }

    /**
     * @brief Build a section title row.
     * @param {string} title Translated title.
     * @return {HTMLElement}
     * @date 2026-11-27
     * @author Stephane H.
     */
    function buildSectionTitle(title) {
        var el = document.createElement('div');
        el.className = 'ops-center-section-title dropdown-item-text fw-semibold small text-uppercase';
        el.textContent = title;

        return el;
    }

    /**
     * @brief Build one dropdown row for active or history.
     * @param {object} task Task payload.
     * @param {boolean} historyRow Whether the row is in the history section.
     * @return {HTMLElement}
     * @date 2026-11-09
     * @author Stephane H.
     */
    function buildRow(task, historyRow) {
        var wrap = document.createElement('div');
        wrap.className = 'dropdown-item-text ops-center-row' + (historyRow ? ' ops-center-row--history' : '');

        wrap.setAttribute('data-ops-task-id', task.taskId);

        var top = document.createElement('div');
        top.className = 'ops-center-row__top';
        var label = document.createElement('span');
        label.className = 'ops-center-row__label';
        label.textContent = String(task.label || task.taskId);
        top.appendChild(label);

        if (historyRow) {
            var statusBadge = document.createElement('span');
            statusBadge.className = 'badge rounded-pill ' + historyStatusBadgeClass(task);
            statusBadge.textContent = historyStatusLabel(task);
            top.appendChild(statusBadge);
        } else {
            var pct = document.createElement('span');
            pct.className = 'small text-nowrap';
            pct.textContent = progressCaption(task);
            top.appendChild(pct);
        }

        var meta = document.createElement('div');
        meta.className = 'ops-center-row__meta';
        meta.textContent = typeLabel(task);

        var progressBar = null;
        if (!historyRow && task.progressKnown !== false) {
            var percent = Math.min(100, Math.max(0, Number(task.percent) || 0));
            progressBar = document.createElement('div');
            progressBar.className = 'progress ops-center-row__progress';
            progressBar.setAttribute('role', 'progressbar');
            progressBar.setAttribute('aria-valuemin', '0');
            progressBar.setAttribute('aria-valuemax', '100');
            progressBar.setAttribute('aria-valuenow', String(percent));
            var barFill = document.createElement('div');
            barFill.className = 'progress-bar';
            barFill.style.width = String(percent) + '%';
            progressBar.appendChild(barFill);
        }

        var actions = document.createElement('div');
        actions.className = 'ops-center-row__actions';

        if (!historyRow) {
            var resumeBtn = document.createElement('button');
            resumeBtn.type = 'button';
            resumeBtn.className = 'btn btn-sm btn-outline-primary';
            resumeBtn.textContent = root.getAttribute('data-msg-resume') || '';
            resumeBtn.addEventListener('click', function (ev) {
                ev.preventDefault();
                ev.stopPropagation();
                closeOpsPanel();
                if (window.FilesOperations) {
                    window.FilesOperations.upsert(task);
                    window.FilesOperations.resume(task.taskId);
                }
            });
            actions.appendChild(resumeBtn);
            if (task.cancelSupported && (task.status === 'running' || task.status === 'cancelling')) {
                var cancelBtn = document.createElement('button');
                cancelBtn.type = 'button';
                cancelBtn.className = 'btn btn-sm btn-outline-danger';
                cancelBtn.textContent = root.getAttribute('data-msg-cancel') || '';
                cancelBtn.addEventListener('click', function (ev) {
                    ev.preventDefault();
                    ev.stopPropagation();
                    if (window.FilesOperations) {
                        window.FilesOperations.cancel(task.taskId);
                    }
                });
                actions.appendChild(cancelBtn);
            }
        } else if (String((task && task.type) || '') === 'upload_batch') {
            var detailsBtn = document.createElement('button');
            detailsBtn.type = 'button';
            detailsBtn.className = 'btn btn-sm btn-outline-secondary';
            detailsBtn.textContent = root.getAttribute('data-msg-details') || '';
            detailsBtn.addEventListener('click', function (ev) {
                ev.preventDefault();
                ev.stopPropagation();
                closeOpsPanel();
                if (window.FilesBatchInspect && typeof window.FilesBatchInspect.open === 'function') {
                    window.FilesBatchInspect.open(String(task.taskId || ''));
                }
            });
            actions.appendChild(detailsBtn);
        } else if (isFailedEncryptRetry(task)) {
            var retryBtn = document.createElement('button');
            retryBtn.type = 'button';
            retryBtn.className = 'btn btn-sm btn-outline-primary';
            retryBtn.textContent = root.getAttribute('data-msg-retry') || '';
            retryBtn.addEventListener('click', function (ev) {
                ev.preventDefault();
                ev.stopPropagation();
                retryFailedEncrypt(task);
            });
            actions.appendChild(retryBtn);
        } else if (!(isEncryptTask(task) && String(task.status || '') === 'failed')) {
            var viewBtn = document.createElement('button');
            viewBtn.type = 'button';
            viewBtn.className = 'btn btn-sm btn-outline-secondary';
            viewBtn.textContent = root.getAttribute('data-msg-view') || '';
            viewBtn.addEventListener('click', function (ev) {
                ev.preventDefault();
                ev.stopPropagation();
                closeOpsPanel();
                if (window.FilesOperations) {
                    window.FilesOperations.upsert(task);
                    window.FilesOperations.resume(task.taskId);
                }
            });
            actions.appendChild(viewBtn);
        }

        wrap.appendChild(top);
        wrap.appendChild(meta);
        if (progressBar) {
            wrap.appendChild(progressBar);
        }
        wrap.appendChild(actions);

        return wrap;
    }

    /**
     * @brief Render the dropdown list from the in-memory map.
     * @return {void}
     * @date 2026-11-09
     * @author Stephane H.
     */
    function render() {
        if (!menuEl) {
            return;
        }
        // #region agent log
        debugRenderCount += 1;
        var nowMs = Date.now();
        if (nowMs - debugLastRenderLog > 400) {
            debugLastRenderLog = nowMs;
            fetch('http://127.0.0.1:7561/ingest/3271c38c-5e42-422b-a08d-ea33c4503745', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-Debug-Session-Id': 'e081d2' },
                body: JSON.stringify({
                    sessionId: 'e081d2',
                    hypothesisId: 'H1',
                    location: 'files-operations-center.js:render',
                    message: 'ops center render',
                    data: {
                        renderCount: debugRenderCount,
                        taskIds: Object.keys(tasks),
                        panelOpen: !!(menuEl && menuEl.classList.contains('show')),
                        pollActive: !!pollTimer
                    },
                    timestamp: nowMs
                })
            }).catch(function () {});
        }
        // #endregion
        var allIds = Object.keys(tasks);
        var activeIds = [];
        var historyIds = [];
        allIds.forEach(function (id) {
            var task = tasks[id];
            if (isTaskActive(task)) {
                activeIds.push(id);
            } else if (isTaskHistory(task)) {
                historyIds.push(id);
            }
        });
        sortIdsNewestFirst(activeIds);
        sortIdsNewestFirst(historyIds);

        menuEl.innerHTML = '';

        var activeTitle = root.getAttribute('data-section-active') || '';
        if (activeTitle) {
            menuEl.appendChild(buildSectionTitle(activeTitle));
        }
        var activeWrap = document.createElement('div');
        activeWrap.className = 'ops-center-list ops-center-list--active';
        if (activeIds.length === 0) {
            var emptyActive = document.createElement('div');
            emptyActive.className = 'dropdown-item-text text-muted small';
            var emptyActiveMsg = root.getAttribute('data-msg-empty') || '';
            if (historyIds.length > 0) {
                var withHistoryMsg = root.getAttribute('data-msg-empty-active-with-history') || '';
                if (withHistoryMsg) {
                    emptyActiveMsg = withHistoryMsg;
                }
            }
            emptyActive.textContent = emptyActiveMsg;
            activeWrap.appendChild(emptyActive);
        } else {
            activeIds.forEach(function (id) {
                activeWrap.appendChild(buildRow(tasks[id], false));
            });
        }
        menuEl.appendChild(activeWrap);

        var historyTitle = root.getAttribute('data-section-history') || '';
        if (historyTitle) {
            menuEl.appendChild(buildSectionTitle(historyTitle));
        }
        var historyWrap = document.createElement('div');
        historyWrap.className = 'ops-center-list ops-center-list--history';
        if (historyIds.length === 0) {
            var emptyHistory = document.createElement('div');
            emptyHistory.className = 'dropdown-item-text text-muted small';
            emptyHistory.textContent = root.getAttribute('data-msg-empty-history') || '';
            historyWrap.appendChild(emptyHistory);
        } else {
            historyIds.forEach(function (id) {
                historyWrap.appendChild(buildRow(tasks[id], true));
            });
        }
        menuEl.appendChild(historyWrap);

        if (centerHasAnyTasks()) {
            var purgeWrap = document.createElement('div');
            purgeWrap.className = 'ops-center-purge';
            var purgeBtn = document.createElement('button');
            purgeBtn.type = 'button';
            purgeBtn.className = 'btn btn-sm btn-outline-danger';
            purgeBtn.setAttribute('data-ops-purge-all', '1');
            purgeBtn.textContent = root.getAttribute('data-msg-purge-all') || '';
            purgeBtn.disabled = purgeInFlight;
            purgeBtn.addEventListener('click', function (ev) {
                ev.preventDefault();
                ev.stopPropagation();
                openPurgeConfirm();
            });
            purgeWrap.appendChild(purgeBtn);
            menuEl.appendChild(purgeWrap);
        }
        var count = activeCount();
        if (badgeEl) {
            badgeEl.textContent = String(count);
            badgeEl.classList.toggle('d-none', count < 1);
            if (count !== lastBadge) {
                lastBadge = count;
            }
        }
    }

    /**
     * @brief Coalesce full menu rebuilds so progress ticks do not destroy clickable buttons.
     * @return {void}
     * @date 2026-11-30
     * @author Stephane H.
     */
    function scheduleRender() {
        if (renderCoalesceTimer) {
            return;
        }
        renderCoalesceTimer = window.setTimeout(function () {
            renderCoalesceTimer = 0;
            render();
        }, 120);
    }

    /**
     * @brief Patch progress UI for one row without rebuilding the whole menu.
     * @param {string} taskId Task id.
     * @param {object} task Task payload.
     * @return {boolean} True when the live row was updated.
     * @date 2026-11-30
     * @author Stephane H.
     */
    function patchRowProgress(taskId, task) {
        if (!menuEl) {
            return false;
        }
        var row = menuEl.querySelector('[data-ops-task-id="' + taskId + '"]');
        if (!row) {
            return false;
        }
        var percent = Math.min(100, Math.max(0, Number(task.percent) || 0));
        var pctEl = row.querySelector('.ops-center-row__top .small.text-nowrap');
        if (pctEl) {
            pctEl.textContent = progressCaption(task);
        }
        var barShell = row.querySelector('.ops-center-row__progress');
        if (barShell && task.progressKnown !== false) {
            barShell.setAttribute('aria-valuenow', String(percent));
            var fill = barShell.querySelector('.progress-bar');
            if (fill) {
                fill.style.width = String(percent) + '%';
            }
        }

        return true;
    }

    /**
     * @brief Merge one task into the in-memory map without painting.
     * @param {object} task Task payload.
     * @return {void}
     * @date 2026-11-30
     * @author Stephane H.
     */
    function mergeTask(task) {
        if (!task || !task.taskId) {
            return;
        }
        var merged = Object.assign({}, task, { type: normalizeTaskType(task.type) });
        var kind = String(merged.type || '');
        if (kind === 'download_file' || kind === 'download_archive') {
            return;
        }
        tasks[String(merged.taskId)] = Object.assign({}, tasks[String(merged.taskId)] || {}, merged);
    }

    /**
     * @brief Insert or replace a task in the center.
     * @param {object} task Task payload.
     * @param {{skipRender?: boolean, progressOnly?: boolean, skipToast?: boolean}} [options] Update mode.
     * @return {void}
     * @date 2026-11-09
     * @author Stephane H.
     */
    function upsert(task, options) {
        if (!task || !task.taskId) {
            return;
        }
        var opts = options && typeof options === 'object' ? options : {};
        var id = String(task.taskId);
        var prev = tasks[id];
        mergeTask(task);
        var merged = tasks[id];
        if (opts.skipRender) {
            return;
        }
        if (opts.progressOnly && prev && String(prev.status || '') === String(merged.status || '')
            && patchRowProgress(id, merged)) {
            return;
        }
        scheduleRender();
        if (!opts.skipToast) {
            maybeToast(merged);
        }
    }

    /**
     * @brief Remove a task from the dropdown.
     * @param {string} taskId Task id.
     * @return {void}
     * @date 2026-11-09
     * @author Stephane H.
     */
    function remove(taskId) {
        delete tasks[String(taskId || '')];
        scheduleRender();
    }

    /**
     * @brief Remove child rows linked to a batch that was just cancelled.
     * @param {string} batchId Batch id.
     * @return {void}
     * @date 2026-11-30
     * @author Stephane H.
     */
    function dropBatchChildren(batchId) {
        var id = String(batchId || '');
        if (id === '') {
            return;
        }
        Object.keys(tasks).forEach(function (taskId) {
            var row = tasks[taskId];
            var payload = row && row.payload;
            if (!row || String(row.type || '') === 'upload_batch') {
                return;
            }
            if (payload && String(payload.batchId || '') === id) {
                delete tasks[taskId];
            }
        });
        scheduleRender();
    }

    /**
     * @brief Mark encrypt jobs notified on the server without removing history lines.
     * @param {string[]} ids Task ids.
     * @return {void}
     * @date 2026-11-27
     * @author Stephane H.
     */
    function postServerAck(ids) {
        if (!ackUrl || ids.length < 1) {
            return;
        }
        var fd = new FormData();
        fd.append('_csrf_token', csrf);
        ids.forEach(function (id) {
            fd.append('task_ids[]', id);
        });
        fetch(ackUrl, {
            method: 'POST',
            body: fd,
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' }
        }).catch(function () {
            return null;
        });
    }

    /**
     * @brief Toast once for a newly terminal server task; keep row in history.
     * @param {object} task Task payload.
     * @return {void}
     * @date 2026-11-09
     * @author Stephane H.
     */
    /**
     * @brief Batch id carried by a child engine row.
     * @param {object} task Task payload.
     * @return {string}
     * @date 2026-11-30
     * @author Stephane H.
     */
    function linkedBatchId(task) {
        var payload = task && task.payload;
        if (payload && payload.batchId) {
            return String(payload.batchId);
        }
        if (task && task.batchId) {
            return String(task.batchId);
        }

        return '';
    }

    /**
     * @brief True when this row is an engine child and the batch is still the product line.
     * @param {object} task Task payload.
     * @return {boolean}
     * @date 2026-11-30
     * @author Stephane H.
     */
    function batchChildWhileParentVisible(task) {
        if (!task || normalizeTaskType(task.type) === 'upload_batch') {
            return false;
        }
        var batchId = linkedBatchId(task);
        if (batchId === '') {
            return false;
        }
        var parent = tasks[batchId];

        return !!(parent && String(parent.type || '') === 'upload_batch');
    }

    function maybeToast(task) {
        if (!isTaskHistory(task)) {
            return;
        }
        if (batchChildWhileParentVisible(task)) {
            return;
        }
        if (task._opsToastShown || task.notified) {
            return;
        }
        var kind = normalizeTaskType(task.type);
        var status = String(task.status || '');
        var terminal = status === 'done' || status === 'failed';
        if (kind === 'upload_batch' && status === 'cancelled') {
            terminal = true;
        }
        if (!terminal) {
            return;
        }
        var tpl = status === 'done'
            ? (root.getAttribute('data-msg-toast-done') || '')
            : (status === 'cancelled'
                ? (root.getAttribute('data-msg-toast-cancelled') || '')
                : (root.getAttribute('data-msg-toast-failed') || ''));
        var msg = tpl.split('%name%').join(String(task.label || ''));
        var tone = status === 'done' ? 'success' : (status === 'cancelled' ? 'warning' : 'danger');
        if (msg && window.AppFlashToasts && typeof window.AppFlashToasts.push === 'function') {
            window.AppFlashToasts.push(msg, tone);
        }
        task._opsToastShown = true;
        task.notified = true;
        if (kind === 'upload_batch' || kind === CANONICAL_ENCRYPT_TYPE) {
            postServerAck([task.taskId]);
        }
    }

    /**
     * @brief Drop local center rows (and bus tasks) missing from the last server list (E4 G1).
     * @param {Record<string, boolean>} serverIds taskId keys present in GET /files/operations.
     * @return {void}
     * @date 2026-11-27
     * @author Stephane H.
     */
    function pruneLocalTasksAbsentFromServer(serverIds) {
        var pruned = [];
        Object.keys(tasks).forEach(function (id) {
            if (serverIds[id]) {
                return;
            }
            pruned.push(id);
            remove(id);
        });
        // #region agent log
        if (pruned.length > 0) {
            fetch('http://127.0.0.1:7561/ingest/3271c38c-5e42-422b-a08d-ea33c4503745', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-Debug-Session-Id': 'e081d2' },
                body: JSON.stringify({
                    sessionId: 'e081d2',
                    hypothesisId: 'H4',
                    location: 'files-operations-center.js:pruneLocalTasksAbsentFromServer',
                    message: 'pruned local ops rows',
                    data: { prunedIds: pruned, serverIdCount: Object.keys(serverIds).length },
                    timestamp: Date.now()
                })
            }).catch(function () {});
        }
        // #endregion
        if (window.FilesOperations && typeof window.FilesOperations.dropAbsentFromServer === 'function') {
            window.FilesOperations.dropAbsentFromServer(serverIds);
        }
    }

    /**
     * @brief Refresh from GET /files/operations.
     * @return {void}
     * @date 2026-11-09
     * @author Stephane H.
     */
  /**
     * @brief Poll interval in ms while the operations panel stays open.
     * @return {number}
     * @date 2026-11-30
     * @author Stephane H.
     */
    function opsPollIntervalMs() {
        var parsed = parseInt(root.getAttribute('data-ops-poll-ms') || '3000', 10);

        return parsed > 500 ? parsed : 3000;
    }

    /**
     * @brief Start listing refresh while the center panel is visible.
     * @return {void}
     * @date 2026-11-30
     * @author Stephane H.
     */
    function startOpsPoll() {
        if (pollTimer) {
            return;
        }
        pollTimer = window.setInterval(refresh, opsPollIntervalMs());
    }

    /**
     * @brief Stop live refresh for the operations center.
     * @return {void}
     * @date 2026-11-30
     * @author Stephane H.
     */
    function stopOpsPoll() {
        if (pollTimer) {
            window.clearInterval(pollTimer);
            pollTimer = 0;
        }
    }

    function refresh() {
        fetch(listUrl, {
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' }
        }).then(function (response) {
            return response.json().catch(function () {
                return {};
            });
        }).then(function (json) {
            if (!json || json.status !== 'ok' || !Array.isArray(json.tasks)) {
                return;
            }
            var serverIds = {};
            json.tasks.forEach(function (task) {
                if (task && task.taskId) {
                    serverIds[String(task.taskId)] = true;
                }
                mergeTask(task);
                if (window.FilesOperations) {
                    window.FilesOperations.upsert(task, { skipCenterRender: true, skipCenterToast: true });
                }
            });
            pruneLocalTasksAbsentFromServer(serverIds);
            scheduleRender();
            // #region agent log
            fetch('http://127.0.0.1:7561/ingest/3271c38c-5e42-422b-a08d-ea33c4503745', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-Debug-Session-Id': 'e081d2' },
                body: JSON.stringify({
                    sessionId: 'e081d2',
                    hypothesisId: 'H2',
                    location: 'files-operations-center.js:refresh',
                    message: 'ops list from server',
                    data: {
                        serverTaskCount: json.tasks.length,
                        serverTaskIds: json.tasks.map(function (t) { return t && t.taskId; }),
                        localBeforePrune: Object.keys(tasks).length
                    },
                    timestamp: Date.now()
                })
            }).catch(function () {});
            // #endregion
        }).catch(function () {
            return null;
        });
    }

    if (menuEl) {
        menuEl.addEventListener('show.bs.collapse', function () {
            if (isMobileNavLayout()) {
                hideCollapse(navCollapseEl);
            }
            refresh();
            startOpsPoll();
        });
        menuEl.addEventListener('hidden.bs.collapse', function () {
            stopOpsPoll();
        });
    }
    if (navCollapseEl) {
        navCollapseEl.addEventListener('show.bs.collapse', function () {
            if (isMobileNavLayout()) {
                hideCollapse(menuEl);
            }
        });
    }
    document.addEventListener('click', function (ev) {
        if (isMobileNavLayout() || !menuEl || !menuEl.classList.contains('show')) {
            return;
        }
        var target = ev.target;
        if (root.contains(target) || (opsToggleEl && opsToggleEl.contains(target))) {
            return;
        }
        closeOpsPanel();
    });
    document.addEventListener('keydown', function (ev) {
        if (ev.key === 'Escape') {
            closeOpsPanel();
        }
    });
    refresh();

    document.addEventListener('DOMContentLoaded', function () {
        var confirmModal = document.getElementById('opsPurgeConfirmModal');
        if (!confirmModal || confirmModal.getAttribute('data-ops-purge-bound') === '1') {
            return;
        }
        confirmModal.setAttribute('data-ops-purge-bound', '1');
        var confirmBtn = confirmModal.querySelector('[data-ops-purge-confirm]');
        if (confirmBtn) {
            confirmBtn.addEventListener('click', function () {
                runPurgeAll();
            });
        }
    });

    window.addEventListener('pagehide', function () {
        stopOpsPoll();
    });

    window.FilesOperationsCenter = {
        upsert: upsert,
        mergeTask: mergeTask,
        scheduleRender: scheduleRender,
        remove: remove,
        dropBatchChildren: dropBatchChildren,
        refresh: refresh,
        purgeAll: runPurgeAll
    };
    window.FilesBackgroundTasks = {
        upsertTask: upsert,
        refresh: refresh
    };
}());