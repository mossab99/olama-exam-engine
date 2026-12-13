const assert = require('node:assert/strict');
const vm = require('node:vm');
const source = require('node:fs').readFileSync(require('node:path').join(__dirname, '../assets/js/exam-engine.js'), 'utf8');
const requests = [], cache = new Map();
const state = {attemptId: 7, answers: {}, flags: {}};
const context = vm.createContext({
    state, config: {studentUid: 's'}, crypto: require('node:crypto').webcrypto,
    window: {addEventListener() {}}, document: {getElementById() { return null; }},
    sessionStorage: {getItem: k => cache.get(k), setItem: (k,v) => cache.set(k,v), removeItem: k => cache.delete(k)},
    setTimeout: (fn, delay) => ({fn, delay}), clearTimeout() {},
    ajax: (action, data, success, fail) => requests.push({action, data, success, fail})
});
const run = code => vm.runInContext(code, context);
run(source.slice(source.indexOf('    var autosaveRetryCount'), source.indexOf('    function confirmSubmit()')));
run('acknowledged = snapshot(); startAutosave()');
assert.ok(state.autosaveInterval.delay >= 60000 && state.autosaveInterval.delay <= 90000);
state.autosaveInterval.fn();
assert.equal(requests.length, 0);
state.flags[1] = true;
run('doAutosave(); doAutosave()');
assert.equal(requests.length, 1);
assert.equal(JSON.parse(requests[0].data.answers_json).__flags[1], true);
state.answers[1] = false;
requests[0].fail('network');
run('autosaveRetryTimer.fn()');
assert.deepEqual(requests[1].data, requests[0].data);
requests[1].success();
run('autosaveRetryTimer.fn()');
assert.equal(requests[2].data.base_token, requests[0].data.save_token);
assert.equal(JSON.parse(requests[2].data.answers_json)[1], false);
requests[2].success();
run('doAutosave()');
assert.equal(requests.length, 3);
assert.equal(cache.size, 0);
state.answers[1] = 'draft';
run('storeDraft(); state.answers = {}; restoreDraft()');
assert.equal(state.answers[1], 'draft');
run("baseToken = 'different'; state.answers = {}; restoreDraft()");
assert.equal(state.answers[1], undefined);
console.log('Autosave scheduling, flags, retries, concurrent edits and recovery passed.');
