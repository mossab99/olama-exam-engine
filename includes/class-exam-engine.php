<?php
/**
 * Exam Engine — Start, Autosave, Submit, Resume
 * Handles the student exam lifecycle with snapshot generation and time validation.
 */

if (!defined('ABSPATH')) {
    exit;
}

class Olama_Exam_Engine
{
    /**
     * Start an exam for a student
     * Creates a question snapshot and inserts an attempt row
     */
    public static function start_exam($exam_id, $student_uid, $is_preview = false, $is_admin_override = false, $exam_type_override = '')
    {
        global $wpdb;

        $is_acceptance = false;
        $is_student_acceptance = false;
        $exam = null;

        if ($exam_type_override === 'acceptance' && class_exists('OEE_Acceptance_Tests')) {
            $exam = OEE_Acceptance_Tests::get($exam_id);
            if ($exam) {
                $is_acceptance = true;
                $exam->duration_minutes = $exam->duration_min;
                $exam->max_attempts = 1;
            }
        } elseif ($exam_type_override === 'student_acceptance' && class_exists('OEE_Student_Tests')) {
            $exam = OEE_Student_Tests::get($exam_id);
            if ($exam) {
                $is_student_acceptance = true;
                $exam->duration_minutes = $exam->duration_min;
                $exam->max_attempts = 1;
            }
        } elseif ($exam_type_override === 'school') {
            $exam = Olama_Exam_Manager::get_exam($exam_id);
        } else {
            if (class_exists('OEE_Acceptance_Tests')) {
                $exam = OEE_Acceptance_Tests::get($exam_id);
                if ($exam) {
                    $is_acceptance = true;
                    $exam->duration_minutes = $exam->duration_min;
                    $exam->max_attempts = 1;
                }
            }
    
            if (!$exam && class_exists('OEE_Student_Tests')) {
                $exam = OEE_Student_Tests::get($exam_id);
                if ($exam) {
                    $is_student_acceptance = true;
                    $exam->duration_minutes = $exam->duration_min;
                    $exam->max_attempts = 1;
                }
            }
    
            if (!$exam && !$is_acceptance && !$is_student_acceptance) {
                $exam = Olama_Exam_Manager::get_exam($exam_id);
            }
        }

        if (!$exam) {
            return new WP_Error('not_found', 'Exam not found.');
        }

        // Check exam is active (unless preview or override)
        $is_accessible = $exam->status === 'active';
        if (!$is_accessible && !$is_preview && !$is_admin_override) {
            return new WP_Error('not_active', olama_exam_translate('This exam is not currently active.'));
        }

        // Check time window (unless preview or override)
        $now = current_time('mysql');
        if (!$is_preview && !$is_admin_override) {
            if ($is_acceptance || $is_student_acceptance) {
                if (!empty($exam->expires_at) && $now > $exam->expires_at) {
                    return new WP_Error('outside_window', olama_exam_translate('This acceptance test has expired.'));
                }
            } elseif (!Olama_Exam_Manager::is_direct($exam)) {
                if ($now < $exam->start_time || $now >= $exam->end_time) {
                    return new WP_Error('outside_window', olama_exam_translate('This exam is outside its scheduled time window.'));
                }
            }
        }

        $type = $is_acceptance ? 'acceptance' : ($is_student_acceptance ? 'student_acceptance' : 'school');
        // Serialize only starts for this student and exam. Release even on resume or error.
        $key = self::start_lock_key($exam_id, $student_uid);
        if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 3)', $key)) !== 1) {
            return new WP_Error('start_busy', 'Exam start is busy. Please retry.');
        }
        try {
            return self::create_or_resume($exam, $exam_id, $student_uid, $is_preview, $is_admin_override, $now, $type);
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $key));
        }
    }

    public static function start_lock_key($exam_id, $student_uid)
    {
        global $wpdb;
        return 'oee:' . sha1($wpdb->prefix . ':' . (int) $exam_id . ':' . strtolower(trim($student_uid)));
    }

    private static function create_or_resume($exam, $exam_id, $student_uid, $is_preview, $is_admin_override, $now, $type)
    {
        global $wpdb;
        $is_acceptance = $type === 'acceptance';
        $is_student_acceptance = $type === 'student_acceptance';
        // Check for existing unsubmitted attempt (resume instead)
        $existing = $wpdb->get_row($wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}olama_exam_attempts 
             WHERE exam_id = %d AND student_uid = %s AND exam_type = %s AND is_preview = %d AND submitted_at IS NULL
             ORDER BY started_at DESC LIMIT 1",
            $exam_id,
            $student_uid, $type, (int) $is_preview
        ));
        if (!empty($wpdb->last_error)) {
            return new WP_Error('start_failed', 'Could not check the existing attempt. Please retry.');
        }
        if ($existing) {
            return self::resume_exam($existing->id);
        }

        // Check max attempts (unless preview or override)
        $attempt_count = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}olama_exam_attempts WHERE exam_id = %d AND student_uid = %s AND exam_type = %s AND is_preview = %d",
            $exam_id,
            $student_uid, $type, (int) $is_preview
        ));
        if (null === $attempt_count) {
            return new WP_Error('start_failed', 'Could not check the attempt limit. Please retry.');
        }
        if (!$is_preview && !$is_admin_override && !Olama_Exam_Manager::is_direct($exam) && $attempt_count >= $exam->max_attempts) {
            return new WP_Error('max_attempts', olama_exam_translate('You have used all your attempts for this exam.'));
        }

        // Get questions
        if ($is_acceptance) {
            $questions = OEE_Acceptance_Tests::get_random_questions($exam->profession_id, $exam->num_questions);
        } elseif ($is_student_acceptance) {
            $subject_config = json_decode($exam->subject_config, true) ?: array();
            $grouped = OEE_Student_Tests::get_questions_by_subject($subject_config, $exam->grade_level_id);
            $questions = array();
            foreach ($grouped as $subject) {
                foreach ($subject['questions'] as $q) {
                    $questions[] = $q;
                }
            }
        } else {
            $questions = Olama_Exam_Manager::get_exam_questions($exam_id);
        }
        if (empty($questions)) {
            return new WP_Error('no_questions', olama_exam_translate('This exam has no questions.'));
        }

        // Build snapshot — randomize order, randomize MCQ choices
        $snapshot = array();
        $question_order = range(0, count($questions) - 1);
        if (!$is_student_acceptance) {
            shuffle($question_order);
        }

        $categories = array();
        if ($is_student_acceptance) {
            $ids = array_unique(array_filter(array_map('intval', array_column($questions, 'category_id'))));
            if ($ids) {
                $rows = $wpdb->get_results("SELECT id, name FROM {$wpdb->prefix}olama_exam_question_categories WHERE id IN (" . implode(',', $ids) . ")");
                $categories = array_column($rows, 'name', 'id');
            }
        }
        foreach ($question_order as $idx) {
            $q = $questions[$idx];
            $answers = json_decode($q->answers_json, true) ?: array();
            $student_data = self::prepare_student_question($q->type, $answers);

            $cat_name = $categories[$q->category_id ?? 0] ?? '';

            $snapshot[] = array(
                'question_id' => intval($q->id),
                'type' => $q->type,
                'question_text' => $q->question_text,
                'image_filename' => $q->image_filename,
                'version' => intval($q->version),
                'answers' => $student_data['display'],
                'correct' => $student_data['correct'],
                'points' => 1,
                'category_name' => $cat_name,
            );
        }

        // Insert attempt
        $wpdb->insert("{$wpdb->prefix}olama_exam_attempts", array(
            'exam_id' => $exam_id,
            'student_uid' => $student_uid,
            'question_count' => count($snapshot),
            'last_seen_at' => $now,
            'attempt_number' => $is_preview ? 0 : ($attempt_count + 1),
            'questions_snapshot_json' => json_encode($snapshot, JSON_UNESCAPED_UNICODE),
            'answers_json' => json_encode(array()),
            'result' => 'pending',
            'started_at' => $now,
            'is_preview' => $is_preview ? 1 : 0,
            'exam_type' => $is_acceptance ? 'acceptance' : ($is_student_acceptance ? 'student_acceptance' : 'school'),
        ));

        $attempt_id = $wpdb->insert_id;

        if (!$attempt_id) {
            return new WP_Error('db_error', 'Failed to create student attempt. Database error: ' . $wpdb->last_error);
        }

        if (class_exists('Olama_Exam_Audit') && !$is_preview) {
            Olama_Exam_Audit::record('started', (object) array('id' => $attempt_id, 'exam_id' => $exam_id, 'exam_type' => $type));
        }

        // Return data for frontend (WITHOUT correct answers)
        $display_questions = self::strip_correct_answers($snapshot);

        // Get student name for display
        $student_name = 'Student';
        if ($is_preview) {
            $student_name = olama_exam_translate('Preview Student');
        } else {
            // Check placement info first
            $placement = $wpdb->get_row($wpdb->prepare("SELECT student_name FROM {$wpdb->prefix}olama_exam_placement_info WHERE attempt_id = %d", $attempt_id));
            if ($placement) {
                $student_name = $placement->student_name;
            } else {
                // Check acceptance applicants
                $applicant = $wpdb->get_row($wpdb->prepare("SELECT name FROM {$wpdb->prefix}oee_acceptance_applicants WHERE attempt_id = %d", $attempt_id));
                if ($applicant) {
                    $student_name = $applicant->name;
                } else {
                    // Check student applicants
                    $student_applicant = $wpdb->get_row($wpdb->prepare("SELECT student_name FROM {$wpdb->prefix}oee_student_applicants WHERE attempt_id = %d", $attempt_id));
                    if ($student_applicant) {
                        $student_name = $student_applicant->student_name;
                    } else {
                        // Check SIS students
                        $sis_student = $wpdb->get_row($wpdb->prepare("SELECT student_name FROM {$wpdb->prefix}olama_students WHERE student_uid = %s", $student_uid));
                        if ($sis_student) {
                            $student_name = $sis_student->student_name;
                        }
                    }
                }
            }
        }

        return array(
            'attempt_id' => $attempt_id,
            'exam_title' => $exam->title,
            'student_name' => $student_name,
            'duration_minutes' => intval($exam->duration_minutes),
            'timer_mode' => Olama_Exam_Manager::is_direct($exam) ? 'elapsed' : 'countdown',
            'monitor_revision' => 0,
            'elapsed_seconds' => 0,
            'started_at' => $now,
            'questions' => $display_questions,
            'answers' => new stdClass(),
            'total_questions' => count($display_questions),
        );
    }

    public static function elapsed_seconds($start, $end)
    {
        if (!$start || !$end) {
            return null;
        }
        $from = strtotime($start);
        $to = strtotime($end);
        return $from === false || $to === false || $to < $from ? null : $to - $from;
    }

    public static function format_duration($attempt)
    {
        // Older attempts only stored the two site-local timestamps.
        $seconds = $attempt->duration_seconds ?? self::elapsed_seconds($attempt->started_at ?? null, $attempt->submitted_at ?? null);
        return $seconds === null ? '' : sprintf('%02d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds, 60) % 60, $seconds % 60);
    }

    // Retry single, conditional writes only. Never replay an entire submission.
    public static function update_attempt($fields, $where)
    {
        global $wpdb;
        for ($try = 0; ; $try++) {
            $result = $wpdb->update("{$wpdb->prefix}olama_exam_attempts", $fields, $where);
            if ($result !== false || $try >= 2 || !preg_match('/deadlock|lock wait timeout/i', $wpdb->last_error)) {
                return $result;
            }
            usleep(random_int(10000, 40000) * ($try + 1));
        }
    }

    private static function attempt_exam($attempt)
    {
        $exam = null;
        if ($attempt->exam_type === 'acceptance') {
            if (class_exists('OEE_Acceptance_Tests')) {
                $exam = OEE_Acceptance_Tests::get($attempt->exam_id);
                if ($exam) {
                    $exam->duration_minutes = $exam->duration_min;
                }
            }
        } elseif ($attempt->exam_type === 'student_acceptance') {
            if (class_exists('OEE_Student_Tests')) {
                $exam = OEE_Student_Tests::get($attempt->exam_id);
                if ($exam) {
                    $exam->duration_minutes = $exam->duration_min;
                }
            }
        } else {
            $exam = Olama_Exam_Manager::get_exam($attempt->exam_id);
        }
        return $exam;
    }

    public static function deadline($attempt, $exam)
    {
        if (Olama_Exam_Manager::is_direct($exam)) {
            return null;
        }
        return !empty($attempt->deadline_override) ? strtotime($attempt->deadline_override)
            : strtotime($attempt->started_at) + (int) $exam->duration_minutes * 60;
    }

    private static function timer_extension($attempt, $revision)
    {
        if ($revision === null || !$attempt || $attempt->submitted_at || !$attempt->deadline_override
            || (int) $revision === (int) $attempt->monitor_revision) {
            return null;
        }
        $remaining = strtotime($attempt->deadline_override) - current_time('timestamp');
        return $remaining > 0 ? array('time_extended' => true, 'remaining_seconds' => $remaining,
            'monitor_revision' => (int) $attempt->monitor_revision) : null;
    }

    private static function expired($attempt, $exam)
    {
        // Preserve the 30-second transport grace period for timed exams.
        $deadline = self::deadline($attempt, $exam);
        return $deadline !== null && current_time('timestamp') > $deadline + 30;
    }

    private static function valid_answers($attempt, $json, &$progress)
    {
        $answers = is_string($json) ? json_decode($json, true) : null;
        if (!is_array($answers)) {
            return false;
        }
        $snapshot = json_decode($attempt->questions_snapshot_json, true);
        if (!is_array($snapshot)) {
            return false;
        }
        $progress = array('question_count' => count($snapshot), 'saved_count' => 0, 'live_count' => null,
            'last_saved_at' => current_time('mysql'), 'last_seen_at' => current_time('mysql'), 'save_issue' => 0);
        unset($answers['__flags']);
        foreach ($snapshot as $question) {
            $id = $question['question_id'];
            if (!Olama_Exam_Grader::valid_answer($question['type'], $answers[$id] ?? null, $question['answers'] ?? array())) {
                return false;
            }
            if (Olama_Exam_Grader::has_answer($answers[$id] ?? null)) {
                $progress['saved_count']++;
            }
            unset($answers[$id]);
        }
        return !$answers;
    }

    public static function autosave($attempt_id, $answers_json, $base = '', $token = '')
    {
        global $wpdb;
        $attempt = self::get_attempt($attempt_id);
        if (is_wp_error($attempt)) {
            return $attempt;
        }
        $exam = self::attempt_exam($attempt);
        if (!$exam) {
            return new WP_Error('not_found', 'Exam not found.');
        }
        if (self::expired($attempt, $exam)) {
            return new WP_Error('time_expired', 'Time has expired. Only previously saved answers will count.');
        }
        if (!self::valid_answers($attempt, $answers_json, $progress)) {
            return new WP_Error('invalid_answers', 'Invalid answer format.');
        }
        if (($token !== '' || $base !== '') && (!preg_match('/^[a-f0-9]{32}$/D', $token) || $token === $base)) {
            return new WP_Error('invalid_token', 'Invalid save token.');
        }
        $written = self::update_attempt(
            array('answers_json' => $answers_json, 'save_token' => $token) + $progress,
            array('id' => $attempt_id, 'submitted_at' => null, 'save_token' => $base)
        );
        if (false === $written) {
            return new WP_Error('save_failed', 'Answer save failed. Please retry.');
        }
        if (0 === $written) {
            // A lost response can cause an identical retry. Never acknowledge a different snapshot.
            $row = $wpdb->get_row($wpdb->prepare(
                "SELECT submitted_at, save_token, answers_json FROM {$wpdb->prefix}olama_exam_attempts WHERE id = %d", $attempt_id
            ));
            if (!$row || $row->submitted_at || $row->save_token !== $token || $row->answers_json !== $answers_json) {
                return new WP_Error('save_conflict', 'This attempt changed elsewhere. Check the other tab before reloading.');
            }
        }
        return array('saved' => true);
    }

    public static function recover_grades()
    {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT id, exam_id, exam_type, is_preview, grade_due FROM {$wpdb->prefix}olama_exam_attempts WHERE grade_due <= %s AND submitted_at IS NOT NULL ORDER BY grade_due, id LIMIT 10",
            current_time('mysql')
        ));
        foreach ($rows as $row) {
            // Lease the retry so concurrent cron workers cannot both claim it.
            $next = gmdate('Y-m-d H:i:s', current_time('timestamp') + 300);
            if (1 === self::update_attempt(array('grade_due' => $next), array('id' => $row->id, 'grade_due' => $row->grade_due))) {
                try {
                    $done = Olama_Exam_Grader::recover_attempt($row->id, $next);
                } catch (Throwable $error) {
                    // The lease expires automatically. Continue with the rest of this batch.
                    $done = false;
                }
                if (class_exists('Olama_Exam_Audit') && !$row->is_preview) {
                    Olama_Exam_Audit::record($done ? 'grade_recovered' : 'recovery_deferred', $row);
                }
            }
        }
    }

    /**
     * Submit an attempt — validate time, grade, and return results
     */
    public static function submit($attempt_id, $final_answers = null, $base = '', $pending = '', $timer_revision = null)
    {
        global $wpdb;
        $attempt = $wpdb->get_row($wpdb->prepare(
            "SELECT id, exam_id, exam_type, is_preview, started_at, submitted_at, submit_type, save_token, questions_snapshot_json, monitor_revision, deadline_override FROM {$wpdb->prefix}olama_exam_attempts WHERE id = %d",
            $attempt_id
        ));
        if (!$attempt) {
            return new WP_Error('not_found', 'Attempt not found.');
        }

        if ($attempt->submitted_at && is_string($final_answers)) {
            $stored = $wpdb->get_var($wpdb->prepare(
                "SELECT answers_json FROM {$wpdb->prefix}olama_exam_attempts WHERE id = %d", $attempt_id
            ));
            if ($stored === $final_answers || $attempt->submit_type === 'auto_timeout') {
                return array('attempt_id' => $attempt_id, 'show_results' => 0, 'already_received' => true);
            }
        }
        if ($attempt->submitted_at) {
            return new WP_Error('already_submitted', olama_exam_translate('This attempt has already been submitted.'));
        }

        $exam = self::attempt_exam($attempt);
        if (!$exam) {
            return new WP_Error('not_found', 'Exam not found.');
        }
        // A supervisor may extend time between the last heartbeat and the timer firing.
        $extension = self::timer_extension($attempt, $timer_revision);
        if ($extension) {
            return $extension;
        }
        $expired = self::expired($attempt, $exam);
        $submit_type = $expired ? 'auto_timeout' : 'manual';
        if ($expired) {
            // Close against the last server version, regardless of the client's final payload.
            $final_answers = null;
            $pending = '';
        }

        // Commit the final snapshot and close the attempt in one conditional write.
        $fields = array('submitted_at' => current_time('mysql'), 'submit_type' => $submit_type);
        $fields['duration_seconds'] = self::elapsed_seconds($attempt->started_at, $fields['submitted_at']);
        if (null !== $final_answers) {
            if (!self::valid_answers($attempt, $final_answers, $progress)) {
                return new WP_Error('invalid_answers', 'Invalid final answer format.');
            }
            $fields['answers_json'] = $final_answers;
            $fields += $progress;
        }
        $fields['grade_due'] = gmdate('Y-m-d H:i:s', current_time('timestamp') + 120);
        // A final snapshot may overtake this tab's own in-flight save.
        $tokens = null === $final_answers ? array($attempt->save_token) : array($base);
        if ($pending !== '') {
            $tokens[] = $pending;
        }
        foreach (array_unique($tokens) as $token) {
            $written = self::update_attempt($fields, array('id' => $attempt_id, 'submitted_at' => null, 'save_token' => $token, 'monitor_revision' => $attempt->monitor_revision));
            if (0 !== $written) {
                break;
            }
        }
        if (1 !== $written) {
            if (0 === $written && null !== $final_answers) {
                $saved = $wpdb->get_row($wpdb->prepare(
                    "SELECT answers_json, submitted_at, monitor_revision, deadline_override FROM {$wpdb->prefix}olama_exam_attempts WHERE id = %d", $attempt_id
                ));
                // An extension can also win the race after our first read and before the write.
                $extension = self::timer_extension($saved, $timer_revision);
                if ($extension) {
                    return $extension;
                }
                if ($saved && $saved->submitted_at && $saved->answers_json === $final_answers) {
                    return array('attempt_id' => $attempt_id, 'show_results' => 0, 'already_received' => true);
                }
            }
            return new WP_Error('submit_failed', 'Submission could not be confirmed. Check the attempt status and other tabs.');
        }

        if (class_exists('Olama_Exam_Audit') && !$attempt->is_preview) {
            Olama_Exam_Audit::record($expired ? 'timed_out' : 'submitted', $attempt);
        }
        // The submission is already durable. Return a receipt even if grading throws.
        try {
            $results = Olama_Exam_Grader::grade($attempt_id);
        } catch (Throwable $error) {
            $results = new WP_Error('grading_interrupted', 'Grading interrupted.');
        }

        if (is_wp_error($results) || !empty($results['grading_pending'])) {
            if (class_exists('Olama_Exam_Audit') && !$attempt->is_preview) {
                Olama_Exam_Audit::record('grading_deferred', $attempt);
            }
            return array('attempt_id' => $attempt_id, 'show_results' => 0, 'grading_pending' => true);
        }
        return $results;
    }

    /**
     * Resume an existing unsubmitted attempt
     */
    public static function resume_exam($attempt_id)
    {
        global $wpdb;
        $attempt = self::get_attempt($attempt_id);
        if (is_wp_error($attempt))
            return $attempt;

        if ($attempt->submitted_at) {
            return new WP_Error('already_submitted', 'This attempt has already been submitted.');
        }

        $exam = self::attempt_exam($attempt);

        // Existing attempts may finish after closing; unpublished exams stay private.
        if (!$exam) {
            return new WP_Error('not_found', 'Exam not found.');
        }
        if ($attempt->exam_type === 'school' && empty($attempt->is_preview) &&
            !in_array($exam->status, array('active', 'closed'), true)) {
            return new WP_Error('not_active', olama_exam_translate('This exam is not currently active.'));
        }

        // Check if time has expired
        $started = strtotime($attempt->started_at);
        $now = current_time('timestamp');
        $elapsed = $now - $started;
        if (self::expired($attempt, $exam)) {
            // Auto-submit expired attempt
            return self::submit($attempt_id);
        }

        $snapshot = json_decode($attempt->questions_snapshot_json, true) ?: array();
        $answers = json_decode($attempt->answers_json, true) ?: array();
        $display_questions = self::strip_correct_answers($snapshot);

        $remaining_seconds = max(0, self::deadline($attempt, $exam) - $now);

        // Get student name for display
        $student_name = 'Student';
        $placement = $wpdb->get_row($wpdb->prepare("SELECT student_name FROM {$wpdb->prefix}olama_exam_placement_info WHERE attempt_id = %d", $attempt_id));
        if ($placement) {
            $student_name = $placement->student_name;
        } else {
            $applicant = $wpdb->get_row($wpdb->prepare("SELECT name FROM {$wpdb->prefix}oee_acceptance_applicants WHERE attempt_id = %d", $attempt_id));
            if ($applicant) {
                $student_name = $applicant->name;
            } else {
                $student_applicant = $wpdb->get_row($wpdb->prepare("SELECT student_name FROM {$wpdb->prefix}oee_student_applicants WHERE attempt_id = %d", $attempt_id));
                if ($student_applicant) {
                    $student_name = $student_applicant->student_name;
                } else {
                    $sis_student = $wpdb->get_row($wpdb->prepare("SELECT student_name FROM {$wpdb->prefix}olama_students WHERE student_uid = %s", $attempt->student_uid));
                    if ($sis_student) {
                        $student_name = $sis_student->student_name;
                    }
                }
            }
        }

        return array(
            'attempt_id' => intval($attempt_id),
            'exam_title' => $exam->title,
            'student_name' => $student_name,
            'duration_minutes' => intval($exam->duration_minutes),
            'started_at' => $attempt->started_at,
            'remaining_seconds' => $remaining_seconds,
            'monitor_revision' => (int) $attempt->monitor_revision,
            'timer_mode' => Olama_Exam_Manager::is_direct($exam) ? 'elapsed' : 'countdown',
            'elapsed_seconds' => max(0, $elapsed),
            'questions' => $display_questions,
            'save_token' => $attempt->save_token,
            'answers' => $answers,
            'total_questions' => count($display_questions),
            'resumed' => true,
        );
    }

    /**
     * Get and validate an attempt belongs to current user
     */
    public static function get_attempt($attempt_id, $student_uid = '')
    {
        global $wpdb;
        $attempt = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}olama_exam_attempts WHERE id = %d",
            $attempt_id
        ));

        if (!$attempt) {
            return new WP_Error('not_found', 'Attempt not found.');
        }

        if ($student_uid && $attempt->student_uid !== $student_uid && !Olama_Exam_Ajax::can_manage_exams()) {
            return new WP_Error('not_owner', 'This attempt does not belong to you.');
        }

        return $attempt;
    }

    /**
     * Prepare question data for student display: randomize choices, separate correct from display
     */
    private static function prepare_student_question($type, $answers)
    {
        $display = $answers;
        $correct = array();

        switch ($type) {
            case 'mcq':
                $correct['correct'] = $answers['correct'] ?? 0;
                // Shuffle choices
                if (!empty($answers['choices'])) {
                    $indexed = array();
                    foreach ($answers['choices'] as $i => $choice) {
                        $indexed[] = array('original_index' => $i, 'text' => $choice);
                    }
                    shuffle($indexed);
                    $display['choices'] = array_column($indexed, 'text');
                    // Map correct answer to new index
                    $correct['correct_text'] = $answers['choices'][$answers['correct']] ?? '';
                    foreach ($indexed as $newIdx => $item) {
                        if ($item['original_index'] == $answers['correct']) {
                            $correct['correct'] = $newIdx;
                            break;
                        }
                    }
                }
                unset($display['correct']);
                break;

            case 'tf':
                $correct['correct'] = $answers['correct'] ?? true;
                unset($display['correct']);
                break;

            case 'short':
                $correct['answers'] = $answers['answers'] ?? array();
                unset($display['answers']);
                break;

            case 'matching':
                if (!empty($answers['pairs'])) {
                    $correct['pairs'] = $answers['pairs'];
                    $rights = array_column($answers['pairs'], 'right');
                    shuffle($rights);
                    $display['lefts'] = array_column($answers['pairs'], 'left');
                    $display['rights'] = $rights;
                    unset($display['pairs']);
                }
                break;

            case 'ordering':
                if (!empty($answers['items'])) {
                    $correct['correct_order'] = $answers['items'];
                    $shuffled = $answers['items'];
                    shuffle($shuffled);
                    $display['items'] = $shuffled;
                    unset($display['correct_order']);
                }
                break;

            case 'fill_blank':
                $correct['answers'] = $answers['answers'] ?? array();
                unset($display['answers']);
                break;

            case 'essay':
                // No correct answer
                break;
        }

        return array('display' => $display, 'correct' => $correct);
    }

    /**
     * Strip correct answers from snapshot for frontend display
     */
    private static function strip_correct_answers($snapshot)
    {
        $result = array();
        foreach ($snapshot as $q) {
            $display = $q;
            unset($display['correct'], $display['explanation']);
            $result[] = $display;
        }
        return $result;
    }
}
