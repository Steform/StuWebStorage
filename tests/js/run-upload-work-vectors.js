/**
 * @brief Run the shared upload-work vectors against public/js/upload-work.js.
 * @return {void}
 * @date 2026-11-30
 * @author Stephane H.
 */
'use strict';

var fs = require('fs');
var path = require('path');
var vm = require('vm');

var root = path.join(__dirname, '..', '..');
var code = fs.readFileSync(path.join(root, 'public', 'js', 'upload-work.js'), 'utf8');
var vectors = JSON.parse(fs.readFileSync(path.join(root, 'tests', 'Fixtures', 'upload', 'work-progress-vectors.json'), 'utf8'));
var sandbox = { window: {}, console: console };
vm.createContext(sandbox);
vm.runInContext(code, sandbox);

var failed = 0;
vectors.forEach(function (vector) {
    var got = sandbox.window.UploadWork.summarize(vector.items, vector.status);
    if (got.workDone !== vector.workDone || got.workTotal !== vector.workTotal || got.percent !== vector.percent) {
        failed += 1;
        console.error(vector.name, got);
    }
    (vector.bounded || []).forEach(function (row) {
        var plain = sandbox.window.UploadWork.boundedPlain(row.plainSize, row.reported, row.reportedIsCipher, row.cipherTotal);
        if (plain !== row.plain) {
            failed += 1;
            console.error(vector.name, 'bounded', plain, row);
        }
    });
    (vector.lines || []).forEach(function (row) {
        var percent = sandbox.window.UploadWork.itemPercent(row.plainSize, row.uploadBytes, row.encryptBytes);
        if (percent !== row.percent) {
            failed += 1;
            console.error(vector.name, 'line', percent, row);
        }
        if (Object.prototype.hasOwnProperty.call(row, 'uploadPercent')) {
            var phases = sandbox.window.UploadWork.phasePercents(row.plainSize, row.uploadBytes, row.encryptBytes);
            if (phases.upload !== row.uploadPercent || phases.encrypt !== row.encryptPercent) {
                failed += 1;
                console.error(vector.name, 'phases', phases, row);
            }
        }
    });
});

if (failed > 0) {
    process.exit(1);
}
console.log('ok ' + vectors.length);
