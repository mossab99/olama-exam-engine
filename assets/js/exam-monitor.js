(() => {
    'use strict';
    const root = document.getElementById('oem');
    if (!root) return;
    const get = id => document.getElementById('oem-' + id);
    const exam = get('exam'), filter = get('filter'), dialog = get('dialog');
    const labels = {online:'متصل', away:'انقطع التواصل', submitted:'تم التسليم', expired:'انتهى الوقت', absent:'لم يبدأ'};
    const actions = {extend:'تمديد الوقت', reopen:'إعادة فتح المحاولة', history:'السجل'};
    const events = {started:'بدء المحاولة', submitted:'التسليم', timed_out:'انتهاء الوقت', time_extended:'تمديد الوقت',
        attempt_reopened:'إعادة الفتح', essay_graded:'تصحيح مقال', grading_deferred:'تأجيل التصحيح',
        grade_recovered:'استعادة الدرجة', recovery_deferred:'تأجيل الاستعادة'};
    let rows = [], selected, serial = 0, loading = false, busy = false;
    const node = (tag, text, cls) => {
        const el = document.createElement(tag);
        el.textContent = text;
        if (cls) el.className = cls;
        return el;
    };
    const age = seconds => seconds == null ? '—' : seconds < 60 ? seconds + ' ث' :
        seconds < 3600 ? Math.floor(seconds / 60) + ' د' : Math.floor(seconds / 3600) + ' س';
    const clock = seconds => seconds == null ? 'بلا حد' : Math.floor(seconds / 60) + ':' + String(seconds % 60).padStart(2, '0');
    const attention = r => r.issue || r.status === 'away' || r.status === 'expired';
    const matches = (r, key) => !key || (key === 'attention' ? attention(r) : key === 'issue' ? r.issue : r.status === key);

    async function request(operation, fields = {}) {
        const [exam_type, exam_id] = exam.value.split(':');
        const body = new URLSearchParams({action:'olama_exam_monitor', nonce:root.dataset.nonce, operation, exam_type, exam_id, ...fields});
        const controller = new AbortController();
        const timer = setTimeout(() => controller.abort(), 20000);
        try {
            const response = await fetch(window.ajaxurl, {method:'POST', body, signal:controller.signal, credentials:'same-origin'});
            const result = await response.json();
            if (!response.ok || !result.success) throw new Error(result.data?.message || 'تعذّر تحميل البيانات.');
            return result.data;
        } finally {
            clearTimeout(timer);
        }
    }

    function render() {
        const cards = get('cards');
        cards.replaceChildren();
        for (const [key, title] of [['','المجموع'], ['online','متصلون'], ['submitted','تم التسليم'], ['absent','لم يبدأوا'], ['attention','تحتاج متابعة']]) {
            const card = node('button', title, key);
            card.append(node('strong', rows.filter(r => matches(r, key)).length));
            card.setAttribute('aria-pressed', String(filter.value === key));
            card.onclick = () => { filter.value = key; render(); };
            cards.append(card);
        }
        const search = get('search').value.trim().toLowerCase();
        const list = rows.filter(r => matches(r, filter.value) && r.name.toLowerCase().includes(search));
        list.sort((a,b) => Number(attention(b)) - Number(attention(a)));
        const body = get('body');
        body.replaceChildren();
        for (const r of list) {
            const tr = node('tr','');
            const cell = (text = '') => { const td = node('td',text); tr.append(td); return td; };
            const name = cell(r.name);
            if (r.id) name.append(node('small', '#' + r.id));
            const status = cell();
            status.append(node('span', labels[r.status], 'badge ' + r.status));
            if (r.issue) status.append(node('span', 'مشكلة حفظ', 'badge issue'));
            const progress = cell(r.total ? r.progress + ' / ' + r.total : '—');
            if (r.total) {
                const bar = node('progress','');
                bar.max = r.total;
                bar.value = r.progress;
                progress.append(bar);
                if (r.saved_count !== r.progress) progress.append(node('small', 'المحفوظ: ' + r.saved_count));
            }
            cell(age(r.seen));
            cell(age(r.saved));
            cell(r.id && r.status !== 'submitted' ? clock(r.remaining) : '—').dir = 'ltr';
            const buttons = cell();
            if (r.id) for (const action of [r.action, 'history'].filter(Boolean)) {
                const button = node('button', actions[action], 'button');
                button.onclick = () => open(r, action);
                buttons.append(button);
            }
            body.append(tr);
        }
        if (!list.length) {
            const tr = node('tr',''), td = node('td', 'لا توجد سجلات مطابقة');
            td.colSpan = 7;
            tr.append(td);
            body.append(tr);
        }
    }

    async function refresh() {
        const run = ++serial;
        if (!exam.value) { get('sync').textContent = 'لا توجد اختبارات نشطة'; render(); return; }
        loading = true;
        try {
            const data = await request('list');
            if (run !== serial) return;
            rows = data.students;
            get('error').hidden = true;
            get('sync').textContent = 'آخر تحديث ' + data.time.slice(11);
            render();
        } catch (error) {
            if (run !== serial) return;
            get('error').hidden = false;
            get('error').textContent = 'تعذّر التحديث. قد تكون البيانات قديمة. ' + error.message;
        } finally {
            if (run === serial) loading = false;
        }
    }

    async function open(row, action) {
        const current = selected = {row, action};
        const history = action === 'history', info = get('info');
        get('title').textContent = actions[action] + ' · ' + row.name;
        get('duration').hidden = get('minutes').disabled = get('apply').hidden = history;
        get('minutes').value = 5;
        get('message').textContent = '';
        info.textContent = history ? 'جارٍ التحميل…' : action === 'extend'
            ? 'تضاف المدة إلى الوقت المتبقي، أو تبدأ الآن إذا انتهى الوقت.'
            : 'تبدأ المهلة الآن. تبقى الإجابات المحفوظة وتُلغى الدرجة الحالية حتى التسليم من جديد. اطلب من الطالب فتح الاختبار مجددًا.';
        dialog.showModal();
        if (!history) return;
        try {
            const data = await request('history', {attempt_id:row.id});
            if (selected !== current) return;
            info.replaceChildren(node('h3', 'آخر المحاولات لهذا الاختبار'));
            for (const a of data.attempts) {
                info.append(node('p', '#' + a.id + ' · ' + a.started_at + ' · ' +
                    (a.submitted_at ? 'التسليم ' + a.submitted_at : 'لم تُسلّم') +
                    (a.score == null ? '' : ' · ' + a.score + ' / ' + a.max_score)));
            }
            info.append(node('h3', 'أحداث المحاولة #' + row.id));
            for (const e of data.events) {
                const change = e.new_value == null ? '' : ' · ' + (e.old_value ?? '—') + ' ← ' + e.new_value;
                info.append(node('p', e.occurred_at + ' · ' + (events[e.event_name] || e.event_name) + change +
                    (Number(e.actor_id) ? ' · المستخدم #' + e.actor_id : '')));
            }
        } catch (error) {
            if (selected === current) info.textContent = error.message;
        }
    }

    get('form').onsubmit = async event => {
        event.preventDefault();
        if (busy || selected.action === 'history') return;
        busy = get('apply').disabled = get('close').disabled = true;
        try {
            const {row, action} = selected;
            const result = await request(action, {attempt_id:row.id, revision:row.revision, minutes:get('minutes').value});
            get('apply').hidden = get('duration').hidden = true;
            get('info').textContent = 'تم الحفظ. الموعد الجديد: ' + result.deadline;
            get('message').textContent = '';
            selected.action = 'history';
        } catch (error) {
            get('message').textContent = error.message;
        } finally {
            busy = get('apply').disabled = get('close').disabled = false;
            refresh();
        }
    };
    dialog.oncancel = event => { if (busy) event.preventDefault(); };
    get('close').onclick = () => dialog.close();
    get('search').oninput = filter.onchange = render;
    exam.onchange = () => { rows = []; get('search').value = filter.value = ''; render(); refresh(); };
    get('refresh').onclick = refresh;
    setInterval(() => { if (!loading && !document.hidden && !busy) refresh(); }, 15000);
    document.addEventListener('visibilitychange', () => { if (!document.hidden && !loading) refresh(); });
    refresh();
})();
