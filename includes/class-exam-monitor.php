<?php
if (!defined('ABSPATH')) exit;

class Olama_Exam_Monitor
{
    // The three exam catalogs have independent, overlapping numeric IDs.
    private const CATALOGS = array(
        'school' => 'olama_exam_exams',
        'acceptance' => 'oee_acceptance_tests',
        'student_acceptance' => 'oee_student_tests',
    );

    public static function render()
    {
        if (!Olama_Exam_Ajax::can_supervise_exams()) {
            wp_die(olama_exam_translate('Access Denied'));
        }
        include OLAMA_EXAM_PATH . 'admin/views/exam-monitor.php';
    }

    private static function exam($type, $id, $lock = false)
    {
        global $wpdb;
        if (!isset(self::CATALOGS[$type])) return null;
        $table = $wpdb->prefix . self::CATALOGS[$type];
        $columns = $type === 'school'
            ? 'duration_minutes, exam_type, section_id, academic_year_id, is_placement, start_time, end_time, show_results'
            : 'duration_min AS duration_minutes, expires_at';
        return $wpdb->get_row($wpdb->prepare("SELECT id, status, $columns FROM $table WHERE id = %d" .
            ($lock ? ' FOR UPDATE' : ''), $id));
    }

    // Client progress is advisory. Only the normal save/submit path writes answers and saved counts.
    public static function heartbeat($attempt, $answered, $issue)
    {
        $exam = self::exam($attempt->exam_type, $attempt->exam_id);
        if (!$exam) return new WP_Error('unavailable', 'Exam unavailable.');
        $deadline = Olama_Exam_Engine::deadline($attempt, $exam);
        $remaining = $deadline === null ? null : max(0, $deadline - current_time('timestamp'));
        $written = Olama_Exam_Engine::update_attempt(array(
            'last_seen_at' => current_time('mysql'),
            'live_count' => min((int) $attempt->question_count, max(0, (int) $answered)),
            'save_issue' => (int) $issue,
        ), array('id' => $attempt->id, 'submitted_at' => null, 'is_preview' => 0,
            'monitor_revision' => $attempt->monitor_revision));
        if ($written === false) return new WP_Error('unavailable', 'Heartbeat failed.');
        return array('remaining_seconds' => $remaining, 'monitor_revision' => (int) $attempt->monitor_revision);
    }

    public static function request($input)
    {
        if (!Olama_Exam_Ajax::can_supervise_exams()) return new WP_Error('denied', 'Access denied.');
        $operation = $input['operation'] ?? 'list';
        if ($operation === 'overview') {
            $data = Olama_Exam_Overview::load();
            if (is_wp_error($data)) return $data;
            $selected = sanitize_text_field($input['selected'] ?? '');
            if ($selected && isset($data['live'][$selected])) {
                $card = $data['live'][$selected];
                $exam = self::exam($card['type'], $card['id']);
                if ($exam && in_array($exam->status, array('active', 'closed'), true)) {
                    $detail = self::roster($card['type'], $exam, $card['group'] !== 'scheduled');
                    if (is_wp_error($detail)) return $detail;
                    $data['students'] = $detail['students'];
                }
            }
            $data['live'] = array_values($data['live']);
            return $data;
        }
        $type = sanitize_text_field($input['exam_type'] ?? '');
        $id = (int) ($input['exam_id'] ?? 0);
        $exam = self::exam($type, $id);
        if (!$exam || ($exam->status !== 'active' && !($operation === 'history' && $exam->status === 'closed'))) {
            return new WP_Error('inactive', 'الاختبار غير نشط. حدّث الصفحة.');
        }
        if ($operation === 'list') return self::roster($type, $exam);

        global $wpdb;
        $attempt = $wpdb->get_row($wpdb->prepare("SELECT id, exam_id, exam_type, student_uid FROM {$wpdb->prefix}olama_exam_attempts
            WHERE id = %d AND exam_id = %d AND exam_type = %s AND is_preview = 0", (int) ($input['attempt_id'] ?? 0), $id, $type));
        if (!$attempt) return new WP_Error('missing', 'المحاولة غير متاحة.');
        if ($operation === 'history') {
            $rows = $wpdb->get_results($wpdb->prepare("SELECT id, started_at, submitted_at, result, score, max_score
                FROM {$wpdb->prefix}olama_exam_attempts WHERE exam_id = %d AND exam_type = %s AND student_uid = %s
                AND is_preview = 0 ORDER BY id DESC LIMIT 50", $id, $type, $attempt->student_uid));
            $events = $wpdb->get_results($wpdb->prepare("SELECT occurred_at, actor_id, event_name, old_value, new_value
                FROM {$wpdb->prefix}olama_exam_audit WHERE attempt_id = %d AND exam_id = %d AND exam_type = %s
                ORDER BY id DESC LIMIT 50", $attempt->id, $id, $type));
            return array('attempts' => $rows, 'events' => $events);
        }
        $minutes = filter_var($input['minutes'] ?? null, FILTER_VALIDATE_INT);
        if (!in_array($operation, array('extend', 'reopen'), true) || $minutes < 1 || $minutes > 180) {
            return new WP_Error('invalid_action', 'اختر مدة من دقيقة إلى ١٨٠ دقيقة.');
        }
        return self::intervene($attempt, $operation, $minutes, (int) ($input['revision'] ?? -1));
    }

    private static function roster($type, $exam, $running_only = false)
    {
        global $wpdb;
        $students = array();
        if (!$running_only && $type === 'school' && !$exam->is_placement && $exam->section_id) {
            $enrolled = $wpdb->get_results($wpdb->prepare("SELECT DISTINCT s.student_uid, s.student_name
                FROM {$wpdb->prefix}olama_student_enrollment en JOIN {$wpdb->prefix}olama_students s ON s.id = en.student_id
                WHERE en.section_id = %d AND en.status = 'active' AND (%d = 0 OR en.academic_year_id = %d)
                ORDER BY s.student_name", $exam->section_id, $exam->academic_year_id, $exam->academic_year_id));
            if (!empty($wpdb->last_error)) return new WP_Error('read', 'تعذر تحميل قائمة الطلاب.');
            foreach ($enrolled as $student) {
                $students[$student->student_uid] = array('name' => $student->student_name, 'status' => 'absent', 'id' => 0);
            }
        }
        $school = $type === 'school' && !$exam->is_placement;
        if ($school) {
            // SIS views and plugin tables can use different MySQL collations.
            $join = '';
            $name = 'NULL';
        } else {
            $table = array('school' => 'olama_exam_placement_info', 'acceptance' => 'oee_acceptance_applicants',
                'student_acceptance' => 'oee_student_applicants')[$type];
            $join = "LEFT JOIN {$wpdb->prefix}{$table} s ON s.attempt_id = a.id";
            $name = $type === 'acceptance' ? 's.name' : 's.student_name';
        }
        // Fetch only the latest attempt and lightweight counters, never answers or snapshots.
        $open = $running_only ? ' AND submitted_at IS NULL' : '';
        $rows = $wpdb->get_results($wpdb->prepare("SELECT a.id, a.student_uid, $name AS student_name,
            a.started_at, a.submitted_at, a.last_seen_at, a.last_saved_at, a.deadline_override,
            a.monitor_revision, a.live_count, a.saved_count, a.question_count, a.save_issue
            FROM {$wpdb->prefix}olama_exam_attempts a
            JOIN (SELECT MAX(id) AS latest FROM {$wpdb->prefix}olama_exam_attempts
                WHERE exam_id = %d AND exam_type = %s AND is_preview = 0 $open GROUP BY student_uid) l ON l.latest = a.id
            $join ORDER BY a.id DESC", $exam->id, $type));
        if (!empty($wpdb->last_error)) return new WP_Error('read', 'تعذر تحميل المحاولات.');
        $now = current_time('timestamp');
        if ($running_only) {
            $rows = array_filter($rows, static function ($row) use ($exam, $now) {
                $deadline = Olama_Exam_Engine::deadline($row, $exam);
                return $deadline === null ? $now - strtotime($row->last_seen_at ?: $row->started_at) <= 90 : $deadline > $now;
            });
        }
        $extra_names = array();
        if ($school) {
            $missing = array_diff(array_column($rows, 'student_uid'), array_keys($students));
            foreach (array_chunk($missing, 250) as $uids) {
                $slots = implode(',', array_fill(0, count($uids), '%s'));
                $names = $wpdb->get_results($wpdb->prepare(
                    "SELECT student_uid, student_name FROM {$wpdb->prefix}olama_students WHERE student_uid IN ($slots)", $uids
                ));
                foreach ($names as $person) {
                    $extra_names[$person->student_uid] = $person->student_name;
                }
            }
        }
        foreach ($rows as $row) {
            $deadline = Olama_Exam_Engine::deadline($row, $exam);
            $seen = strtotime($row->last_seen_at ?: $row->started_at);
            $status = $now - $seen > 90 ? 'away' : 'online';
            if ($deadline !== null && $deadline <= $now) $status = 'expired';
            if ($row->submitted_at) $status = 'submitted';
            $students[$row->student_uid] = array(
                'id' => (int) $row->id, 'name' => $row->student_name ?: ($students[$row->student_uid]['name'] ?? $extra_names[$row->student_uid] ?? '#' . $row->id),
                'status' => $status, 'issue' => !$row->submitted_at && (bool) $row->save_issue,
                'seen' => max(0, $now - $seen),
                'saved' => $row->last_saved_at ? max(0, $now - strtotime($row->last_saved_at)) : null,
                'progress' => (int) ($row->submitted_at ? $row->saved_count : ($row->live_count ?? $row->saved_count)),
                'saved_count' => (int) $row->saved_count, 'total' => (int) $row->question_count,
                'remaining' => $deadline === null ? null : max(0, $deadline - $now),
                'revision' => (int) $row->monitor_revision,
                'action' => $deadline === null || $exam->status !== 'active' ? '' : (!$row->submitted_at ? 'extend' :
                    (self::can_reopen($type, $exam) ? 'reopen' : '')),
            );
        }
        return array('students' => array_values($students), 'time' => current_time('mysql'));
    }

    private static function can_reopen($type, $exam)
    {
        $now = current_time('mysql');
        return $type === 'school' && !$exam->is_placement && !Olama_Exam_Manager::is_direct($exam)
            && $exam->start_time <= $now && $now < $exam->end_time && !$exam->show_results;
    }

    private static function intervene($target, $operation, $minutes, $revision)
    {
        global $wpdb;
        $error = new WP_Error('conflict', 'تعذّر تنفيذ الطلب. تحقق من حالة المحاولة وحدّث القائمة.');
        $key = Olama_Exam_Engine::start_lock_key($target->exam_id, $target->student_uid);
        if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 3)', $key)) !== 1) return $error;
        $transaction = false;
        try {
            if ($wpdb->query('BEGIN') === false) return $error;
            $transaction = true;
            $exam = self::exam($target->exam_type, $target->exam_id, true);
            if (!$exam || $exam->status !== 'active' || Olama_Exam_Manager::is_direct($exam)) return $error;
            $row = $wpdb->get_row($wpdb->prepare("SELECT id, exam_type, exam_id, started_at, submitted_at, deadline_override,
                monitor_revision, grade_due, score FROM {$wpdb->prefix}olama_exam_attempts
                WHERE exam_id = %d AND exam_type = %s AND student_uid = %s AND is_preview = 0 ORDER BY id DESC LIMIT 1 FOR UPDATE",
                $target->exam_id, $target->exam_type, $target->student_uid));
            if (!$row || $row->id != $target->id || (int) $row->monitor_revision !== $revision) return $error;
            $now = current_time('timestamp');
            $deadline = Olama_Exam_Engine::deadline($row, $exam);
            $fields = array('monitor_revision' => $revision + 1);
            if ($operation === 'reopen') {
                if (!$row->submitted_at || $row->grade_due || !self::can_reopen($target->exam_type, $exam)) return $error;
                $graded = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}olama_exam_essay_grades
                    WHERE attempt_id = %d", $row->id));
                if ($graded === null || (int) $graded !== 0) return new WP_Error('graded', 'لا يمكن إعادة فتح محاولة صُححت مقالاتها.');
                $fields += array('submitted_at' => null, 'duration_seconds' => null, 'submit_type' => null, 'score' => null, 'max_score' => null,
                    'percentage' => null, 'result' => 'pending', 'save_token' => bin2hex(random_bytes(16)),
                    'live_count' => null, 'save_issue' => 0, 'last_seen_at' => null);
                $event = 'attempt_reopened';
                $old = $row->score;
                $base = $now;
            } else {
                if ($row->submitted_at) return $error;
                $event = 'time_extended';
                $old = gmdate('Y-m-d H:i:s', $deadline);
                $base = max($now, $deadline);
            }
            $fields['deadline_override'] = gmdate('Y-m-d H:i:s', $base + $minutes * 60);
            if (1 !== $wpdb->update($wpdb->prefix . 'olama_exam_attempts', $fields, array('id' => $row->id, 'monitor_revision' => $revision))
                || !Olama_Exam_Audit::record($event, $row, 0, $old, $fields['deadline_override'])
                || $wpdb->query('COMMIT') === false) return $error;
            $transaction = false;
            return array('deadline' => $fields['deadline_override']);
        } finally {
            if ($transaction) $wpdb->query('ROLLBACK');
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $key));
        }
    }
}
