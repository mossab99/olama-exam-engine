/**
 * Olama Exam Engine — Student Exam JS
 * Timer, autosave, question rendering, answer tracking, submit
 */
(function () {
    'use strict';

    const container = document.getElementById('oe-exam-container');

    if (!container) return;

    const config = {
        examId: parseInt(container.dataset.examId),
        ajaxUrl: container.dataset.ajaxUrl,
        nonce: container.dataset.nonce,
        studentUid: container.dataset.studentUid || '',
        examType: container.dataset.examType || '',
        isPreview: container.dataset.isPreview === '1',
    };

    const state = {
        attemptId: null,
        answers: {},
        flags: {},          // tracks which questions are flagged for review
        questions: [],
        totalQuestions: 0,
        durationMinutes: 0,
        startedAt: null,
        remainingSeconds: 0,
        timerInterval: null,
        autosaveInterval: null,
        submitted: false,
    };

    // ── Initialize ────────────────────────────────────────────
    init();

    function init(password = '') {
        ajax('olama_exam_start', { 
            exam_id: config.examId,
            exam_type: config.examType,
            student_uid: config.studentUid,
            password: password
        }, startExam, function (msg, data) {
            if (data && data.code === 'PASSWORD_REQUIRED') {
                showPasswordPrompt();
                return;
            }
            document.getElementById('oe-loading').innerHTML =
                '<p style="color:#dc2626;">❌ ' + escHtml(msg) + '</p>' +
                '<a href="?exam_view=dashboard&student_uid=' + config.studentUid + '" class="oe-btn oe-btn-outline" style="margin-top:16px;">← Back</a>';
        });
    }

    function startExam(data) {
            if (!data.questions && data.attempt_id) {
                state.submitted = true;
                state.questions = (data.details || []).map(detail => ({question_id: detail.question_id}));
                document.getElementById('oe-loading').style.display = 'none';
                showResults(data);
                return;
            }
            state.monitorRevision = Number(data.monitor_revision) || 0;
            if (data.resumed) {
                state.remainingSeconds = data.remaining_seconds;
            }

            state.attemptId = data.attempt_id;
            state.questions = data.questions;
            state.totalQuestions = data.total_questions;
            state.durationMinutes = data.duration_minutes;
            state.timerMode = data.timer_mode || 'countdown';
            state.elapsedSeconds = Number(data.elapsed_seconds) || 0;
            state.elapsedOrigin = Date.now() - state.elapsedSeconds * 1000;
            state.startedAt = data.started_at;
            
            // Force answers to be an object map, ignoring PHP sparse arrays
            const rawAnswers = (typeof data.answers === 'object' && !Array.isArray(data.answers)) ? data.answers : Object.assign({}, data.answers);
            
            // Restore flags if persisted in answers
            if (rawAnswers.__flags) {
                state.flags = rawAnswers.__flags;
                delete rawAnswers.__flags;
            } else {
                state.flags = {};
            }
            state.answers = rawAnswers;
            baseToken = data.save_token || '';
            acknowledged = snapshot();
            restoreDraft();
            


            if (!data.resumed) {
                state.remainingSeconds = data.duration_minutes * 60;
            }

            document.getElementById('oe-exam-title').textContent = data.exam_title;
            const studentNameEl = document.getElementById('oe-student-name');
            if (studentNameEl) studentNameEl.textContent = data.student_name;
            document.getElementById('oe-total-count').textContent = state.totalQuestions;

            renderQuestions();
            renderNavigation();
            updateProgress();
            startHeartbeat();
            startTimer();
            startAutosave();

            document.getElementById('oe-loading').style.display = 'none';
            document.getElementById('oe-header').style.display = '';
            document.getElementById('oe-questions').style.display = '';
            document.getElementById('oe-navigation').style.display = '';
            document.getElementById('oe-footer').style.display = '';

            setupStickyNavigation();

            // Observe question cards for fade-in
            setTimeout(observeCards, 100);
    }

    function setupStickyNavigation() {
        const header = document.getElementById('oe-header');
        const updateOffset = function () {
            const headerTop = parseFloat(window.getComputedStyle(header).top) || 0;
            container.style.setProperty('--oe-navigation-top',
                (headerTop + header.getBoundingClientRect().height + 12) + 'px');
        };
        updateOffset();
        window.addEventListener('resize', updateOffset);
        if (typeof ResizeObserver !== 'undefined') {
            const observer = new ResizeObserver(updateOffset);
            observer.observe(header);
        }
    }

    function showPasswordPrompt() {
        document.getElementById('oe-loading').style.display = 'none';
        
        const isAr = document.documentElement.lang === 'ar';
        let html = '<div class="oe-password-overlay">';
        html += '  <div class="oe-password-card">';
        html += '    <div class="oe-lock-icon">🔒</div>';
        html += '    <h3>' + (isAr ? 'كلمة مرور الاختبار' : 'Exam Password') + '</h3>';
        html += '    <p>' + (isAr ? 'هذا الاختبار محمي بكلمة مرور. يرجى إدخال كلمة المرور للمتابعة.' : 'This exam is password protected. Please enter the password to continue.') + '</p>';
        html += '    <input type="password" id="oe-password-input" placeholder="' + (isAr ? 'كلمة المرور' : 'Password') + '" autofocus>';
        html += '    <div id="oe-password-error" style="color:#dc2626; font-size:13px; margin-top:8px; display:none;">❌ ' + (isAr ? 'كلمة مرور غير صحيحة' : 'Incorrect password') + '</div>';
        html += '    <div class="oe-password-actions">';
        html += '      <button id="oe-password-btn" class="oe-btn oe-btn-primary">' + (isAr ? 'بدء الاختبار' : 'Start Exam') + '</button>';
        html += '      <a href="?exam_view=dashboard&student_uid=' + config.studentUid + '" class="oe-btn oe-btn-outline">' + (isAr ? 'إلغاء' : 'Cancel') + '</a>';
        html += '    </div>';
        html += '  </div>';
        html += '</div>';

        container.insertAdjacentHTML('beforeend', html);

        const input = document.getElementById('oe-password-input');
        const btn = document.getElementById('oe-password-btn');
        const error = document.getElementById('oe-password-error');

        btn.addEventListener('click', function() {
            const pass = input.value.trim();
            if (!pass) return;
            
            btn.disabled = true;
            btn.textContent = '⏳...';
            error.style.display = 'none';

            // Try to init again with password
            ajax('olama_exam_start', { 
                exam_id: config.examId,
                exam_type: config.examType,
                student_uid: config.studentUid,
                password: pass
            }, function (data) {
                document.querySelector('.oe-password-overlay').remove();
                document.getElementById('oe-loading').style.display = '';
                startExam(data);
            }, function (msg, data) {
                btn.disabled = false;
                btn.textContent = isAr ? 'بدء الاختبار' : 'Start Exam';
                error.textContent = data && data.code === 'PASSWORD_REQUIRED'
                    ? (isAr ? '❌ كلمة مرور غير صحيحة' : '❌ Incorrect password')
                    : '❌ ' + (msg || (isAr ? 'تعذر بدء الاختبار.' : 'Could not start the exam.'));
                error.style.display = 'block';
            });
        });

        input.addEventListener('keypress', function(e) {
            if (e.key === 'Enter') btn.click();
        });
    }

    // ── Render Questions ──────────────────────────────────────
    function renderQuestions() {
        const wrap = document.getElementById('oe-questions');
        if (window.OlamaExamMath) window.OlamaExamMath.clear(wrap);
        let html = '';
        let currentCategory = null;

        state.questions.forEach(function (q, idx) {
            const qId = q.question_id;
            const isAnswered = state.answers[qId] !== undefined && state.answers[qId] !== null && state.answers[qId] !== '';
            const answeredClass = isAnswered ? 'oe-answered' : '';

            if (q.category_name && q.category_name !== currentCategory) {
                currentCategory = q.category_name;
                html += '<h3 class="os-exam-subject-header oe-subject-header" style="margin-top: 24px; margin-bottom: 16px; font-size: 18px; font-weight: 700; color: #1e293b; padding-bottom: 8px; border-bottom: 2px solid #e2e8f0;">' + escHtml(currentCategory) + '</h3>';
            }

            html += '<div class="oe-question-card oee-math ' + answeredClass + '" data-qid="' + qId + '" id="q-' + qId + '">';
            html += '  <div class="oe-q-header">';
            html += '    <span class="oe-q-number">' + (idx + 1) + '</span>';
            html += '    <div class="oe-q-header-right">';
            html += '      <button type="button" class="oe-flag-btn" id="flag-' + qId + '" data-qid="' + qId + '" title="' + (document.documentElement.lang === 'ar' ? 'علّم للمراجعة' : 'Flag for review') + '">🚩</button>';
            html += '      <span class="oe-q-status" id="status-' + qId + '">' + (isAnswered ? '✅' : '⬜') + '</span>';
            html += '    </div>';
            html += '  </div>';

            // Question image
            if (q.image_filename) {
                html += '  <img class="oe-q-image" src="' + config.ajaxUrl + '?action=olama_exam_stream_image&file=' + encodeURIComponent(q.image_filename) + '" alt="">';
            }

            // Question text
            html += '  <div class="oe-q-text">' + q.question_text + '</div>';

            // Answer area by type
            html += renderAnswerArea(q, qId);

            html += '</div>';
        });

        wrap.innerHTML = html;
        bindAnswerEvents();
        if (window.OlamaExamMath) window.OlamaExamMath.typeset(wrap);
    }

    function renderNavigation() {
        const grid = document.getElementById('oe-nav-grid');
        if (!grid) return;

        let html = '';
        state.questions.forEach(function (q, idx) {
            const qId = q.question_id;
            const isAnswered = state.answers[qId] !== undefined && state.answers[qId] !== null && state.answers[qId] !== '';
            const isFlagged = !!state.flags[qId];
            let btnClass = 'oe-nav-btn';
            if (isFlagged)  btnClass += ' oe-nav-flagged';
            else if (isAnswered) btnClass += ' oe-nav-answered';

            html += '<button type="button" class="' + btnClass + '" id="nav-q-' + qId + '" data-qid="' + qId + '">';
            html += (idx + 1);
            html += '</button>';
        });

        grid.innerHTML = html;

        // Bind clicks
        grid.querySelectorAll('.oe-nav-btn').forEach(function (btn) {
            btn.addEventListener('click', function () {
                const qId = this.dataset.qid;
                const el = document.getElementById('q-' + qId);
                if (el) {
                    const navigation = document.getElementById('oe-navigation');
                    const headerOffset = parseFloat(container.style.getPropertyValue('--oe-navigation-top')) || 150;
                    const navigationHeight = window.matchMedia('(max-width: 900px)').matches
                        ? navigation.getBoundingClientRect().height + 12 : 0;
                    const elementPosition = el.getBoundingClientRect().top;
                    const offsetPosition = elementPosition + window.pageYOffset - headerOffset - navigationHeight;

                    window.scrollTo({
                        top: offsetPosition,
                        behavior: 'smooth'
                    });
                    
                    // Optional: highlight the card temporarily
                    el.classList.add('oe-highlight');
                    setTimeout(() => el.classList.remove('oe-highlight'), 2000);
                }
            });
        });

        // Finish link scroll
        const finishScroll = document.getElementById('oe-finish-scroll');
        if (finishScroll) {
            finishScroll.addEventListener('click', function() {
                const footer = document.getElementById('oe-footer');
                if (footer) {
                    footer.scrollIntoView({ behavior: 'smooth' });
                }
            });
        }
    }

    function renderAnswerArea(q, qId) {
        const saved = state.answers[qId];

        switch (q.type) {
            case 'mcq':
                return renderMCQ(q, qId, saved);
            case 'tf':
                return renderTF(q, qId, saved);
            case 'short':
                return renderShort(qId, saved);
            case 'matching':
                return renderMatching(q, qId, saved);
            case 'ordering':
                return renderOrdering(q, qId, saved);
            case 'fill_blank':
                return renderFillBlank(q, qId, saved);
            case 'essay':
                return renderEssay(qId, saved);
            default:
                return '<p>Unsupported question type</p>';
        }
    }

    function renderMCQ(q, qId, saved) {
        let html = '<div class="oe-choices">';
        const choices = q.answers.choices || [];
        choices.forEach(function (choice, i) {
            const sel = (saved !== undefined && parseInt(saved) === i) ? ' oe-selected' : '';
            html += '<div class="oe-choice' + sel + '" data-qid="' + qId + '" data-value="' + i + '">';
            html += '  <div class="oe-choice-radio"></div>';
            html += '  <span>' + escHtml(choice) + '</span>';
            html += '</div>';
        });
        html += '</div>';
        return html;
    }

    function renderTF(q, qId, saved) {
        const trueClass = (saved === true || saved === 'true') ? ' oe-selected-true' : '';
        const falseClass = (saved === false || saved === 'false') ? ' oe-selected-false' : '';
        return '<div class="oe-tf-container">' +
            '<button type="button" class="oe-tf-btn' + trueClass + '" data-qid="' + qId + '" data-value="true">✅ صح</button>' +
            '<button type="button" class="oe-tf-btn' + falseClass + '" data-qid="' + qId + '" data-value="false">❌ خطأ</button>' +
            '</div>';
    }

    function renderShort(qId, saved) {
        return '<input type="text" class="oe-short-input" data-qid="' + qId + '" ' +
            'placeholder="' + (document.documentElement.lang === 'ar' ? 'اكتب إجابتك...' : 'Type your answer...') + '" ' +
            'value="' + escAttr(saved || '') + '">';
    }

    function renderMatching(q, qId, saved) {
        const lefts = q.answers.lefts || [];
        const rights = q.answers.rights || [];
        const savedArr = Array.isArray(saved) ? saved : [];

        let html = '<div class="oe-matching-wrap">';

        // Left column: items with dropdowns
        html += '<div class="oe-matching-left">';
        lefts.forEach(function (left, i) {
            html += '<div class="oe-matching-item">';
            html += '  <span class="oe-match-label">' + escHtml(left) + '</span>';
            html += '  <select class="oe-match-select" data-qid="' + qId + '" data-index="' + i + '">';
            html += '    <option value="">—</option>';
            rights.forEach(function (right) {
                const sel = (savedArr[i] === right) ? ' selected' : '';
                html += '    <option value="' + escAttr(right) + '"' + sel + '>' + escHtml(right) + '</option>';
            });
            html += '  </select>';
            html += '</div>';
        });
        html += '</div>';

        html += '</div>';
        return html;
    }

    function renderOrdering(q, qId, saved) {
        const items = Array.isArray(saved) && saved.length > 0 ? saved : (q.answers.items || []);

        let html = '<div class="oe-ordering-list" data-qid="' + qId + '">';
        items.forEach(function (item, i) {
            html += '<div class="oe-ordering-item" data-value="' + escAttr(item) + '">';
            html += '  <span class="oe-ordering-grip">≡</span>';
            html += '  <span class="oe-ordering-num">' + (i + 1) + '</span>';
            html += '  <span>' + escHtml(item) + '</span>';
            html += '  <div class="oe-ordering-arrows">';
            html += '    <button type="button" class="oe-order-up" data-qid="' + qId + '">▲</button>';
            html += '    <button type="button" class="oe-order-down" data-qid="' + qId + '">▼</button>';
            html += '  </div>';
            html += '</div>';
        });
        html += '</div>';
        return html;
    }

    function renderFillBlank(q, qId, saved) {
        let text = q.question_text;
        const savedArr = Array.isArray(saved) ? saved : [];
        let blankIdx = 0;

        // Replace ____ with inputs
        text = text.replace(/_{3,}/g, function () {
            const val = savedArr[blankIdx] || '';
            const inp = '<input type="text" class="oe-fill-input" data-qid="' + qId + '" data-blank="' + blankIdx + '" value="' + escAttr(val) + '">';
            blankIdx++;
            return inp;
        });

        return '<div class="oe-fill-text">' + text + '</div>';
    }

    function renderEssay(qId, saved) {
        const val = saved || '';
        const wordCount = val.trim() ? val.trim().split(/\s+/).length : 0;
        return '<textarea class="oe-essay-textarea" data-qid="' + qId + '" placeholder="' +
            (document.documentElement.lang === 'ar' ? 'اكتب إجابتك...' : 'Type your answer...') + '">' +
            escHtml(val) + '</textarea>' +
            '<div class="oe-word-count" id="wc-' + qId + '">' + wordCount + ' ' +
            (document.documentElement.lang === 'ar' ? 'كلمة' : 'words') + '</div>';
    }

    // ── Bind Answer Events ────────────────────────────────────
    function bindAnswerEvents() {
        // MCQ
        document.querySelectorAll('.oe-choice').forEach(function (el) {
            el.addEventListener('click', function () {
                const qId = this.dataset.qid;
                const val = parseInt(this.dataset.value);
                // Deselect others
                document.querySelectorAll('.oe-choice[data-qid="' + qId + '"]').forEach(function (c) {
                    c.classList.remove('oe-selected');
                });
                this.classList.add('oe-selected');
                setAnswer(qId, val);
            });
        });

        // T/F
        document.querySelectorAll('.oe-tf-btn').forEach(function (el) {
            el.addEventListener('click', function () {
                const qId = this.dataset.qid;
                const val = this.dataset.value;
                document.querySelectorAll('.oe-tf-btn[data-qid="' + qId + '"]').forEach(function (b) {
                    b.classList.remove('oe-selected-true', 'oe-selected-false');
                });
                this.classList.add(val === 'true' ? 'oe-selected-true' : 'oe-selected-false');
                setAnswer(qId, val);
            });
        });

        // Short Answer
        document.querySelectorAll('.oe-short-input').forEach(function (el) {
            el.addEventListener('input', function () {
                setAnswer(this.dataset.qid, this.value);
            });
        });

        // Matching selects
        document.querySelectorAll('.oe-match-select').forEach(function (el) {
            el.addEventListener('change', function () {
                const qId = this.dataset.qid;
                const selects = document.querySelectorAll('.oe-match-select[data-qid="' + qId + '"]');
                const vals = [];
                selects.forEach(function (s) { vals.push(s.value); });
                setAnswer(qId, vals);
            });
        });

        // Ordering arrows
        document.querySelectorAll('.oe-order-up').forEach(function (el) {
            el.addEventListener('click', function (e) {
                e.stopPropagation();
                const item = this.closest('.oe-ordering-item');
                const prev = item.previousElementSibling;
                if (prev) {
                    item.parentNode.insertBefore(item, prev);
                    updateOrderingAnswer(this.dataset.qid);
                }
            });
        });
        document.querySelectorAll('.oe-order-down').forEach(function (el) {
            el.addEventListener('click', function (e) {
                e.stopPropagation();
                const item = this.closest('.oe-ordering-item');
                const next = item.nextElementSibling;
                if (next) {
                    item.parentNode.insertBefore(next, item);
                    updateOrderingAnswer(this.dataset.qid);
                }
            });
        });

        // Fill in blank
        document.querySelectorAll('.oe-fill-input').forEach(function (el) {
            el.addEventListener('input', function () {
                const qId = this.dataset.qid;
                const inputs = document.querySelectorAll('.oe-fill-input[data-qid="' + qId + '"]');
                const vals = [];
                inputs.forEach(function (inp) { vals.push(inp.value); });
                setAnswer(qId, vals);
            });
        });

        // Essay
        document.querySelectorAll('.oe-essay-textarea').forEach(function (el) {
            el.addEventListener('input', function () {
                setAnswer(this.dataset.qid, this.value);
                const wc = this.value.trim() ? this.value.trim().split(/\s+/).length : 0;
                const wcEl = document.getElementById('wc-' + this.dataset.qid);
                if (wcEl) wcEl.textContent = wc + ' ' + (document.documentElement.lang === 'ar' ? 'كلمة' : 'words');
            });
        });

        // Flag buttons
        document.querySelectorAll('.oe-flag-btn').forEach(function (el) {
            el.addEventListener('click', function (e) {
                e.stopPropagation();
                toggleFlag(this.dataset.qid);
            });
        });

        // Submit button
        document.getElementById('oe-submit-btn').addEventListener('click', confirmSubmit);

        // Modal buttons
        document.getElementById('oe-confirm-cancel').addEventListener('click', function () {
            document.getElementById('oe-confirm-modal').style.display = 'none';
        });
        document.getElementById('oe-confirm-ok').addEventListener('click', function () {
            document.getElementById('oe-confirm-modal').style.display = 'none';
            submitExam();
        });
    }

    function updateOrderingAnswer(qId) {
        const list = document.querySelector('.oe-ordering-list[data-qid="' + qId + '"]');
        const items = list.querySelectorAll('.oe-ordering-item');
        const vals = [];
        items.forEach(function (item, i) {
            vals.push(item.dataset.value);
            item.querySelector('.oe-ordering-num').textContent = i + 1;
        });
        setAnswer(qId, vals);
    }

    // ── Flag / Review Marking ─────────────────────────────────
    function toggleFlag(qId) {
        state.flags[qId] = !state.flags[qId];
        queueDraft();
        const isFlagged = state.flags[qId];

        // Update the question card border
        const card = document.getElementById('q-' + qId);
        if (card) {
            card.classList.toggle('oe-flagged', isFlagged);
        }

        // Update the flag button appearance
        const flagBtn = document.getElementById('flag-' + qId);
        if (flagBtn) {
            flagBtn.classList.toggle('oe-flag-active', isFlagged);
            flagBtn.title = isFlagged
                ? (document.documentElement.lang === 'ar' ? 'إلغاء التعليم' : 'Remove flag')
                : (document.documentElement.lang === 'ar' ? 'علّم للمراجعة' : 'Flag for review');
        }

        // Update the nav button — flagged takes priority over answered
        const navBtn = document.getElementById('nav-q-' + qId);
        if (navBtn) {
            if (isFlagged) {
                navBtn.classList.add('oe-nav-flagged');
                navBtn.classList.remove('oe-nav-answered');
            } else {
                navBtn.classList.remove('oe-nav-flagged');
                // Restore answered state if applicable
                const a = state.answers[qId];
                const hasAnswer = a !== undefined && a !== null && a !== '' &&
                    !(Array.isArray(a) && a.every(function (v) { return v === ''; }));
                if (hasAnswer) navBtn.classList.add('oe-nav-answered');
            }
        }
    }

    // ── Answer Tracking ───────────────────────────────────────
    function setAnswer(qId, value) {
        state.answers[qId] = value;
        queueDraft();
        updateProgress();

        // Update card visual
        const card = document.getElementById('q-' + qId);
        const statusEl = document.getElementById('status-' + qId);
        const navBtn = document.getElementById('nav-q-' + qId);

        if (card) {
            const hasAnswer = value !== null && value !== '' && value !== undefined &&
                !(Array.isArray(value) && value.every(function (v) { return v === ''; }));
            
            const isFlagged = !!state.flags[qId];

            if (hasAnswer) {
                card.classList.add('oe-answered');
                if (statusEl) statusEl.textContent = '✅';
                if (navBtn && !isFlagged) navBtn.classList.add('oe-nav-answered');
            } else {
                card.classList.remove('oe-answered');
                if (statusEl) statusEl.textContent = '⬜';
                if (navBtn) navBtn.classList.remove('oe-nav-answered');
            }
        }
    }

    function updateProgress() {
        let answered = 0;
        state.questions.forEach(function (q) {
            const a = state.answers[q.question_id];
            if (a !== undefined && a !== null && a !== '' &&
                !(Array.isArray(a) && a.every(function (v) { return v === ''; }))) {
                answered++;
            }
        });
        document.getElementById('oe-answered-count').textContent = answered;
        const pct = state.totalQuestions > 0 ? (answered / state.totalQuestions * 100) : 0;
        document.getElementById('oe-progress-bar').style.width = pct + '%';
    }

    // ── Timer ─────────────────────────────────────────────────
    function startHeartbeat() {
        if (config.isPreview || !config.studentUid || state.heartbeat) return;
        function ping() {
            if (state.submitted || state.pinging) return;
            state.pinging = true;
            const answered = state.questions.filter(q => {
                const value = state.answers[q.question_id];
                return (Array.isArray(value) ? value : [value]).some(v => v != null && String(v).trim() !== '');
            }).length;
            const sent = Date.now();
            ajax('olama_exam_heartbeat', {
                attempt_id: state.attemptId, student_uid: config.studentUid,
                answered: answered, save_issue: state.saveIssue ? 1 : 0
            }, function (data) {
                state.pinging = false;
                if (state.submitted || state.timerMode === 'elapsed' || data.remaining_seconds == null ||
                    data.monitor_revision < state.monitorRevision) return;
                state.monitorRevision = data.monitor_revision;
                const delay = Math.floor((Date.now() - sent) / 2000);
                state.remainingSeconds = Math.max(0, data.remaining_seconds - delay);
                updateTimerDisplay();
            }, function () { state.pinging = false; });
        }
        state.heartbeat = setInterval(ping, 25000 + Math.floor(Math.random() * 5000));
        window.addEventListener('online', ping);
        document.addEventListener('visibilitychange', function () { if (!document.hidden) ping(); });
        ping();
    }

    function startTimer() {
        updateTimerDisplay();
        state.timerInterval = setInterval(function () {
            if (state.timerMode === 'elapsed') {
                state.elapsedSeconds = Math.floor((Date.now() - state.elapsedOrigin) / 1000);
                updateTimerDisplay();
                return;
            }
            state.remainingSeconds--;
            updateTimerDisplay();

            if (state.remainingSeconds <= 0) {
                clearInterval(state.timerInterval);
                submitExam(true);
            }
        }, 1000);
    }

    function updateTimerDisplay() {
        const secs = Math.max(0, state.timerMode === 'elapsed' ? state.elapsedSeconds : state.remainingSeconds);
        const m = Math.floor(secs / 60);
        const s = secs % 60;
        const display = (m < 10 ? '0' : '') + m + ':' + (s < 10 ? '0' : '') + s;

        const timerEl = document.getElementById('oe-timer');
        document.getElementById('oe-timer-display').textContent = display;

        // Timer states
        timerEl.classList.remove('oe-warning', 'oe-critical');
        if (state.timerMode === 'elapsed') {
                if (!timerEl.querySelector('.oe-elapsed-label')) {
                    const label = document.createElement('small');
                    label.className = 'oe-elapsed-label';
                    label.textContent = 'الوقت المنقضي';
                    timerEl.prepend(label);
                }
            timerEl.title = 'الوقت المنقضي — لا يوجد حد زمني';
            timerEl.setAttribute('aria-label', 'الوقت المنقضي');
            return;
        }
        if (secs <= 60) {
            timerEl.classList.add('oe-critical');
        } else if (secs <= 300) {
            timerEl.classList.add('oe-warning');
        }
    }

    // ── Autosave ──────────────────────────────────────────────
    var autosaveRetryCount = 0;
    var MAX_AUTOSAVE_RETRIES = 3;
    var autosaveRetryTimer = null;

    let acknowledged, pendingSave, draftTimer, baseToken = '';
    let savePending = false;
    let conflict = false;

    function snapshot() {
        return JSON.stringify(Object.assign({}, state.answers, { __flags: state.flags }));
    }

    function draftKey() {
        return 'oe_draft_' + state.attemptId + '_' + state.startedAt + '_' + config.studentUid;
    }

    // Keep recovery local to this tab, including changes made during a request.
    function storeDraft() {
        clearTimeout(draftTimer);
        try {
            const answers = snapshot();
            if (!pendingSave && answers === acknowledged) {
                sessionStorage.removeItem(draftKey());
            } else {
                sessionStorage.setItem(draftKey(), JSON.stringify({
                    answers, baseToken, pending: pendingSave && pendingSave.token
                }));
            }
        } catch (e) { /* Storage can be unavailable on managed devices. */ }
    }

    function queueDraft() {
        clearTimeout(draftTimer);
        draftTimer = setTimeout(storeDraft, 250);
    }

    function restoreDraft() {
        try {
            const draft = JSON.parse(sessionStorage.getItem(draftKey()));
            if (!draft || ![draft.baseToken, draft.pending].includes(baseToken)) return;
            const answers = JSON.parse(draft.answers);
            state.flags = answers.__flags || {};
            delete answers.__flags;
            state.answers = answers;
        } catch (e) { /* Keep the server snapshot. */ }
    }

    window.addEventListener('pagehide', function () {
        if (state.attemptId && !state.submitted) storeDraft();
    });

    function startAutosave() {
        clearTimeout(state.autosaveInterval);
        state.autosaveInterval = setTimeout(function tick() {
            if (state.submitted || conflict) return;
            state.autosaveInterval = setTimeout(tick, 90000);
            if (!autosaveRetryTimer) {
                autosaveRetryCount = 0;
                doAutosave();
            }
        }, 60000 + Math.floor(Math.random() * 30000));
    }

    function doAutosave() {
        autosaveRetryTimer = null;
        if (state.submitted || savePending || conflict) return;
        if (!pendingSave) {
            const answers = snapshot();
            if (answers === acknowledged) return;
            const bytes = crypto.getRandomValues(new Uint8Array(16));
            const token = Array.from(bytes, b => b.toString(16).padStart(2, '0')).join('');
            pendingSave = { answers, token };
        }
        const sent = pendingSave;
        savePending = true;
        storeDraft();
        var statusEl = document.getElementById('oe-autosave-status');
        if (statusEl) {
            statusEl.className = 'oe-autosave-status oe-saving';
            statusEl.textContent = '💾 ' + (document.documentElement.lang === 'ar' ? 'جاري الحفظ...' : 'Saving...');
        }

        ajax('olama_exam_autosave', {
            attempt_id: state.attemptId,
            student_uid: config.studentUid,
            answers_json: sent.answers,
            base_token: baseToken,
            save_token: sent.token,
        }, function () {
            state.saveIssue = false;
            baseToken = sent.token;
            acknowledged = sent.answers;
            pendingSave = null;
            savePending = false;
            if (state.submitted) return;
            storeDraft();
            const retried = autosaveRetryCount > 0;
            autosaveRetryCount = 0;
            if (snapshot() !== acknowledged) {
                // Avoid a tight save loop while a student is typing a long essay.
                if (retried) autosaveRetryTimer = setTimeout(doAutosave, 1500);
                if (statusEl) statusEl.textContent = '';
                return;
            }
            if (statusEl) {
                statusEl.className = 'oe-autosave-status oe-saved';
                statusEl.textContent = '💾 ' + (document.documentElement.lang === 'ar' ? 'تم الحفظ' : 'Saved just now');
                setTimeout(function () {
                    if (!statusEl.classList.contains('oe-saved')) return;
                    statusEl.textContent = '';
                    statusEl.className = 'oe-autosave-status';
                }, 5000);
            }
        }, function (message, error) {
            savePending = false;
            state.saveIssue = true;
            if (error && error.code === 'save_conflict') {
                conflict = true;
                if (statusEl) {
                    statusEl.className = 'oe-autosave-status oe-failed';
                    statusEl.textContent = document.documentElement.lang === 'ar' ? 'توقف الحفظ' : 'Save conflict';
                }
                if (!state.submitted) alert(document.documentElement.lang === 'ar'
                    ? 'تغيرت المحاولة في نافذة أخرى. توقف الحفظ. تحقق من النافذة الأخرى قبل إعادة التحميل.'
                    : message);
                return;
            }
            if (state.submitted) return;
            autosaveRetryCount++;
            if (autosaveRetryCount <= MAX_AUTOSAVE_RETRIES) {
                // Exponential backoff: 15s, 30s, 60s
                var delay = Math.min(15000 * Math.pow(2, autosaveRetryCount - 1), 60000) * (0.8 + Math.random() * 0.2);
                if (statusEl) {
                    statusEl.className = 'oe-autosave-status oe-failed';
                    statusEl.textContent = '⚠️ ' + (document.documentElement.lang === 'ar' ? 'فشل الحفظ، سيتم إعادة المحاولة...' : 'Save failed, will retry...');
                }
                autosaveRetryTimer = setTimeout(doAutosave, delay);
            } else {
                // Stop retrying after max attempts
                if (statusEl) {
                    statusEl.className = 'oe-autosave-status oe-failed';
                    statusEl.textContent = '⚠️ ' + (document.documentElement.lang === 'ar' ? 'تعذر الحفظ. أبقِ هذه الصفحة مفتوحة.' : 'Save failed. Keep this tab open.');
                }
                storeDraft();
            }
        });
    }

    // ── Submit ─────────────────────────────────────────────────
    function confirmSubmit() {
        // Count unanswered
        let unanswered = 0;
        state.questions.forEach(function (q) {
            const a = state.answers[q.question_id];
            if (a === undefined || a === null || a === '' ||
                (Array.isArray(a) && a.every(function (v) { return v === ''; }))) {
                unanswered++;
            }
        });

        const text = document.getElementById('oe-confirm-text');
        if (unanswered > 0) {
            text.textContent = (document.documentElement.lang === 'ar'
                ? 'لديك ' + unanswered + ' سؤال/أسئلة بدون إجابة. هل أنت متأكد من التسليم؟'
                : 'You have ' + unanswered + ' unanswered question(s). Are you sure you want to submit?');
        } else {
            text.textContent = (document.documentElement.lang === 'ar'
                ? 'هل أنت متأكد من تسليم الاختبار؟'
                : 'Are you sure you want to submit this exam?');
        }

        document.getElementById('oe-confirm-modal').style.display = '';
    }

    function submitExam(isTimeout) {
        if (state.submitted) return;
        storeDraft();
        state.submitted = true;

        clearInterval(state.timerInterval);
        clearTimeout(state.autosaveInterval);
        // Cancel any pending autosave retry
        if (autosaveRetryTimer) {
            clearTimeout(autosaveRetryTimer);
            autosaveRetryTimer = null;
        }

        const payload = Object.assign({}, state.answers, { __flags: state.flags });
        const started = Date.now();
        const examQuestions = document.getElementById('oe-questions');
        const buttonText = document.getElementById('oe-submit-btn')?.textContent;
        if (examQuestions) examQuestions.inert = true;
        doSubmit();

        function doSubmit() {
            const submitBtn = document.getElementById('oe-submit-btn');
            if (submitBtn) {
                submitBtn.disabled = true;
                submitBtn.textContent = document.documentElement.lang === 'ar' ? '⏳ جاري التسليم...' : '⏳ Submitting...';
            }

            ajax('olama_exam_submit', {
                final_snapshot: 1,
                ...(isTimeout ? {timer_revision: state.monitorRevision} : {}),
                base_token: baseToken,
                pending_token: pendingSave ? pendingSave.token : '',
                answers_json: JSON.stringify(payload),
                attempt_id: state.attemptId,
                student_uid: config.studentUid,
            }, function (data) {
                if (data.time_extended) {
                    state.submitted = false;
                    state.monitorRevision = data.monitor_revision;
                    state.remainingSeconds = data.remaining_seconds;
                    if (examQuestions) examQuestions.inert = false;
                    if (submitBtn) {
                        submitBtn.disabled = false;
                        submitBtn.textContent = buttonText;
                    }
                    startTimer();
                    startAutosave();
                    return;
                }
                clearInterval(state.heartbeat);
                try { sessionStorage.removeItem(draftKey()); } catch (e) {}
                showResults(data);
            }, function (msg) {
                alert('Error: ' + msg);
                state.submitted = false;
                state.remainingSeconds -= Math.floor((Date.now() - started) / 1000);
                if (state.timerMode === 'elapsed' || state.remainingSeconds > 0) {
                    if (examQuestions) examQuestions.inert = false;
                    startTimer();
                    startAutosave();
                } else {
                    updateTimerDisplay();
                    const questions = document.getElementById('oe-questions');
                    if (questions) questions.inert = true;
                }
                if (submitBtn) {
                    submitBtn.disabled = false;
                    submitBtn.textContent = '✅ Submit Exam';
                }
            });
        }
    }

    // ── Results Display ───────────────────────────────────────
    function showResults(data) {
        document.getElementById('oe-header').style.display = 'none';
        document.getElementById('oe-questions').style.display = 'none';
        document.getElementById('oe-footer').style.display = 'none';

        // Keep navigation visible but refresh it for result mode
        const navGrid = document.getElementById('oe-nav-grid');
        if (navGrid) {
            let navHtml = '';
            // If data.details exists, use it to show correct/incorrect colors in nav
            const detailsMap = {};
            if (data.details) {
                data.details.forEach((d, i) => {
                    detailsMap[i] = d.status; // status is 'correct', 'incorrect', or 'pending'
                });
            }

            state.questions.forEach(function (q, idx) {
                const qId = q.question_id;
                const isFlagged = !!state.flags[qId];
                let btnClass = 'oe-nav-btn';
                
                if (data.details) {
                    // Result mode colors
                    const status = detailsMap[idx];
                    if (status === 'correct') btnClass += ' oe-nav-correct';
                    else if (status === 'incorrect') btnClass += ' oe-nav-incorrect';
                    else if (status === 'pending') btnClass += ' oe-nav-pending';
                }

                if (isFlagged) btnClass += ' oe-nav-flagged-mini'; // Small indicator for flag in result mode

                navHtml += '<button type="button" class="' + btnClass + '" id="nav-rev-q-' + qId + '" data-qid="' + qId + '" data-idx="' + idx + '">';
                navHtml += (idx + 1);
                navHtml += '</button>';
            });
            navGrid.innerHTML = navHtml;

            // Re-bind clicks for review cards
            navGrid.querySelectorAll('.oe-nav-btn').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    const idx = this.dataset.idx;
                    const cards = document.querySelectorAll('.oe-review-card');
                    if (cards[idx]) {
                        cards[idx].scrollIntoView({ behavior: 'smooth', block: 'center' });
                        cards[idx].classList.add('oe-highlight');
                        setTimeout(() => cards[idx].classList.remove('oe-highlight'), 2000);
                    }
                });
            });
        }

        const resultsEl = document.getElementById('oe-results');
        resultsEl.style.display = '';

        const isArabic = /^ar(-|$)/i.test(document.documentElement.lang);

        const timingHtml = previewTimingHtml(data && data.preview_timing, isArabic);

        // Determine if results should be shown.
        // Three independent conditions that all must be met to display results:
        // 1. show_results flag must be explicitly truthy (not 0, "0", false, null, undefined)
        // 2. percentage must exist and be a valid number
        // 3. score and max_score must exist
        // EXCEPTION: Always show results if in preview mode (simulation)
        var showResultsFlag = (data && parseInt(data.show_results, 10) === 1) || config.isPreview;
        var hasValidScore = data &&
            typeof data.percentage !== 'undefined' && data.percentage !== null &&
            typeof data.score !== 'undefined' && data.score !== null &&
            typeof data.max_score !== 'undefined' && data.max_score !== null;

        if (!showResultsFlag || !hasValidScore) {
            let html = '<div class="oe-score-summary" style="text-align:center; padding: 60px 20px;">';
            html += '  <div style="font-size: 64px; margin-bottom: 20px;">✅</div>';
            html += '  <h2 style="color: var(--oe-primary); margin-bottom: 12px;">' + (isArabic ? 'تم تسليم الاختبار بنجاح' : 'Exam Submitted Successfully') + '</h2>';
            html += '  <p style="color: #64748b; font-size: 16px;">' + (isArabic ? 'شكراً لك! لقد تم استلام إجاباتك بنجاح. سيتم الإعلان عن النتائج لاحقاً.' : 'Thank you! Your answers have been received. Results will be announced later.') + '</p>';
            html += '  <div style="margin-top: 40px;">';
            const finalUid = config.studentUid || new URLSearchParams(window.location.search).get('student_uid') || '';
            html += '    <a href="?exam_view=dashboard&student_uid=' + finalUid + '" class="oe-btn oe-btn-primary oe-btn-lg">← ' + (isArabic ? 'العودة للوحة التحكم' : 'Back to Dashboard') + '</a>';
            html += '  </div>';
            html += '</div>';
            resultsEl.innerHTML = html + timingHtml;
            window.scrollTo({ top: 0, behavior: 'smooth' });
            return;
        }

        const resultLabels = {
            'pass': isArabic ? 'ناجح ✅' : 'PASS ✅',
            'fail': isArabic ? 'راسب ❌' : 'FAIL ❌',
            'pending': isArabic ? 'قيد المراجعة ⏳' : 'PENDING ⏳'
        };

        const pct = parseFloat(data.percentage);
        const radius = 90;
        const circumference = 2 * Math.PI * radius;
        const offset = circumference - (pct / 100) * circumference;

        let html = '<div class="oe-score-summary">';
        
        // Circular Progress
        html += '<div class="oe-result-circle-wrap">';
        html += '  <svg class="oe-result-svg" viewBox="0 0 200 200">';
        html += '    <circle class="oe-result-bg-circle" cx="100" cy="100" r="' + radius + '"></circle>';
        html += '    <circle class="oe-result-progress-circle" id="oe-result-circle" cx="100" cy="100" r="' + radius + '"></circle>';
        html += '  </svg>';
        html += '  <div class="oe-score-content">';
        html += '    <span class="oe-score-number" style="font-size: 28px;">' + data.score + ' / ' + data.max_score + '</span>';
        html += '    <span class="oe-score-text" style="font-size: 20px; font-weight: 600; color: var(--oe-primary);">' + data.percentage + '%</span>';
        html += '  </div>';
        html += '</div>';

        html += '<div class="oe-result-label oe-result-' + data.result + '">' + (resultLabels[data.result] || data.result) + '</div>';

        html += timingHtml;

        // Stats Grid
        html += '<div class="oe-stats-grid">';
        html += '  <div class="oe-stat-card">';
        html += '    <span class="oe-stat-val">' + state.totalQuestions + '</span>';
        html += '    <span class="oe-stat-label">' + (isArabic ? 'إجمالي الأسئلة' : 'Total') + '</span>';
        html += '  </div>';

        let correctCount = 0;
        if (data.details) {
            correctCount = data.details.filter(function(d) { return d.status === 'correct'; }).length;
        }
        html += '  <div class="oe-stat-card">';
        html += '    <span class="oe-stat-val" style="color:var(--oe-success)">' + correctCount + '</span>';
        html += '    <span class="oe-stat-label">' + (isArabic ? 'صحيحة' : 'Correct') + '</span>';
        html += '  </div>';

        html += '  <div class="oe-stat-card">';
        html += '    <span class="oe-stat-val">' + data.percentage + '%</span>';
        html += '    <span class="oe-stat-label">' + (isArabic ? 'النسبة' : 'Grade') + '</span>';
        html += '  </div>';
        html += '</div>'; 
        html += '</div>';

        // Feature: Show answers if show_results AND show_correct_answers are true
        if (data.details) {
            html += '<div class="oe-answer-review">';
            data.details.forEach(function (d, i) {
                const cardClass = d.status === 'correct' ? 'oe-correct' : (d.status === 'pending' ? 'oe-pending' : 'oe-incorrect');
                const statusIcon = d.status === 'correct' ? '✅' : (d.status === 'pending' ? '⏳' : '❌');

                html += '<div class="oe-review-card ' + cardClass + '">';
                html += '  <div class="oe-review-header">';
                html += '    <div style="display:flex; align-items:center; gap:8px;">';
                html += '      <span class="oe-review-num">' + (isArabic ? 'سؤال ' : 'Question ') + (i + 1) + '</span>';
                const qId = state.questions[i].question_id;
                if (state.flags[qId]) {
                    html += '  <span class="oe-flag-mini" title="' + (isArabic ? 'تم تعليم هذا السؤال' : 'Flagged for review') + '">🚩</span>';
                }
                html += '    </div>';
                html += '    <span class="oe-review-status">' + statusIcon + '</span>';
                html += '  </div>';
                html += '  <div class="oe-review-question">' + d.text + '</div>';
                
                if (data.show_correct_answers && d.correct_answer) {
                    html += '  <div class="oe-review-correct-box oee-math" style="margin-top: 12px; padding: 10px; background: #f0fdf4; border: 1px solid #bbf7d0; border-radius: 6px;">';
                    html += '    <strong style="color: #166534; font-size: 13px;">' + (isArabic ? 'الإجابة الصحيحة:' : 'Correct Answer:') + '</strong>';
                    html += '    <div style="margin-top: 4px; color: #15803d; font-weight: 500;">' + formatCorrectAnswer(d) + '</div>';
                    html += '  </div>';
                }

                if (d.explanation) {
                    html += '  <div class="oe-review-explanation">📖 ' + d.explanation + '</div>';
                }
                html += '</div>';
            });
            html += '</div>';
        }

        html += '<div style="text-align:center; margin-top:40px;">';
        const finalUid2 = config.studentUid || new URLSearchParams(window.location.search).get('student_uid') || '';
        html += '<a href="?exam_view=dashboard&student_uid=' + finalUid2 + '" class="oe-btn oe-btn-primary oe-btn-lg">← ' + (isArabic ? 'العودة للوحة التحكم' : 'Back to Dashboard') + '</a>';
        html += '</div>';

        resultsEl.innerHTML = html;
        if (window.OlamaExamMath) window.OlamaExamMath.typeset(resultsEl);

        function formatCorrectAnswer(d) {
            if (!d.correct_answer) return '';
            switch (d.type) {
                case 'mcq':
                    return escHtml(d.correct_answer.correct_text || '');
                case 'tf':
                    const val = d.correct_answer.correct;
                    if (isArabic) return (val === true || val === 'true') ? 'صح' : 'خطأ';
                    return (val === true || val === 'true') ? 'True' : 'False';
                case 'short':
                case 'fill_blank':
                    const answers = d.correct_answer.answers || [];
                    return escHtml(Array.isArray(answers) ? answers.join(' | ') : answers);
                case 'matching':
                    if (!d.correct_answer.pairs) return '';
                    return d.correct_answer.pairs.map(p => escHtml(p.left + ' → ' + p.right)).join('<br>');
                case 'ordering':
                    const items = d.correct_answer.correct_order || [];
                    return items.map((it, idx) => escHtml((idx + 1) + '. ' + it)).join(' → ');
                default:
                    return '';
            }
        }

        // Animate the circle
        setTimeout(function() {
            const circle = document.getElementById('oe-result-circle');
            if (circle) {
                circle.style.strokeDashoffset = offset;
            }
        }, 100);

        // Scroll to top to see result
        window.scrollTo({ top: 0, behavior: 'smooth' });
    }

    // ── Intersection Observer for fade-in ─────────────────────
    function observeCards() {
        const cards = document.querySelectorAll('.oe-question-card');
        if (!('IntersectionObserver' in window)) {
            cards.forEach(function (c) { c.classList.add('oe-visible'); });
            return;
        }

        const observer = new IntersectionObserver(function (entries) {
            entries.forEach(function (entry) {
                if (entry.isIntersecting) {
                    entry.target.classList.add('oe-visible');
                }
            });
        }, { threshold: 0.1 });

        cards.forEach(function (card) { observer.observe(card); });
    }

    // ── AJAX Helper ───────────────────────────────────────────
    // Send only aggregate browser observations with the next write.
    let previousSaveMs = 0, disconnects = 0, imageErrors = 0;
    window.addEventListener('offline', function () { disconnects++; });
    window.addEventListener('error', function (event) {
        if (event.target instanceof HTMLImageElement) imageErrors++;
    }, true);
    function ajax(action, data, onSuccess, onError) {
        const startedAt = performance.now();
        if (action === 'olama_exam_autosave' || action === 'olama_exam_submit') {
            data.previous_save_ms = previousSaveMs;
            data.disconnects = disconnects;
            data.image_errors = imageErrors;
            disconnects = imageErrors = previousSaveMs = 0;
        }
        data.action = action;
        data.nonce = config.nonce;
        if (config.isPreview) {
            data.is_preview = 1;
        }

        // Use URLSearchParams for plain form encoding (more WAF-friendly than FormData)
        var params = new URLSearchParams();
        Object.keys(data).forEach(function (key) {
            var val = data[key];
            if (typeof val === 'object' && val !== null) {
                params.append(key, JSON.stringify(val));
            } else {
                params.append(key, val);
            }
        });

        const controller = (action === 'olama_exam_autosave' || action === 'olama_exam_heartbeat') && typeof AbortController !== 'undefined'
            ? new AbortController() : null;
        const timeout = controller && setTimeout(() => controller.abort(), 20000);
        fetch(config.ajaxUrl, {
            signal: controller ? controller.signal : undefined,
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
            body: params.toString(),
            credentials: 'same-origin',
        })
            .then(function (response) {
                return response.json().catch(function () {
                    return null;
                }).then(function (result) {
                    if (!response.ok) {
                        const message = result && result.data && result.data.message
                            ? result.data.message
                            : 'HTTP ' + response.status;
                        throw new Error(message);
                    }
                    if (!result) {
                        throw new Error('Invalid server response.');
                    }
                    return result;
                });
            })
            .then(function (result) {
                if (timeout) clearTimeout(timeout);
                if (result.success) {
                    if (action === 'olama_exam_autosave') previousSaveMs = Math.round(performance.now() - startedAt);
                    onSuccess(result.data);
                } else {
                    (onError || function () { })(result.data ? result.data.message : 'Unknown error', result.data);
                }
            })
            .catch(function (err) {
                if (timeout) clearTimeout(timeout);
                (onError || function () { })(err.message || 'Network error');
            });
    }

    // ── Utilities ─────────────────────────────────────────────
    function previewTimingHtml(timing, isArabic) {
        if (!config.isPreview || !timing) return '';
        const labels = isArabic ? ['وقت البداية', 'وقت النهاية', 'المدة'] : ['Start Time', 'End Time', 'Duration'];
        const cards = [timing.start, timing.end, timing.duration].map((value, index) =>
            '<div class="oe-stat-card"><span class="oe-stat-label">' + labels[index] + '</span>' +
            '<strong dir="ltr" style="display:block;font-variant-numeric:tabular-nums">' + escHtml(value || '—') + '</strong></div>'
        );
        return '<div class="oe-stats-grid" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(175px,1fr))">' + cards.join('') + '</div>';
    }

    function escHtml(str) {
        if (!str) return '';
        var d = document.createElement('div');
        d.textContent = String(str);
        return d.innerHTML;
    }

    function escAttr(str) {
        return String(str || '').replace(/"/g, '&quot;').replace(/'/g, '&#39;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
    }

    // ── Page Unload Warning ───────────────────────────────────
    window.addEventListener('beforeunload', function (e) {
        if (!state.submitted && state.attemptId) {
            e.preventDefault();
            e.returnValue = '';
        }
    });

})();
