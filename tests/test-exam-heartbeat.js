const assert = require('node:assert/strict');
const vm = require('node:vm');
const source = require('node:fs').readFileSync(require('node:path').join(__dirname, '../assets/js/exam-engine.js'), 'utf8');
const state = {
    attemptId: 14, monitorRevision: 0, remainingSeconds: 10, timerMode:'countdown',
    answers: {1:false, 2:0, 3:[' ', ''], 4:['a', ''], 5:'  '}, flags:{}, saveIssue:true,
    questions: [1,2,3,4,5].map(question_id => ({question_id}))
};
const requests = [], intervals = [], elements = {}, config = {studentUid:'S1', isPreview:true};
let timers = 0, saves = 0, results = 0;
const sandbox = vm.createContext({
    state, config, window:{addEventListener() {}},
    document:{documentElement:{lang:'en'},addEventListener(){},getElementById:id => elements[id] ??= {}},
    ajax:(action,data,success,fail)=>requests.push({action,data,success,fail}),
    setInterval:(fn,delay)=>{ intervals.push({fn,delay}); return intervals.length; },
    clearTimeout(){},clearInterval(){},updateTimerDisplay(){},storeDraft(){},
    startTimer(){timers++;},startAutosave(){saves++;},showResults(){results++;},
    baseToken:'abc',pendingSave:null,autosaveRetryTimer:null
});
vm.runInContext(source.slice(source.indexOf('    function startHeartbeat()'),source.indexOf('    function startTimer()')) +
    source.slice(source.indexOf('    function submitExam('),source.indexOf('    function showResults(')),sandbox);
sandbox.startHeartbeat();
assert.equal(requests.length,0);
config.isPreview = false;
sandbox.startHeartbeat();
sandbox.startHeartbeat();
assert.equal(intervals.length,1);
assert.ok(intervals[0].delay >= 25000 && intervals[0].delay <= 30000);
assert.equal(requests[0].action,'olama_exam_heartbeat');
assert.deepEqual(Object.keys(requests[0].data).sort(),['answered','attempt_id','save_issue','student_uid']);
assert.equal(requests[0].data.answered,3);
assert.equal(requests[0].data.save_issue,1);
intervals[0].fn();
assert.equal(requests.length,1,'No overlapping heartbeats');
requests[0].fail();
intervals[0].fn();
requests[1].success({remaining_seconds:300,monitor_revision:1});
assert.equal(state.remainingSeconds,300);
intervals[0].fn();
sandbox.submitExam(true);
assert.equal(requests[3].data.timer_revision,1);
requests[3].success({time_extended:true,monitor_revision:2,remaining_seconds:600});
requests[2].success({remaining_seconds:0,monitor_revision:1});
assert.equal(state.remainingSeconds,600);
assert.equal(state.submitted,false);
assert.equal(elements['oe-questions'].inert,false);
assert.equal(timers,1);
assert.equal(saves,1);
assert.equal(results,0);
sandbox.submitExam();
assert.ok(!('timer_revision' in requests[4].data));
requests[4].success({show_results:0});
assert.equal(results,1);
intervals[0].fn();
assert.equal(requests.length,5);
console.log('Student heartbeat, answer counts, extension race, retry and submission passed.');
