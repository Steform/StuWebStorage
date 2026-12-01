(function () {
    'use strict';

    /**
     * @brief Famille B operations bus: register, upsert, reduce, resume, cancel.
     * @date 2026-11-09
     * @author Stephane H.
     */

    var MODAL_IDS = {
        files_upload: 'filesUploadModal',
        files_extract_zip: 'filesExtractZipModal',
        files_archive: 'filesArchiveProgressModal'
    };
    var executors = {};
    var tasks = {};
    var reducingIds = {};
    var dismissTaskId = null;
    var LEGACY_ENCRYPT_TYPE = 'upload_encrypt';
    var CANONICAL_ENCRYPT_TYPE = 'file_encrypt';

    /**
     * @brief Map legacy encrypt OPS type to the public API type (E5.7).
     * @param {string} type Raw task type.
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
     * @brief Resolve type executor with legacy encrypt alias.
     * @param {string} type Task type.
     * @return {object}
     * @date 2026-11-27
     * @author Stephane H.
     */
    function executorForType(type) {
        var canonical = normalizeTaskType(type);
        return executors[canonical] || executors[String(type || '')] || {};
    }

    /**
     * @brief Register an executor for one operation type.
     * @param {string} type Task type.
     * @param {{hydrate?: Function, cancel?: Function, isRunning?: Function}} executor Executor API.
     * @return {void}
     * @date 2026-11-09
     * @author Stephane H.
     */
    function register(type, executor) {
        executors[String(type || '')] = executor || {};
    }

    /**
     * @brief Merge and store a task, then refresh the operations center.
     * @param {object} task Task payload.
     * @return {object|null}
     * @date 2026-11-09
     * @author Stephane H.
     */
    function upsert(task, options) {
        if (!task || !task.taskId) {
            return null;
        }
        var opts = options && typeof options === 'object' ? options : {};
        var merged = Object.assign({}, task, { type: normalizeTaskType(task.type) });
        var kind = String(merged.type || '');
        if (kind === 'download_file' || kind === 'download_archive') {
            return null;
        }
        var id = String(merged.taskId);
        tasks[id] = Object.assign({}, tasks[id] || {}, merged, { taskId: id });
        if (window.FilesOperationsCenter && typeof window.FilesOperationsCenter.upsert === 'function') {
            if (opts.skipCenterRender && typeof window.FilesOperationsCenter.mergeTask === 'function') {
                window.FilesOperationsCenter.mergeTask(tasks[id]);
            } else if (opts.progressOnly) {
                window.FilesOperationsCenter.upsert(tasks[id], {
                    progressOnly: true,
                    skipToast: !!opts.skipCenterToast
                });
            } else {
                window.FilesOperationsCenter.upsert(tasks[id], { skipToast: !!opts.skipCenterToast });
            }
        }

        return tasks[id];
    }

    /**
     * @brief Read a stored task.
     * @param {string} taskId Task id.
     * @return {object|null}
     * @date 2026-11-09
     * @author Stephane H.
     */
    function getTask(taskId) {
        return tasks[String(taskId || '')] || null;
    }

    /**
     * @brief Map modalKey to the DOM modal element.
     * @param {object} task Task payload.
     * @return {HTMLElement|null}
     * @date 2026-11-09
     * @author Stephane H.
     */
    function modalElFor(task) {
        if (!task) {
            return null;
        }
        var id = MODAL_IDS[String(task.modalKey || '')] || '';

        return id ? document.getElementById(id) : null;
    }

    /**
     * @brief Toggle Reduce visibility and aria-busy on a Famille B modal.
     * @param {HTMLElement|null} el Modal root.
     * @param {boolean} on Whether the operation is running.
     * @return {void}
     * @date 2026-11-09
     * @author Stephane H.
     */
    function setRunningChrome(el, on) {
        if (!el) {
            return;
        }
        el.classList.toggle('ops-modal--running', !!on);
        el.setAttribute('aria-busy', on ? 'true' : 'false');
        if (on) {
            el.setAttribute('data-bs-backdrop', 'static');
        }
        el.querySelectorAll('[data-ops-reduce]').forEach(function (btn) {
            btn.classList.toggle('d-none', !on);
        });
    }

    /**
     * @brief Mark a modal as hosting a running task.
     * @param {HTMLElement|null} el Modal root.
     * @param {object} task Task payload.
     * @return {object|null}
     * @date 2026-11-09
     * @author Stephane H.
     */
    function markRunning(el, task) {
        var stored = upsert(task, { progressOnly: true });
        if (el && stored) {
            el.setAttribute('data-ops-active-task', stored.taskId);
            setRunningChrome(el, true);
        }

        return stored;
    }

    /**
     * @brief Clear running chrome after a terminal state.
     * @param {HTMLElement|null} el Modal root.
     * @return {void}
     * @date 2026-11-09
     * @author Stephane H.
     */
    function markIdle(el) {
        if (!el) {
            return;
        }
        setRunningChrome(el, false);
        el.removeAttribute('data-ops-active-task');
    }

    /**
     * @brief Hide a Bootstrap modal.
     * @param {HTMLElement|null} el Modal root.
     * @return {void}
     * @date 2026-11-09
     * @author Stephane H.
     */
    function hideModal(el) {
        if (!el || !window.bootstrap || !window.bootstrap.Modal) {
            return;
        }
        window.bootstrap.Modal.getOrCreateInstance(el).hide();
    }

    /**
     * @brief Show a Bootstrap modal.
     * @param {HTMLElement|null} el Modal root.
     * @return {void}
     * @date 2026-11-09
     * @author Stephane H.
     */
    function showModal(el) {
        if (!el || !window.bootstrap || !window.bootstrap.Modal) {
            return;
        }
        window.bootstrap.Modal.getOrCreateInstance(el).show();
    }

    /**
     * @brief Reduce the operation modal into the operations center.
     * @param {string} taskId Task id.
     * @return {void}
     * @date 2026-11-09
     * @author Stephane H.
     */
    function reduce(taskId) {
        var task = getTask(taskId);
        if (!task) {
            return;
        }
        reducingIds[String(taskId)] = true;
        hideModal(modalElFor(task));
    }

    /**
     * @brief Hide every other visible Famille B modal (auto-reduce).
     * @param {string} keepTaskId Task that stays visible.
     * @return {void}
     * @date 2026-11-09
     * @author Stephane H.
     */
    function reduceOthers(keepTaskId) {
        document.querySelectorAll('[data-ops-family="b"].show').forEach(function (el) {
            var active = el.getAttribute('data-ops-active-task') || '';
            if (active && active !== keepTaskId) {
                reduce(active);
                return;
            }
            if (!active) {
                reducingIds.__anon = true;
                hideModal(el);
            }
        });
    }

    /**
     * @brief Reopen the operation modal and hydrate live state.
     * @param {string} taskId Task id.
     * @return {void}
     * @date 2026-11-09
     * @author Stephane H.
     */
    function resume(taskId) {
        var task = getTask(taskId);
        if (!task) {
            return;
        }
        var batchStatus = String(task.status || '');
        if (normalizeTaskType(task.type) === 'upload_batch'
            && (batchStatus === 'done' || batchStatus === 'failed' || batchStatus === 'cancelled')) {
            if (window.FilesBatchInspect && typeof window.FilesBatchInspect.open === 'function') {
                window.FilesBatchInspect.open(String(task.taskId || ''));
            }
            return;
        }
        reduceOthers(String(taskId));
        var el = modalElFor(task);
        if (!el) {
            window.location.href = '/files';
            return;
        }
        var executor = executorForType(task.type);
        if (el) {
            el.setAttribute('data-ops-active-task', task.taskId);
            setRunningChrome(el, task.status === 'running');
            showModal(el);
        }
        if (typeof executor.hydrate === 'function') {
            executor.hydrate(task);
        }
    }

    /**
     * @brief POST the batch cancel route when the files page executor is not loaded.
     * @param {object} task Stored upload_batch task.
     * @return {Promise<object|null>}
     * @date 2026-11-30
     * @author Stephane H.
     */
    function postBatchCancel(task) {
        var root = document.getElementById('files-operations-center');
        var template = root ? (root.getAttribute('data-batch-cancel-url-template') || '') : '';
        var token = root ? (root.getAttribute('data-ops-csrf') || '') : '';
        var batchId = String(task && task.taskId || '');
        if (template === '' || !/^[a-f0-9]{32}$/.test(batchId)) {
            return Promise.resolve(null);
        }
        var fd = new FormData();
        fd.append('_csrf_token', token);
        return fetch(template.replace('00000000000000000000000000000000', batchId), {
            method: 'POST',
            body: fd,
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' }
        }).then(function (response) {
            return response.json();
        }).then(function (json) {
            return json && json.task ? json.task : null;
        }).catch(function () {
            return null;
        });
    }

    /**
     * @brief Drop local child rows that belong to a cancelled batch.
     * @param {string} batchId Batch id.
     * @return {void}
     * @date 2026-11-30
     * @author Stephane H.
     */
    function dropBatchChildren(batchId) {
        if (!batchId) {
            return;
        }
        Object.keys(tasks).forEach(function (id) {
            var row = tasks[id];
            var payload = row && row.payload;
            if (!row || String(row.type || '') === 'upload_batch') {
                return;
            }
            if (payload && String(payload.batchId || '') === batchId) {
                delete tasks[id];
            }
        });
        if (window.FilesOperationsCenter && typeof window.FilesOperationsCenter.dropBatchChildren === 'function') {
            window.FilesOperationsCenter.dropBatchChildren(batchId);
        }
    }

    /**
     * @brief Ask the type executor to cancel the operation for real.
     * @param {string} taskId Task id.
     * @return {Promise<object|null>}
     * @date 2026-11-09
     * @author Stephane H.
     */
    function cancel(taskId) {
        var task = getTask(taskId);
        if (!task) {
            return Promise.resolve(null);
        }
        var executor = executorForType(task.type);
        var batchCancel = normalizeTaskType(task.type) === 'upload_batch';
        var work = typeof executor.cancel === 'function'
            ? executor.cancel(task)
            : (batchCancel ? postBatchCancel(task) : null);
        if (work === null && !batchCancel && typeof executor.cancel !== 'function') {
            return Promise.resolve(null);
        }

        return Promise.resolve(work).then(function (result) {
            if (batchCancel && (!result || !result.taskId)) {
                return null;
            }
            var next = result && result.taskId
                ? result
                : Object.assign({}, task, { status: 'cancelled', cancelSupported: false });
            if (batchCancel) {
                dropBatchChildren(String(next.taskId || task.taskId || ''));
            }
            upsert(next);
            var el = modalElFor(next);
            markIdle(el);
            reducingIds[String(taskId)] = true;
            hideModal(el);

            return next;
        });
    }

    /**
     * @brief Open the unique Reduce / Stay / Cancel dialog.
     * @param {string} taskId Task id.
     * @return {void}
     * @date 2026-11-09
     * @author Stephane H.
     */
    function openDismiss(taskId) {
        var modal = document.getElementById('opsDismissModal');
        if (!modal || !window.bootstrap || !window.bootstrap.Modal) {
            reduce(taskId);
            return;
        }
        dismissTaskId = String(taskId);
        var task = getTask(taskId);
        var body = modal.querySelector('[data-ops-dismiss-body]');
        var root = document.getElementById('files-operations-center');
        if (body && task) {
            var typeLabel = root
                ? (root.getAttribute('data-type-' + normalizeTaskType(task.type))
                    || root.getAttribute('data-type-' + String(task.type || ''))
                    || normalizeTaskType(task.type))
                : normalizeTaskType(task.type);
            var tpl = body.getAttribute('data-ops-dismiss-template') || body.textContent || '';
            body.textContent = tpl.split('%operation%').join(typeLabel);
        }
        window.bootstrap.Modal.getOrCreateInstance(modal).show();
        window.setTimeout(function () {
            var reduceBtn = modal.querySelector('[data-ops-dismiss-reduce]');
            if (reduceBtn) {
                reduceBtn.focus();
            }
        }, 50);
    }

    /**
     * @brief Intercept Famille B hide while running and wire Reduce / Cancel.
     * @param {HTMLElement} el Modal root.
     * @param {{isRunning?: Function, getTask?: Function}} [options] Runtime hooks.
     * @return {void}
     * @date 2026-11-09
     * @author Stephane H.
     */
    function bindFamilyB(el, options) {
        if (!el || el.getAttribute('data-ops-bound') === '1') {
            return;
        }
        el.setAttribute('data-ops-bound', '1');
        var opts = options && typeof options === 'object' ? options : {};
        el.addEventListener('hide.bs.modal', function (ev) {
            var taskId = el.getAttribute('data-ops-active-task') || '';
            if (reducingIds[taskId] || reducingIds.__anon) {
                delete reducingIds[taskId];
                delete reducingIds.__anon;
                return;
            }
            var running = typeof opts.isRunning === 'function'
                ? !!opts.isRunning()
                : el.classList.contains('ops-modal--running');
            if (!running) {
                return;
            }
            ev.preventDefault();
            if (!taskId && typeof opts.getTask === 'function') {
                var live = opts.getTask();
                if (live && live.taskId) {
                    upsert(live);
                    taskId = String(live.taskId);
                    el.setAttribute('data-ops-active-task', taskId);
                }
            }
            if (taskId) {
                openDismiss(taskId);
            }
        });
        el.querySelectorAll('[data-ops-reduce]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var id = el.getAttribute('data-ops-active-task') || '';
                if (id) {
                    reduce(id);
                }
            });
        });
        el.querySelectorAll('[data-ops-cancel]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var id = el.getAttribute('data-ops-active-task') || '';
                if (id) {
                    cancel(id);
                }
            });
        });
    }

    /**
     * @brief Stop local polls/modals and drop every non-done task after a server purge.
     * @return {void}
     * @date 2026-11-09
     * @author Stephane H.
     */
    function abortAllLocal() {
        Object.keys(executors).forEach(function (type) {
            var executor = executors[type] || {};
            if (typeof executor.abortLocal === 'function') {
                try {
                    executor.abortLocal();
                } catch (ignore) {
                    return;
                }
            }
        });
        Object.keys(tasks).forEach(function (id) {
            var task = tasks[id];
            if (!task) {
                return;
            }
            var el = modalElFor(task);
            markIdle(el);
            reducingIds[String(id)] = true;
            hideModal(el);
            delete tasks[id];
            if (window.FilesOperationsCenter && typeof window.FilesOperationsCenter.remove === 'function') {
                window.FilesOperationsCenter.remove(id);
            }
        });
        document.dispatchEvent(new CustomEvent('files:ops-purge-all'));
    }

    /**
     * @brief Drop bus tasks not returned by GET /files/operations after a successful refresh (E4 G1).
     * @param {Record<string, boolean>} serverIds Known server task ids.
     * @return {void}
     * @date 2026-11-27
     * @author Stephane H.
     */
    function dropAbsentFromServer(serverIds) {
        var ids = serverIds || {};
        Object.keys(tasks).forEach(function (id) {
            if (ids[id]) {
                return;
            }
            var task = tasks[id];
            delete tasks[id];
            if (!task) {
                return;
            }
            var status = String(task.status || '');
            if (status === 'running' || status === 'pending') {
                var el = modalElFor(task);
                markIdle(el);
            }
        });
    }

    /**
     * @brief Remove legacy download tasks from sessionStorage (EPIC-OPS E2).
     * @return {void}
     * @date 2026-11-27
     * @author Stephane H.
     */
    function clearLegacyDownloadStorage() {
        try {
            if (window.sessionStorage) {
                window.sessionStorage.removeItem('stuweb.ops.downloads.v1');
            }
        } catch (ignore) {
            return;
        }
    }

    /**
     * @brief Wire the unique dismiss dialog once.
     * @return {void}
     * @date 2026-11-09
     * @author Stephane H.
     */
    function bindDismissModal() {
        var modal = document.getElementById('opsDismissModal');
        if (!modal || modal.getAttribute('data-ops-bound') === '1') {
            return;
        }
        modal.setAttribute('data-ops-bound', '1');
        var api = window.bootstrap && window.bootstrap.Modal
            ? window.bootstrap.Modal.getOrCreateInstance(modal)
            : null;
        var stayBtn = modal.querySelector('[data-ops-dismiss-stay]');
        var reduceBtn = modal.querySelector('[data-ops-dismiss-reduce]');
        var cancelBtn = modal.querySelector('[data-ops-dismiss-cancel]');
        if (stayBtn) {
            stayBtn.addEventListener('click', function () {
                if (api) {
                    api.hide();
                }
                dismissTaskId = null;
            });
        }
        if (reduceBtn) {
            reduceBtn.addEventListener('click', function () {
                var id = dismissTaskId;
                if (api) {
                    api.hide();
                }
                if (id) {
                    reduce(id);
                }
                dismissTaskId = null;
            });
        }
        if (cancelBtn) {
            cancelBtn.addEventListener('click', function () {
                var id = dismissTaskId;
                if (api) {
                    api.hide();
                }
                if (id) {
                    cancel(id);
                }
                dismissTaskId = null;
            });
        }
    }

    document.addEventListener('DOMContentLoaded', function () {
        clearLegacyDownloadStorage();
        bindDismissModal();
        document.querySelectorAll('[data-ops-family="b"]').forEach(function (el) {
            bindFamilyB(el);
        });
    });

    window.FilesOperations = {
        register: register,
        upsert: upsert,
        reduce: reduce,
        resume: resume,
        cancel: cancel,
        get: getTask,
        markRunning: markRunning,
        markIdle: markIdle,
        bindFamilyB: bindFamilyB,
        abortAllLocal: abortAllLocal,
        dropAbsentFromServer: dropAbsentFromServer,
        modalIds: MODAL_IDS
    };
}());