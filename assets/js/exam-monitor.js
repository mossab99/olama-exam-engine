(() => {
    'use strict';
    const root = document.getElementById('oem');
    if (!root) return;
    const get = id => document.getElementById('oem-' + id);
    const filter = get('filter'), dialog = get('dialog');
    let examKey = '', nextRefresh, lastAlert = '', focusDetail = false;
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
        const [exam_type, exam_id] = examKey.split(':');
        const scope = operation === 'overview' ? {selected:examKey} : {exam_type, exam_id};
        const body = new URLSearchParams({action:'olama_exam_monitor', nonce:root.dataset.nonce, operation, ...scope, ...fields});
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

    function stat(label, value, color = '') {
        const item = node('div', '', color);
        item.append(node('strong', value ?? '—'), node('span', label));
        return item;
    }

    function performancePanel(sample, warnings) {
        get('health').hidden = sample === undefined;
        const metrics = get('metrics');
        metrics.replaceChildren();
        metrics.hidden = !sample || !!sample.stale;
        if (!sample || sample.stale) {
            get('age').textContent = sample ? 'آخر قياس قديم · لا يمكن تقييم الحالة الآن' : 'لا تتوفر قياسات حديثة من Performance Monitor';
            return;
        }
        get('age').textContent = 'آخر عينة قبل ' + age(sample.age) + (Number(sample.sampled) ? ' · بيانات جزئية' : '');
        const unit = (v, suffix) => v == null ? '—' : Number(v) + suffix;
        metrics.append(stat('المعالج', unit(sample.cpu, '%')), stat('الذاكرة', unit(sample.ram, '%')),
            stat('متوسط الحفظ', unit(sample.save_ms, ' ملث')), stat('زمن الحفظ P95', unit(sample.save_p95, ' ملث')),
            stat('كتابات مؤكدة', sample.confirmed), stat('أخطاء الكتابة', sample.write_errors, Number(sample.write_errors) ? 'danger' : ''));
        if (Number(sample.cpu_pressure)) warnings.push('رصد Performance Monitor ضغطاً مستمراً على المعالج.');
        if (Number(sample.queue) > 0) warnings.push('طلبات تنتظر المعالجة على الخادم: ' + sample.queue);
        if (Number(sample.write_errors) || sample.signals.includes('failed')) warnings.push('رُصد فشل في حفظ الإجابات أو تسليمها. راجع سجل الأداء.');
        if (sample.signals.some(k => ['slow','extreme'].includes(k)) || Number(sample.save_p95) >= 3000)
            warnings.push('تأخّر حفظ الإجابات في العينة الأخيرة.');
        if (Number(sample.errors)) warnings.push('أخطاء خادم في العينة الأخيرة: ' + sample.errors);
        if (Number(sample.deadlocks) || sample.signals.includes('sql_delay')) warnings.push('رُصد تأخّر أو تعارض في قاعدة البيانات.');
    }

    const keyOf = c => c.type + ':' + c.id;
    function selectCard(c, mode) {
        examKey = keyOf(c);
        get('search').value = '';
        filter.value = mode;
        focusDetail = true;
        get('detail').hidden = true;
        refresh();
    }

    function examCard(c, soon = false) {
        const card = node('article', '', 'oem-row' + (c.attention ? ' flagged' : ''));
        const head = node('div', '', 'oem-head');
        const identity = node('div', '');
        const category = {acceptance:'قبول الموظفين',student_acceptance:'قبول الطلاب'}[c.type];
        identity.append(node('strong', c.subject || c.title),
            node('small', [c.grade, c.section, category, c.subject && c.title, '#' + c.id].filter(Boolean).join(' · ')));
        head.append(identity);
        if (c.start) head.append(node('span', c.start.slice(11,16) + ' – ' + c.end.slice(11,16), 'oem-time'));
        if (soon) {
            if (c.enrolled != null) head.append(node('span', c.enrolled + ' مسجل'));
            head.append(node('span', 'بعد ' + c.minutes + ' د', 'badge'));
            card.append(head);
            return card;
        }
        const status = c.group === 'overtime' ? 'محاولات مستمرة بعد الإغلاق' : c.group === 'scheduled' ? 'ضمن وقت الاختبار' : 'جارٍ الآن';
        head.append(node('span', status, 'badge online'));
        const openButton = node('button', 'مراقبة الطلاب', 'button');
        openButton.onclick = () => selectCard(c, '');
        head.append(openButton);
        if (c.attention) {
            const alert = node('button', 'تحتاج متابعة (' + c.attention + ')', 'button danger');
            alert.onclick = () => selectCard(c, 'attention');
            head.append(alert);
        }
        const stats = node('div', '', 'oem-stats');
        if (c.enrolled != null) stats.append(stat('المسجلون', c.enrolled));
        stats.append(stat('متصلون', c.online, 'good'));
        if (c.group === 'scheduled') stats.append(stat('سلّموا', c.submitted));
        if (c.enrolled != null) stats.append(stat('لم يبدأوا', Math.max(0, c.enrolled - c.started)));
        if (c.group !== 'practice') stats.append(stat('انقطع التواصل', c.away, c.away ? 'danger' : ''));
        if (c.expired) stats.append(stat('انتهى الوقت', c.expired, 'danger'));
        stats.append(stat('مشاكل الحفظ', c.issues, c.issues ? 'danger' : ''));
        card.append(head, stats);
        if (c.enrolled > 0) {
            const line = node('div', '', 'oem-participation');
            const progress = node('progress', '');
            progress.max = Math.max(c.enrolled, c.started);
            progress.value = c.started;
            line.append(node('span', 'بدأوا الاختبار ' + c.started + ' من ' + progress.max), progress);
            card.append(line);
        }
        return card;
    }

    function overview(data) {
        const sum = field => data.live.reduce((n, c) => n + c[field], 0);
        const practice = data.live.filter(c => c.group === 'practice');
        const live = data.live.filter(c => c.group !== 'practice');
        get('summary').replaceChildren(stat('اختبارات جارية', live.length), stat('تدريبات مباشرة', practice.length),
            stat('محاولات متصلة', sum('online'), 'good'), stat('تسليمات مجدولة', sum('submitted')),
            stat('تحتاج متابعة', sum('attention'), sum('attention') ? 'danger' : ''));
        const warnings = [];
        performancePanel(data.performance, warnings);
        if (sum('issues')) warnings.push('مشاكل حفظ في ' + sum('issues') + ' محاولة.');
        const disconnected = live.filter(c => c.away >= 3 && c.away / (c.online + c.away) >= 0.15);
        if (disconnected.length) warnings.push('انقطع التواصل مع عدة مشاركين في ' + disconnected.length + ' اختبار. تحقق من الاتصال.');
        const warning = warnings.join(' ');
        if (warning !== lastAlert) {
            get('alerts').textContent = warning;
            lastAlert = warning;
        }
        get('live').replaceChildren(...live.map(c => examCard(c)));
        if (!live.length) get('live').append(node('p','لا توجد اختبارات جارية الآن.', 'oem-empty'));
        get('practice').hidden = !practice.length;
        get('direct').replaceChildren(...practice.map(c => examCard(c)));
        get('soon').replaceChildren(...data.soon.map(c => examCard(c, true)));
        if (!data.soon.length) get('soon').append(node('p','لا توجد اختبارات تبدأ خلال الساعة القادمة.'));
        get('events').replaceChildren(...data.events.map(e => node('p', [e.occurred_at, events[e.event_name] || e.event_name,
            'الاختبار #' + e.exam_id, Number(e.attempt_id) ? 'المحاولة #' + e.attempt_id : ''].filter(Boolean).join(' · '))));
        if (!data.events.length) get('events').append(node('p','لا توجد أحداث بعد.'));
        const active = data.live.find(c => keyOf(c) === examKey);
        if (!active || !data.students) {
            examKey = '';
            get('detail').hidden = true;
            if (dialog.open && !busy) dialog.close();
            return;
        }
        rows = data.students;
        get('detail-title').textContent = active.title + ' · #' + active.id;
        get('detail').hidden = false;
        render();
        if (focusDetail) get('detail').scrollIntoView({block:'start'});
        focusDetail = false;
    }

    async function refresh() {
        clearTimeout(nextRefresh);
        const run = ++serial;
        let delay = 15000;
        loading = true;
        try {
            const data = await request('overview');
            if (run !== serial) return;
            overview(data);
            if (!data.live.length) delay = 30000;
            get('error').hidden = true;
            get('sync').textContent = 'آخر تحديث ' + data.time.slice(11);
        } catch (error) {
            if (run !== serial) return;
            get('error').hidden = false;
            get('error').textContent = 'تعذّر التحديث. قد تكون البيانات قديمة. ' + error.message;
        } finally {
            if (run === serial) {
                loading = false;
                nextRefresh = setTimeout(() => { if (!document.hidden && !busy) refresh(); }, delay);
            }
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
    get('back').onclick = () => {
        examKey = '';
        get('detail').hidden = true;
        get('running').scrollIntoView();
        refresh();
    };
    get('refresh').onclick = () => { if (!loading) refresh(); };
    document.addEventListener('visibilitychange', () => { if (!document.hidden && !loading) refresh(); });
    refresh();
})();
