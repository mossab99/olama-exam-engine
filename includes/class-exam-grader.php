<?php
/**
 * Exam Grader — Auto-grading per question type
 * Grades 6 types automatically, marks essays as pending for manual grading.
 */

if (!defined('ABSPATH')) {
    exit;
}

class Olama_Exam_Grader
{
    private static function read_snapshot($attempt)
    {
        $snapshot = json_decode($attempt->questions_snapshot_json ?? '', true);
        if (!is_array($snapshot) || !$snapshot) {
            return null;
        }
        foreach ($snapshot as $question) {
            if (!isset($question['question_id'], $question['type']) || !is_scalar($question['question_id']) || !is_string($question['type'])) {
                return null;
            }
        }
        return $snapshot;
    }

    /**
     * Grade an entire attempt
     */
    public static function grade($attempt_id)
    {
        global $wpdb;
        $attempt = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}olama_exam_attempts WHERE id = %d",
            $attempt_id
        ));

        if (!$attempt || !$attempt->submitted_at || !$attempt->grade_due) {
            return new WP_Error('not_pending', 'This attempt is not awaiting automatic grading.');
        }

        $snapshot = self::read_snapshot($attempt);
        $answers = json_decode($attempt->answers_json ?? '{}', true);
        if (!$snapshot || !is_array($answers)) {
            return new WP_Error('grading_read_failed', 'Could not read the submitted attempt.');
        }

        $total_score = 0;
        $max_score = 0;
        $has_essay = false;
        $results = array();

        foreach ($snapshot as $idx => $question) {
            $q_id = $question['question_id'];
            $type = $question['type'];
            $points = $question['points'] ?? 1;
            $correct_data = $question['correct'] ?? array();
            $student_answer = $answers[$q_id] ?? null;
            $answered = self::has_answer($student_answer);

            $max_score += $points;

            if ($type === 'essay' && $answered) {
                $has_essay = true;
                $results[] = array(
                    'question_id' => $q_id,
                    'type' => $type,
                    'status' => 'pending',
                    'score' => 0,
                    'max_score' => $points,
                    'text' => $question['question_text'],
                );
                continue;
            }

            $earned = self::grade_question($type, $student_answer, $correct_data, $points);
            $total_score += $earned;

            $results[] = array(
                'question_id' => $q_id,
                'type' => $type,
                'status' => ($answered && $earned >= $points) ? 'correct' : (($earned > 0) ? 'partial' : 'incorrect'),
                'score' => $earned,
                'max_score' => $points,
                'student_answer' => $student_answer,
                'correct_answer' => $type === 'essay' ? null : $correct_data,
                'text' => $question['question_text'],
                'explanation' => $question['explanation'] ?? null,
            );
        }

        $percentage = $max_score > 0 ? round(($total_score / $max_score) * 100, 2) : 0;

        // Determine result
        $exam = null;
        $passing = 50;
        if ($attempt->exam_type === 'acceptance') {
            if (class_exists('OEE_Acceptance_Tests')) {
                $exam = OEE_Acceptance_Tests::get($attempt->exam_id);
                if ($exam) {
                    $passing = $exam->pass_score_pct;
                }
            }
        } elseif ($attempt->exam_type === 'student_acceptance') {
            if (class_exists('OEE_Student_Tests')) {
                $exam = OEE_Student_Tests::get($attempt->exam_id);
                if ($exam) {
                    $passing = $exam->pass_score_pct;
                }
            }
        } else {
            $exam = Olama_Exam_Manager::get_exam($attempt->exam_id);
            $passing = $exam ? $exam->passing_grade : 50;
        }

        if ($has_essay) {
            $result_status = 'pending'; // Can't determine until essays are graded
        } else {
            $result_status = ($percentage >= $passing) ? 'pass' : 'fail';
        }

        // Update attempt row
        $written = Olama_Exam_Engine::update_attempt(
            array(
                'grade_due' => null,
                'score' => $total_score,
                'max_score' => $max_score,
                'percentage' => $percentage,
                'result' => $result_status,
            ),
            array('id' => $attempt_id, 'grade_due' => $attempt->grade_due)
        );
        if (1 !== $written) {
            // Submission is durable. The scheduled worker can finish grading.
            return array('attempt_id' => $attempt_id, 'show_results' => 0, 'grading_pending' => true);
        }

        $response = array(
            'attempt_id' => $attempt_id,
            'score' => $total_score,
            'max_score' => $max_score,
            'percentage' => $percentage,
            'result' => $result_status,
            'passing' => $passing,
            'has_essay' => $has_essay,
            'details' => $results,
            'show_results' => ($attempt->exam_type === 'acceptance' || $attempt->exam_type === 'student_acceptance') ? 1 : ($exam ? intval($exam->show_results) : 0),
            'show_correct_answers' => ($attempt->exam_type === 'acceptance' || $attempt->exam_type === 'student_acceptance') ? 0 : ($exam ? intval($exam->show_correct_answers) : 0),
        );


        // Security: If show_results is not explicitly 1, strip sensitive result data from the response
        // EXCEPTION: Allow previews (teacher/admin simulation) to see results regardless of settings.
        if (intval($response['show_results']) !== 1 && intval($attempt->is_preview) !== 1) {
            return array(
                'attempt_id'   => $attempt_id,
                'show_results' => 0,
                'result'       => 'submitted',
                'message'      => 'Submitted'
            );
        }

        // Ensure show_results is an explicit integer 1
        $response['show_results'] = 1;

        if ($response['show_correct_answers'] !== 1) {
            foreach ($response['details'] as $index => $detail) {
                unset($response['details'][$index]['correct_answer'], $response['details'][$index]['explanation']);
            }
        }

        return $response;
    }

    public static function has_answer($answer)
    {
        if (is_array($answer)) {
            foreach ($answer as $value) {
                if (self::has_answer($value)) {
                    return true;
                }
            }
            return false;
        }

        return is_scalar($answer) && (!is_string($answer) || trim($answer) !== '');
    }

    // Also used when grading older attempts that predate input validation.
    public static function valid_answer($type, $answer, $display = array())
    {
        if ($answer === null || $answer === '') {
            return true;
        }
        switch ($type) {
            case 'mcq':
                if (!is_int($answer) && !(is_string($answer) && preg_match('/^(0|[1-9][0-9]*)$/D', $answer))) {
                    return false;
                }
                return $answer >= 0 && (!isset($display['choices']) || isset($display['choices'][$answer]));
            case 'tf':
                return is_scalar($answer) && filter_var($answer, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) !== null;
            case 'fill_blank':
                if (is_scalar($answer)) {
                    return true;
                }
                // Multiple blanks use the same flat list as matching and ordering.
            case 'matching':
            case 'ordering':
                if (!is_array($answer)) {
                    return false;
                }
                $index = 0;
                foreach ($answer as $key => $value) {
                    if ($key !== $index++ || !is_scalar($value)) {
                        return false;
                    }
                }
                return true;
            default:
                return is_scalar($answer);
        }
    }

    /**
     * Grade a single question
     */
    public static function grade_question($type, $student_answer, $correct_data, $max_points)
    {
        if (!self::has_answer($student_answer) || !self::valid_answer($type, $student_answer)) {
            return 0;
        }

        switch ($type) {
            case 'mcq':
                return self::grade_mcq($student_answer, $correct_data, $max_points);
            case 'tf':
                return self::grade_tf($student_answer, $correct_data, $max_points);
            case 'short':
                return self::grade_short($student_answer, $correct_data, $max_points);
            case 'matching':
                return self::grade_matching($student_answer, $correct_data, $max_points);
            case 'ordering':
                return self::grade_ordering($student_answer, $correct_data, $max_points);
            case 'fill_blank':
                return self::grade_fill_blank($student_answer, $correct_data, $max_points);
            default:
                return 0;
        }
    }

    /**
     * MCQ: compare selected index vs correct index
     */
    private static function grade_mcq($answer, $correct, $points)
    {
        return isset($correct['correct']) && (string) $answer === (string) $correct['correct'] ? $points : 0;
    }

    /**
     * True/False: compare boolean values
     */
    private static function grade_tf($answer, $correct, $points)
    {
        $correct_val = $correct['correct'] ?? true;
        // Normalize to boolean
        $student_bool = filter_var($answer, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        $correct_bool = filter_var($correct_val, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        return ($student_bool === $correct_bool) ? $points : 0;
    }

    /**
     * Short Answer: case-insensitive match against accepted answers
     */
    private static function grade_short($answer, $correct, $points)
    {
        $accepted = $correct['answers'] ?? array();
        if (!is_array($accepted)) {
            $accepted = array($accepted);
        }

        $normalized_answer = mb_strtolower(trim($answer));
        foreach ($accepted as $acc) {
            if (mb_strtolower(trim($acc)) === $normalized_answer) {
                return $points;
            }
        }
        return 0;
    }

    /**
     * Matching: all pairs must be correctly matched (all-or-nothing)
     */
    private static function grade_matching($answer, $correct, $points)
    {
        $correct_pairs = $correct['pairs'] ?? array();
        if (!is_array($answer) || count($answer) !== count($correct_pairs)) {
            return 0;
        }

        $all_correct = true;
        foreach ($correct_pairs as $i => $pair) {
            $expected_right = mb_strtolower(trim($pair['right']));
            $student_right = isset($answer[$i]) ? mb_strtolower(trim($answer[$i])) : '';
            if ($expected_right !== $student_right) {
                $all_correct = false;
                break;
            }
        }

        return $all_correct ? $points : 0;
    }

    /**
     * Ordering: exact sequence match (all-or-nothing)
     */
    private static function grade_ordering($answer, $correct, $points)
    {
        $correct_order = $correct['correct_order'] ?? array();
        if (!is_array($answer) || count($answer) !== count($correct_order)) {
            return 0;
        }

        for ($i = 0; $i < count($correct_order); $i++) {
            if (mb_strtolower(trim($answer[$i])) !== mb_strtolower(trim($correct_order[$i]))) {
                return 0;
            }
        }

        return $points;
    }

    /**
     * Fill in the Blank: case-insensitive per blank
     */
    private static function grade_fill_blank($answer, $correct, $points)
    {
        $correct_answers = $correct['answers'] ?? array();
        if (!is_array($answer)) {
            // Single blank
            $answer = array($answer);
        }
        if (!is_array($correct_answers)) {
            $correct_answers = array($correct_answers);
        }

        $blank_count = count($correct_answers);
        if ($blank_count === 0)
            return 0;

        $correct_count = 0;
        foreach ($correct_answers as $i => $expected) {
            $student_val = isset($answer[$i]) ? mb_strtolower(trim($answer[$i])) : '';
            // Support multiple accepted answers per blank (pipe-separated)
            $accepted = is_array($expected) ? $expected : explode('|', $expected);
            foreach ($accepted as $acc) {
                if (mb_strtolower(trim($acc)) === $student_val) {
                    $correct_count++;
                    break;
                }
            }
        }

        // Proportional scoring for fill-in-the-blank
        return round(($correct_count / $blank_count) * $points, 2);
    }

    /**
     * Grade an essay question manually
     */
    public static function grade_essay($attempt_id, $question_id, $score, $comment)
    {
        global $wpdb;
        if ($wpdb->query('BEGIN') === false) {
            return new WP_Error('grading_start_failed', 'Could not start grading. Please retry.');
        }
        $committed = false;
        try {
            $result = self::save_essay($attempt_id, $question_id, $score, $comment);
            if (is_wp_error($result)) {
                return $result;
            }
            $committed = $wpdb->query('COMMIT') !== false;
            if (!$committed) {
                return new WP_Error('grading_commit_failed', 'Could not confirm grading. Please retry.');
            }
            return $result;
        } finally {
            if (!$committed) {
                $wpdb->query('ROLLBACK');
            }
        }
    }

    private static function save_essay($attempt_id, $question_id, $score, $comment)
    {
        // Serialize teachers editing different questions of the same attempt.
        global $wpdb;
        $attempt = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}olama_exam_attempts WHERE id = %d FOR UPDATE",
            $attempt_id
        ));
        if (!$attempt) {
            return new WP_Error('not_found', 'Attempt not found.');
        }
        $snapshot = json_decode($attempt->questions_snapshot_json, true) ?: array();
        $question = array_column($snapshot, null, 'question_id')[$question_id] ?? null;
        if (!$attempt->submitted_at || !$question || $question['type'] !== 'essay') {
            return new WP_Error('invalid_essay', 'Select an essay from a submitted attempt.');
        }
        $maximum = (float) ($question['points'] ?? 1);
        if (!is_numeric($score) || !is_finite((float) $score) || $score < 0 || $score > $maximum) {
            return new WP_Error('invalid_score', 'Enter a score between zero and the marks allocated to this essay.');
        }
        $answers = json_decode($attempt->answers_json, true) ?: array();
        if (!self::has_answer($answers[$question_id] ?? null)) {
            return new WP_Error('unanswered', 'Unanswered questions receive zero marks.');
        }

        // Insert or update essay grade
        $existing = $wpdb->get_row($wpdb->prepare(
            "SELECT id, score FROM {$wpdb->prefix}olama_exam_essay_grades
             WHERE attempt_id = %d AND question_id = %d",
            $attempt_id,
            $question_id
        ));

        $data = array(
            'attempt_id' => $attempt_id,
            'question_id' => $question_id,
            'score' => floatval($score),
            'max_score' => $maximum,
            'teacher_comment' => sanitize_textarea_field($comment),
            'graded_by' => get_current_user_id(),
            'graded_at' => current_time('mysql'),
        );

        if ($existing) {
            $written = $wpdb->update("{$wpdb->prefix}olama_exam_essay_grades", $data, array('id' => $existing->id));
        } else {
            $written = $wpdb->insert("{$wpdb->prefix}olama_exam_essay_grades", $data);
        }

        if ($written === false) {
            return new WP_Error('essay_save_failed', 'Could not save the essay grade. Please retry.');
        }

        $result = self::calculate_attempt_result($attempt, $answers);
        if (is_wp_error($result)) {
            return $result;
        }
        // Invalidate any outstanding automatic grading lease.
        $result['grade_due'] = null;
        if ($wpdb->update("{$wpdb->prefix}olama_exam_attempts", $result, array('id' => $attempt_id)) === false) {
            return new WP_Error('grading_update_failed', 'Could not update the exam result.');
        }
        unset($result['grade_due']);
        if (class_exists('Olama_Exam_Audit') && !$attempt->is_preview) {
            if (!Olama_Exam_Audit::record('essay_graded', $attempt, $question_id, $existing->score ?? null, (float) $score)) {
                return new WP_Error('audit_failed', 'Could not record the grade change. Please retry.');
            }
        }
        return $result;
    }

    /**
     * Apply the blank-answer rule to one batch of submitted school attempts.
     */
    public static function apply_unanswered_zero($last_id = 0)
    {
        global $wpdb;
        $table = "{$wpdb->prefix}olama_exam_attempts";
        $updated = 0;

        $attempts = $wpdb->get_results($wpdb->prepare(
            "SELECT a.*, e.passing_grade
             FROM {$table} a
             JOIN {$wpdb->prefix}olama_exam_exams e ON e.id = a.exam_id
             WHERE a.exam_type = 'school' AND a.is_preview = 0
               AND a.submitted_at IS NOT NULL AND a.id > %d
             ORDER BY a.id LIMIT 100",
            $last_id
        ));
        if ($wpdb->last_error) {
            return new WP_Error('grading_read_failed', 'تعذرت قراءة المحاولات. أعد المحاولة.');
        }

        foreach ($attempts as $attempt) {
            $last_id = $attempt->id;
            $answers = json_decode($attempt->answers_json ?? '', true) ?: array();
            $result = self::calculate_attempt_result($attempt, $answers, $attempt->passing_grade ?? 50);
            if (is_wp_error($result)) {
                return $result;
            }
            if ($result === null) {
                continue;
            }

            $previous_result = array(
                'score' => $attempt->score,
                'max_score' => $attempt->max_score,
                'percentage' => $attempt->percentage,
                'result' => $attempt->result,
            );
            if ($previous_result == $result && !in_array(null, $previous_result, true)) {
                continue;
            }

            // A concurrent essay grade may have already recalculated this result.
            $changed = $wpdb->update($table, $result, array('id' => $attempt->id) + $previous_result);
            if ($changed === false) {
                return new WP_Error('grading_update_failed', 'تعذر تحديث جميع النتائج. أعد المحاولة.');
            }
            $updated += $changed;
        }
        return array('updated' => $updated, 'next_id' => count($attempts) === 100 ? (int) $last_id : 0);
    }

    // Rebuild from persisted answers AND any teacher marks, without generating a student response.
    public static function recover_attempt($attempt_id, $lease)
    {
        $attempt = Olama_Exam_Engine::get_attempt($attempt_id);
        if (!$lease || is_wp_error($attempt) || !$attempt->submitted_at || $attempt->grade_due !== $lease) {
            return false;
        }
        $answers = json_decode($attempt->answers_json ?? '{}', true);
        if (!is_array($answers)) {
            return false;
        }
        $result = self::calculate_attempt_result($attempt, $answers);
        if (is_wp_error($result)) {
            return false;
        }
        $result['grade_due'] = null;
        return 1 === Olama_Exam_Engine::update_attempt($result, array('id' => $attempt_id, 'grade_due' => $lease));
    }

    /**
     * Calculate totals using saved essay grades. A supplied passing grade limits
     * recalculation to attempts with unanswered questions.
     */
    private static function calculate_attempt_result($attempt, $answers, $bulk_passing_grade = null)
    {
        global $wpdb;
        $attempt_id = $attempt->id;
        $snapshot = self::read_snapshot($attempt);
        if (!$snapshot) {
            // Historical imports without snapshots are outside the unanswered-question migration.
            if ($bulk_passing_grade !== null) {
                return null;
            }
            return new WP_Error('grading_read_failed', 'Could not read the submitted questions.');
        }

        if ($bulk_passing_grade !== null) {
            $has_unanswered = false;
            foreach ($snapshot as $question) {
                if (!self::has_answer($answers[$question['question_id']] ?? null)) {
                    $has_unanswered = true;
                    break;
                }
            }
            if (!$has_unanswered) {
                return null;
            }
        }

        $total_score = 0;
        $max_score = 0;
        $pending_essays = 0;
        $essay_scores = null;

        foreach ($snapshot as $question) {
            $q_id = $question['question_id'];
            $type = $question['type'];
            $points = $question['points'] ?? 1;
            $max_score += $points;

            $student_answer = $answers[$q_id] ?? null;
            if (!self::has_answer($student_answer)) {
                continue;
            }

            if ($type === 'essay') {
                if ($essay_scores === null) {
                    $rows = $wpdb->get_results($wpdb->prepare(
                        "SELECT question_id, score FROM {$wpdb->prefix}olama_exam_essay_grades WHERE attempt_id = %d",
                        $attempt_id
                    ));
                    if (!is_array($rows) || !empty($wpdb->last_error)) {
                        return new WP_Error('grading_read_failed', 'Could not load essay grades.');
                    }
                    $essay_scores = array_column($rows, 'score', 'question_id');
                }
                if (isset($essay_scores[$q_id])) {
                    $total_score += (float) $essay_scores[$q_id];
                } else {
                    $pending_essays++;
                }
            } else {
                $correct_data = $question['correct'] ?? array();
                $total_score += self::grade_question($type, $student_answer, $correct_data, $points);
            }
        }

        $percentage = $max_score > 0 ? round(($total_score / $max_score) * 100, 2) : 0;

        $exam = null;
        $passing = 50;
        if ($bulk_passing_grade !== null) {
            $passing = $bulk_passing_grade;
        } elseif ($attempt->exam_type === 'acceptance') {
            if (class_exists('OEE_Acceptance_Tests')) {
                $exam = OEE_Acceptance_Tests::get($attempt->exam_id);
                if ($exam) {
                    $passing = $exam->pass_score_pct;
                }
            }
        } elseif ($attempt->exam_type === 'student_acceptance') {
            if (class_exists('OEE_Student_Tests')) {
                $exam = OEE_Student_Tests::get($attempt->exam_id);
                if ($exam) {
                    $passing = $exam->pass_score_pct;
                }
            }
        } else {
            $exam = Olama_Exam_Manager::get_exam($attempt->exam_id);
            $passing = $exam ? $exam->passing_grade : 50;
        }

        $result = 'pending';
        if ($pending_essays === 0) {
            $result = ($percentage >= $passing) ? 'pass' : 'fail';
        }

        return array(
            'score' => $total_score,
            'max_score' => $max_score,
            'percentage' => $percentage,
            'result' => $result,
        );
    }
}
