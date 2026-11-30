/**
 * Read-only history of one upload batch. Close only: no resume, no poll, no business action.
 *
 * @date 2026-11-30
 * @author Stephane H.
 */
(function () {
    'use strict';

    var modal = document.getElementById('filesBatchInspectModal');
    if (!modal) {
        return;
    }

    var titleEl = document.getElementById('filesBatchInspectTitle');
    var metaEl = modal.querySelector('[data-files-batch-inspect-meta]');
    var phasesEl = modal.querySelector('[data-files-batch-inspect-phases]');
    var errorEl = modal.querySelector('[data-files-batch-inspect-error]');
    var listEl = modal.querySelector('[data-files-batch-inspect-list]');
    var pagerEl = modal.querySelector('[data-files-batch-inspect-pager]');
    var pageEl = modal.querySelector('[data-files-batch-inspect-page]');
    var prevBtn = modal.querySelector('[data-files-batch-inspect-prev]');
    var nextBtn = modal.querySelector('[data-files-batch-inspect-next]');
    var pageSize = parseInt(modal.getAttribute('data-files-batch-inspect-page-size') || '50', 10);
    if (!pageSize || pageSize < 1) {
        pageSize = 50;
    }
    var openBatchId = '';
    var openOffset = 0;
    var openTotal = 0;

    /**
     * @brief Read one translated string from the modal dataset.
     * @param {string} name Dataset key without the data- prefix.
     * @return {string}
     * @date 2026-11-30
     * @author Stephane H.
     */
    function msg(name) {
        return modal.getAttribute(name) || '';
    }

    /**
     * @brief Replace %tokens% in a template.
     * @param {string} template Template text.
     * @param {Object<string, string>} values Token map.
     * @return {string}
     * @date 2026-11-30
     * @author Stephane H.
     */
    function fill(template, values) {
        var out = template;
        Object.keys(values).forEach(function (key) {
            out = out.split(key).join(values[key]);
        });
        return out;
    }

    /**
     * @brief Format a byte count in binary units.
     * @param {number} bytes Byte count.
     * @return {string}
     * @date 2026-11-30
     * @author Stephane H.
     */
    function formatBytes(bytes) {
        var size = Math.max(0, Number(bytes) || 0);
        var units = ['o', 'Ko', 'Mo', 'Go', 'To'];
        var unit = 0;
        while (size >= 1024 && unit < units.length - 1) {
            size /= 1024;
            unit += 1;
        }
        var rounded = unit === 0 ? String(Math.round(size)) : String(Math.round(size * 10) / 10);
        return rounded + ' ' + units[unit];
    }

    /**
     * @brief Localized phase name.
     * @param {string} phase Manifest phase.
     * @return {string}
     * @date 2026-11-30
     * @author Stephane H.
     */
    function phaseLabel(phase) {
        var key = 'data-phase-' + String(phase || 'pending');
        return msg(key) || String(phase || '');
    }

    /**
     * @brief Localized terminal status.
     * @param {string} status Batch status.
     * @return {string}
     * @date 2026-11-30
     * @author Stephane H.
     */
    function statusLabel(status) {
        var key = 'data-status-' + String(status || '');
        return msg(key) || String(status || '');
    }

    /**
     * @brief Paint one page of manifest rows. The server keeps the rows that are not on this page.
     * @param {Array<object>} items Page items.
     * @return {void}
     * @date 2026-11-30
     * @author Stephane H.
     */
    function paintItems(items) {
        if (!listEl) {
            return;
        }
        listEl.textContent = '';
        if (!items || items.length === 0) {
            var empty = document.createElement('li');
            empty.className = 'small text-muted';
            empty.textContent = msg('data-msg-empty');
            listEl.appendChild(empty);
            return;
        }
        items.forEach(function (item) {
            var row = document.createElement('li');
            row.className = 'border-bottom py-2';
            var path = item && item.relativePath ? String(item.relativePath) : String(item && item.displayName || '');
            var head = document.createElement('div');
            head.className = 'd-flex justify-content-between gap-2';
            var name = document.createElement('span');
            name.textContent = path;
            var phase = document.createElement('span');
            phase.className = 'small text-nowrap';
            var phaseName = String(item && item.phase || 'pending');
            phase.textContent = phaseLabel(phaseName);
            if (phaseName === 'done') {
                phase.textContent = phase.textContent + ' · ' + msg('data-msg-delivered');
            }
            head.appendChild(name);
            head.appendChild(phase);
            var detail = document.createElement('div');
            detail.className = 'small text-muted';
            var size = Math.max(0, Number(item && item.expectedBytes) || 0);
            var uploadBytes = Math.max(0, Number(item && item.uploadBytes) || 0);
            var encryptBytes = Math.max(0, Number(item && item.encryptBytes) || 0);
            var phaseText = '';
            if (window.UploadWork && typeof window.UploadWork.phasePercents === 'function') {
                var phases = window.UploadWork.phasePercents(size, uploadBytes, encryptBytes);
                phaseText = fill(msg('data-msg-phase-detail'), {
                    '%upload%': String(phases.upload),
                    '%encrypt%': String(phases.encrypt)
                });
            }
            detail.textContent = formatBytes(size) + (phaseText !== '' ? ' · ' + phaseText : '');
            row.appendChild(head);
            row.appendChild(detail);
            listEl.appendChild(row);
        });
    }

    /**
     * @brief Paint the frozen header from the summary task.
     * @param {object} task Public batch task.
     * @param {number} total Item count on the server.
     * @return {void}
     * @date 2026-11-30
     * @author Stephane H.
     */
    function paintHeader(task, total) {
        if (titleEl) {
            titleEl.textContent = String(task && task.label || '');
        }
        var finished = task && task.finishedAt ? new Date(Number(task.finishedAt) * 1000) : null;
        var when = finished && !isNaN(finished.getTime()) ? finished.toLocaleString() : '';
        var work = fill(msg('data-msg-work'), {
            '%done%': formatBytes(task && task.doneBytes),
            '%total%': formatBytes(task && task.totalBytes)
        });
        if (metaEl) {
            var bits = [statusLabel(task && task.status)];
            if (when !== '') {
                bits.push(fill(msg('data-msg-finished'), { '%date%': when }));
            }
            bits.push(work);
            metaEl.textContent = bits.filter(function (part) { return part !== ''; }).join(' · ');
        }
        var counts = task && task.payload && task.payload.phaseCounts ? task.payload.phaseCounts : {};
        if (phasesEl) {
            phasesEl.textContent = fill(msg('data-msg-phases'), {
                '%pending%': String(Number(counts.pending) || 0),
                '%uploading%': String(Number(counts.uploading) || 0),
                '%encrypting%': String(Number(counts.encrypting) || 0),
                '%done%': String(Number(counts.done) || 0),
                '%failed%': String(Number(counts.failed) || 0),
                '%cancelled%': String(Number(counts.cancelled) || 0),
                '%total%': String(total)
            });
        }
    }

    /**
     * @brief Show or hide the page controls. Hidden when every item fits on one page.
     * @return {void}
     * @date 2026-11-30
     * @author Stephane H.
     */
    function paintPager() {
        if (!pagerEl) {
            return;
        }
        var show = openTotal > pageSize;
        pagerEl.hidden = !show;
        pagerEl.classList.toggle('d-flex', show);
        if (pageEl) {
            var from = openTotal === 0 ? 0 : openOffset + 1;
            var to = Math.min(openTotal, openOffset + pageSize);
            pageEl.textContent = fill(msg('data-msg-page'), {
                '%from%': String(from),
                '%to%': String(to),
                '%total%': String(openTotal)
            });
        }
        if (prevBtn) {
            prevBtn.disabled = openOffset <= 0;
        }
        if (nextBtn) {
            nextBtn.disabled = openOffset + pageSize >= openTotal;
        }
    }

    /**
     * @brief Load one page of the manifest.
     * @param {string} batchId Batch id.
     * @param {number} offset Zero-based offset.
     * @return {void}
     * @date 2026-11-30
     * @author Stephane H.
     */
    function loadPage(batchId, offset) {
        var template = modal.getAttribute('data-files-batch-inspect-url-template') || '';
        if (template === '' || !/^[a-f0-9]{32}$/.test(batchId)) {
            return;
        }
        var url = template.replace('00000000000000000000000000000000', batchId)
            + '?offset=' + String(offset) + '&limit=' + String(pageSize);
        fetch(url, {
            credentials: 'same-origin',
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
        }).then(function (response) {
            return response.json().catch(function () {
                return {};
            });
        }).then(function (json) {
            if (openBatchId !== batchId) {
                return;
            }
            if (!json || json.status !== 'ok' || !json.task || !Array.isArray(json.items)) {
                if (errorEl) {
                    errorEl.textContent = msg('data-msg-error');
                    errorEl.classList.remove('d-none');
                }
                return;
            }
            if (errorEl) {
                errorEl.classList.add('d-none');
            }
            openOffset = offset;
            openTotal = Number(json.total) || json.items.length;
            paintHeader(json.task, openTotal);
            paintItems(json.items);
            paintPager();
        }).catch(function () {
            if (errorEl && openBatchId === batchId) {
                errorEl.textContent = msg('data-msg-error');
                errorEl.classList.remove('d-none');
            }
        });
    }

    if (prevBtn) {
        prevBtn.addEventListener('click', function () {
            if (openOffset <= 0) {
                return;
            }
            loadPage(openBatchId, Math.max(0, openOffset - pageSize));
        });
    }
    if (nextBtn) {
        nextBtn.addEventListener('click', function () {
            if (openOffset + pageSize >= openTotal) {
                return;
            }
            loadPage(openBatchId, openOffset + pageSize);
        });
    }

    /**
     * @brief Open the read-only modal for one batch.
     * @param {string} batchId Batch id (32 hex).
     * @return {void}
     * @date 2026-11-30
     * @author Stephane H.
     */
    function open(batchId) {
        var id = String(batchId || '');
        if (!/^[a-f0-9]{32}$/.test(id) || !window.bootstrap || !window.bootstrap.Modal) {
            return;
        }
        openBatchId = id;
        openOffset = 0;
        openTotal = 0;
        if (listEl) {
            listEl.textContent = '';
        }
        if (errorEl) {
            errorEl.classList.add('d-none');
        }
        window.bootstrap.Modal.getOrCreateInstance(modal).show();
        loadPage(id, 0);
    }

    window.FilesBatchInspect = {
        open: open
    };
}());
