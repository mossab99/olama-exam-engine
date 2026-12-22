<?php
/**
 * Exam Engine AJAX Handlers
 */

if (!defined('ABSPATH')) {
    exit;
}

class Olama_Exam_Ajax
{
    /**
     * Register all AJAX actions
     */
    public static function init()
    {
        $actions = array(
            // ── Question Management (Phase 2) ──
            'olama_exam_save_question',
            'olama_exam_delete_question',
            'olama_exam_bulk_delete_questions',
            'olama_exam_duplicate_question',
            'olama_exam_upload_question_image',
            'olama_exam_get_questions',

            // ── Import (Phase 2) ──
            'olama_exam_import_gift',
            'olama_exam_import_csv',
            'olama_exam_import_json',
            'olama_exam_import_tex',
            'olama_exam_download_csv_template',

            // ── Question Categories ──
            'olama_exam_save_category',
            'olama_exam_delete_category',
            'olama_exam_get_categories',
            'olama_exam_get_subjects_by_grade',
            'olama_exam_get_sections_by_grade',
            'olama_exam_get_units_by_subject',
            'olama_exam_get_lessons_by_unit',
            'olama_exam_get_exam_schedule_info',

            // ── Exam Management (Phase 3) ──
            'olama_exam_save_exam',
            'olama_exam_direct_bulk',
            'olama_exam_update_exam_title',
            'olama_exam_publish_results',
            'olama_exam_hide_results',
            'olama_exam_delete_exam',
            'olama_exam_update_status',
            'olama_exam_preview',
            'olama_exam_get_exams',
            'olama_exam_replicate_exam',

            // ── Student Exam Engine (Phase 4) ──
            'olama_exam_start',
            'olama_exam_monitor',
            'olama_exam_heartbeat',
            'olama_exam_autosave',
            'olama_exam_submit',
            'olama_exam_resume',
            'olama_exam_grade_essay',

            // ── Image Streaming ──
            'olama_exam_stream_image',

            // ── Reporting (Phase 5) ──
            'olama_exam_get_question_stats',
            'olama_exam_apply_unanswered_zero',
            'olama_exam_delete_attempt',
            'olama_exam_retake_attempt',
        );

        foreach ($actions as $action) {
            $method = str_replace('olama_exam_', 'handle_', $action);
            if (method_exists(__CLASS__, $method)) {
                add_action("wp_ajax_{$action}", array(__CLASS__, $method));

                $nopriv_actions = array(
                    'olama_exam_start',
                    'olama_exam_heartbeat',
                    'olama_exam_autosave',
                    'olama_exam_submit',
                    'olama_exam_resume',
                    'olama_exam_stream_image',
                );
                if (in_array($action, $nopriv_actions)) {
                    add_action("wp_ajax_nopriv_{$action}", array(__CLASS__, $method));
                }
            } else {
                olama_exam_log("Olama Exam [AJAX]: Method $method does not exist for action $action");
            }
        }
        add_action('wp_ajax_nopriv_olama_exam_start_placement', array(__CLASS__, 'handle_start_placement'));
    }

    /**
     * Helper to check if an exam is a placement test
     */
    private static function is_placement_exam($exam_id) {
        global $wpdb;
        return (bool) $wpdb->get_var($wpdb->prepare("SELECT is_placement FROM {$wpdb->prefix}olama_exam_exams WHERE id = %d", $exam_id));
    }

    /**
     * Verify nonce and user permissions
     */
    private static function verify_request($capabilities = 'manage_options', $allow_placement = false)
    {
        if (!check_ajax_referer('olama_exam_nonce', 'nonce', false)) {
            wp_send_json_error(array('message' => 'Security check failed.'), 403);
        }

        if (!is_user_logged_in()) {
            if ($allow_placement && isset($_POST['exam_id'])) {
                if (self::is_placement_exam(intval($_POST['exam_id']))) {
                    return; // Allow
                }
            }
            if ($allow_placement && isset($_POST['attempt_id'])) {
                global $wpdb;
                $exam_id = $wpdb->get_var($wpdb->prepare("SELECT exam_id FROM {$wpdb->prefix}olama_exam_attempts WHERE id = %d", intval($_POST['attempt_id'])));
                if ($exam_id && self::is_placement_exam($exam_id)) {
                    return; // Allow
                }
            }

            // Stage 2 — Acceptance bypass on START
            if (isset($_POST['exam_id'])) {
                global $wpdb;
                $test_exists = $wpdb->get_var($wpdb->prepare(
                    "SELECT id FROM {$wpdb->prefix}oee_acceptance_tests WHERE id = %d LIMIT 1",
                    intval($_POST['exam_id'])
                ));
                if ($test_exists) {
                    return; // Allow
                }
            }

            // Stage 3 — Acceptance bypass on AUTOSAVE / SUBMIT
            if (isset($_POST['attempt_id'])) {
                global $wpdb;
                $exam_type = $wpdb->get_var($wpdb->prepare(
                    "SELECT exam_type FROM {$wpdb->prefix}olama_exam_attempts WHERE id = %d LIMIT 1",
                    intval($_POST['attempt_id'])
                ));
                if ($exam_type === 'acceptance') {
                    return; // Allow
                }
            }

            // Stage 4 — Student acceptance bypass on START
            if (isset($_POST['exam_id'])) {
                global $wpdb;
                $student_test_exists = $wpdb->get_var($wpdb->prepare(
                    "SELECT id FROM {$wpdb->prefix}oee_student_tests WHERE id = %d LIMIT 1",
                    intval($_POST['exam_id'])
                ));
                if ($student_test_exists) {
                    return; // Allow
                }
            }

            // Stage 5 — Student acceptance bypass on AUTOSAVE / SUBMIT
            if (isset($_POST['attempt_id'])) {
                global $wpdb;
                $exam_type = $wpdb->get_var($wpdb->prepare(
                    "SELECT exam_type FROM {$wpdb->prefix}olama_exam_attempts WHERE id = %d LIMIT 1",
                    intval($_POST['attempt_id'])
                ));
                if ($exam_type === 'student_acceptance') {
                    return; // Allow
                }
            }

            wp_send_json_error(array('message' => 'You must be logged in.'), 401);
        }

        if ($capabilities && !self::can_perform($capabilities)) {
            wp_send_json_error(array('message' => 'Insufficient permissions.'), 403);
        }
    }

    public static function can_perform($capabilities)
    {
        if (self::can_supervise_exams()) {
            return true;
        }

        foreach ((array) $capabilities as $cap) {
            $allowed = class_exists('Olama_School_Permissions') && strpos($cap, 'olama_') === 0
                ? Olama_School_Permissions::can($cap)
                : current_user_can($cap);
            if ($allowed) {
                return true;
            }
        }
        return false;
    }

    /**
     * Helper to check if user has supervisor/admin access
     */
    public static function can_supervise_exams()
    {
        if (class_exists('Olama_School_Permissions')) {
            // ONLY administrators and explicit supervisors should bypass all restrictions.
            // olama_access_academic_mgmt is often given to teachers and should NOT bypass exam restrictions.
            return Olama_School_Permissions::can('olama_access_supervision') || 
                   current_user_can('administrator');
        }
        return current_user_can('manage_options');
    }

    /**
     * Helper to check if the current user is an admin or teacher managing exams
     */
    public static function can_manage_exams()
    {
        if (class_exists('Olama_School_Permissions')) {
            return Olama_School_Permissions::can('olama_create_exams') || 
                   Olama_School_Permissions::can('olama_manage_question_bank') ||
                   Olama_School_Permissions::can('olama_access_exams_mgmt') ||
                   self::can_supervise_exams();
        }
        return current_user_can('manage_options');
    }

    /**
     * Enforce ownership of a school student UID for the current principal.
     */
    private static function abort_if_no_student_access($student_uid)
    {
        if (self::can_manage_exams()) {
            return;
        }

        if (!Olama_Exam_Identity::can_access_student($student_uid)) {
            wp_send_json_error(array(
                'message' => olama_exam_translate('Permission denied. Student does not belong to your family.'),
                'code' => 'STUDENT_ACCESS_DENIED',
            ), 403);
        }
    }

    /**
     * Bind an attempt ID to its stored student before allowing a mutation.
     * Public placement/acceptance flows use their generated student UID as a
     * bearer value; authenticated school flows additionally require ownership.
     */
    private static function abort_if_no_attempt_access($attempt, $posted_student_uid = '', $allow_public = false, $allow_preview = false)
    {
        if (!$attempt) {
            wp_send_json_error(array('message' => 'Attempt not found.'), 404);
        }

        // Authorized previews intentionally have no student UID. Check the
        // preview context before applying the student-bound attempt rules.
        if ($allow_preview && !empty($attempt->is_preview) &&
            (self::can_manage_exams() || self::can_teacher_access_exam((int) $attempt->exam_id))) {
            return;
        }

        if (empty($attempt->student_uid)) {
            wp_send_json_error(array('message' => 'Attempt not found.'), 404);
        }

        if (self::can_manage_exams()) {
            return;
        }

        $stored_student_uid = (string) $attempt->student_uid;
        $posted_student_uid = sanitize_text_field((string) $posted_student_uid);
        if ($posted_student_uid !== '' && !hash_equals($stored_student_uid, $posted_student_uid)) {
            wp_send_json_error(array(
                'message' => olama_exam_translate('Permission denied. Attempt does not belong to this student.'),
                'code' => 'ATTEMPT_STUDENT_MISMATCH',
            ), 403);
        }

        $exam_type = (string) ($attempt->exam_type ?? '');
        $is_public_type = in_array($exam_type, array('acceptance', 'student_acceptance'), true);
        if (!$is_public_type && !empty($attempt->exam_id)) {
            $is_public_type = self::is_placement_exam((int) $attempt->exam_id);
        }

        if ($allow_public && $is_public_type) {
            if ($posted_student_uid === '') {
                wp_send_json_error(array('message' => 'Student ID is required.'), 403);
            }
            return;
        }

        self::abort_if_no_student_access($stored_student_uid);
    }

    /**
     * Check if the current teacher is allowed to access a specific exam.
     *
     * Supervisors and admins always pass.
     * For teachers: the exam's (subject_id + section_id) combination must exist
     * in their olama_teacher_assignments row for the active academic year.
     * If the exam has no section (e.g. placement test), only the subject is checked.
     *
     * @param int|object $exam  Exam ID or exam object.
     * @return bool  True = access allowed, false = denied.
     */
    public static function can_teacher_access_exam($exam)
    {
        // Supervisors & admins always have full access
        if (self::can_supervise_exams()) {
            return true;
        }

        // Load exam if only ID given
        if (is_numeric($exam)) {
            $exam = Olama_Exam_Manager::get_exam(intval($exam));
        }

        if (!$exam) {
            return false; // Exam doesn't exist — deny
        }

        // If the Olama School plugin with teacher assignments is not available,
        // fall back to allowing any logged-in exam manager.
        if (!class_exists('Olama_School_Teacher')) {
            return self::can_manage_exams();
        }

        $teacher_id = get_current_user_id();

        // Get active academic year
        $active_year = class_exists('Olama_School_Academic') ? Olama_School_Academic::get_active_year() : null;
        $academic_year_id = $active_year ? intval($active_year->id) : 0;

        global $wpdb;

        $subject_id = intval($exam->subject_id ?? 0);
        $section_id = intval($exam->section_id ?? 0);

        if ($subject_id <= 0) {
            // No subject set — allow (edge-case / placement test without subject)
            // error_log("Olama Exam [Access Check]: ALLOWED - No subject ID on exam.");
            return true;
        }

        if ($section_id > 0) {
            // Strict check: teacher must be assigned to THIS subject in THIS section
            $exists = $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM {$wpdb->prefix}olama_teacher_assignments
                 WHERE teacher_id = %d
                   AND subject_id = %d
                   AND section_id = %d
                   AND academic_year_id = %d
                 LIMIT 1",
                $teacher_id,
                $subject_id,
                $section_id,
                $academic_year_id
            ));
        } else {
            // No section (e.g. placement test) — check subject only
            $exists = $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM {$wpdb->prefix}olama_teacher_assignments
                 WHERE teacher_id = %d
                   AND subject_id = %d
                   AND academic_year_id = %d
                 LIMIT 1",
                $teacher_id,
                $subject_id,
                $academic_year_id
            ));
        }

        $allowed = !empty($exists);
        
        return $allowed;
    }

    /**
     * Deny access with a JSON error if the current teacher is not allowed to touch this exam.
     * Call this after verifying the user has basic exam management permissions.
     *
     * @param int|object $exam  Exam ID or exam object.
     */
    private static function abort_if_no_exam_access($exam)
    {
        if (!self::can_teacher_access_exam($exam)) {
            wp_send_json_error(array(
                'message' => olama_exam_translate('Access denied. You are not assigned to this subject or section.'),
                'code'    => 'EXAM_ACCESS_DENIED',
            ), 403);
        }
    }

    // ── Category Handlers ──────────────────────────────────────

    public static function handle_get_categories()
    {
        self::verify_request(array('olama_manage_question_bank', 'olama_create_exams'));

        global $wpdb;
        $table = "{$wpdb->prefix}olama_exam_question_categories";
        $categories = $wpdb->get_results("SELECT c.*, s.subject_name 
            FROM $table c
            LEFT JOIN {$wpdb->prefix}olama_subjects s ON c.subject_id = s.id
            ORDER BY c.name ASC");

        wp_send_json_success($categories);
    }

    public static function handle_save_category()
    {
        self::verify_request('olama_manage_question_bank');

        global $wpdb;
        $table = "{$wpdb->prefix}olama_exam_question_categories";

        $id = intval($_POST['id'] ?? 0);
        $data = array(
            'name' => sanitize_text_field($_POST['name'] ?? ''),
            'subject_id' => intval($_POST['subject_id'] ?? 0),
            'language' => sanitize_text_field($_POST['language'] ?? 'ar'),
        );

        if (empty($data['name'])) {
            wp_send_json_error(array('message' => 'Category name is required.'));
        }

        if ($id > 0) {
            $wpdb->update($table, $data, array('id' => $id));
            wp_send_json_success(array('id' => $id, 'message' => olama_exam_translate('Category updated.')));
        } else {
            $wpdb->insert($table, $data);
            wp_send_json_success(array('id' => $wpdb->insert_id, 'message' => olama_exam_translate('Category created.')));
        }
    }

    public static function handle_delete_category()
    {
        self::verify_request('olama_manage_question_bank');

        global $wpdb;
        $id = intval($_POST['id'] ?? 0);
        if ($id <= 0) {
            wp_send_json_error(array('message' => 'Invalid category ID.'));
        }

        // Check if category has questions
        $count = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}olama_exam_questions WHERE category_id = %d",
            $id
        ));

        if ($count > 0) {
            wp_send_json_error(array(
                'message' => sprintf(
                    olama_exam_translate('Cannot delete: this category has %d question(s).'),
                    $count
                )
            ));
        }

        $wpdb->delete("{$wpdb->prefix}olama_exam_question_categories", array('id' => $id));
        wp_send_json_success(array('message' => olama_exam_translate('Category deleted.')));
    }

    // ── Image Streaming ────────────────────────────────────────

    public static function handle_get_subjects_by_grade()
    {
        self::verify_request(array('olama_manage_question_bank', 'olama_create_exams', 'olama_view_exam_results', 'olama_grade_exams', 'olama_access_exams_mgmt', 'olama_access_supervision'));
        

        global $wpdb;
        $grade_id = intval($_POST['grade_id'] ?? 0);
        if ($grade_id <= 0) {
            wp_send_json_success(array());
        }

        $question_bank = !empty($_POST['question_bank']);
        if (class_exists('Olama_School_Subject')) {
            // Use Academic Management's current-year Oracle subjects and stable School IDs.
            $subjects = $question_bank
                ? Olama_School_Subject::get_for_student_gateway($grade_id)
                : Olama_School_Subject::get_by_grade($grade_id, true);
            $subjects = array_values(array_map(static function ($subject) {
                return (object) array('id' => $subject->id, 'subject_name' => $subject->subject_name);
            }, $subjects));
        } else {
            $visibility_sql = $question_bank ? ' AND appear_in_student_gateway = 1' : '';
            $subjects = $wpdb->get_results($wpdb->prepare(
                "SELECT id, subject_name FROM {$wpdb->prefix}olama_subjects WHERE grade_id = %d AND is_active = 1{$visibility_sql} ORDER BY subject_name ASC",
                $grade_id
            ));
        }

        wp_send_json_success($subjects);
    }

    public static function handle_get_sections_by_grade()
    {
        self::verify_request(array('olama_manage_question_bank', 'olama_create_exams', 'olama_view_exam_results', 'olama_grade_exams', 'olama_access_exams_mgmt', 'olama_access_supervision'));
        

        global $wpdb;
        $grade_id = intval($_POST['grade_id'] ?? 0);
        if ($grade_id <= 0) {
            wp_send_json_success(array());
        }

        // olama_sections has no is_active column; filter by grade + active academic year
        $active_year = Olama_School_Academic::get_active_year();
        $year_id = $active_year ? $active_year->id : 0;

        $sections = $wpdb->get_results($wpdb->prepare(
            "SELECT id, section_name FROM {$wpdb->prefix}olama_sections WHERE grade_id = %d AND academic_year_id = %d ORDER BY section_name ASC",
            $grade_id,
            $year_id
        ));

        wp_send_json_success($sections);
    }

    public static function handle_get_units_by_subject()
    {
        self::verify_request(array('olama_manage_question_bank', 'olama_create_exams', 'olama_view_exam_results', 'olama_grade_exams', 'olama_access_exams_mgmt', 'olama_access_supervision'));
        

        global $wpdb;
        $grade_id = intval($_POST['grade_id'] ?? 0);
        $subject_id = intval($_POST['subject_id'] ?? 0);
        $semester_id = intval($_POST['semester_id'] ?? 0);
        $is_placement = (isset($_POST['is_placement']) && ($_POST['is_placement'] === 'true' || $_POST['is_placement'] == 1));

        if ($grade_id <= 0 || $subject_id <= 0) {
            wp_send_json_success(array());
        }

        $query = "SELECT cu.id, cu.unit_number, cu.unit_name,
                    (SELECT COUNT(*) FROM {$wpdb->prefix}olama_exam_questions q WHERE q.unit_id = cu.id) as question_count,
                    (SELECT COUNT(*) FROM {$wpdb->prefix}olama_exam_questions q WHERE q.unit_id = cu.id AND q.lesson_id = 0) as unit_level_question_count,
                    (SELECT COUNT(*) FROM {$wpdb->prefix}olama_curriculum_lessons cl WHERE cl.unit_id = cu.id) as lesson_count,
                    (SELECT COUNT(DISTINCT q2.lesson_id) FROM {$wpdb->prefix}olama_exam_questions q2 WHERE q2.unit_id = cu.id AND q2.lesson_id > 0) as covered_lesson_count
             FROM {$wpdb->prefix}olama_curriculum_units cu
             WHERE cu.grade_id = %d AND cu.subject_id = %d";
        $params = array($grade_id, $subject_id);

        if (!$is_placement) {
            // If semester_id not provided, get the active semester
            if ($semester_id <= 0) {
                list(, $active_semester) = olama_exam_get_active_academic_context();
                $semester_id = $active_semester ? $active_semester->id : 0;
            }
            $query .= " AND cu.semester_id = %d";
            $params[] = $semester_id;
        }

        $query .= " ORDER BY cu.unit_number ASC";
        $units = $wpdb->get_results($wpdb->prepare($query, $params));

        if (!empty($units)) {
            $unit_ids = array_column($units, 'id');
            $ids_str = implode(',', $unit_ids);
            $lessons = $wpdb->get_results("SELECT cl.id, cl.unit_id, cl.lesson_number, cl.lesson_title, (SELECT COUNT(*) FROM {$wpdb->prefix}olama_exam_questions q WHERE q.lesson_id = cl.id) as question_count FROM {$wpdb->prefix}olama_curriculum_lessons cl WHERE cl.unit_id IN ($ids_str) ORDER BY CAST(lesson_number AS UNSIGNED) ASC, cl.id ASC");
            
            $lessons_by_unit = [];
            foreach ($lessons as $lesson) {
                $lessons_by_unit[$lesson->unit_id][] = $lesson;
            }
            foreach ($units as &$unit) {
                $unit->lessons = $lessons_by_unit[$unit->id] ?? [];
            }
        }

        wp_send_json_success($units);
    }

    public static function handle_get_lessons_by_unit()
    {
        self::verify_request(array('olama_manage_question_bank', 'olama_create_exams'));

        global $wpdb;
        $unit_id = intval($_POST['unit_id'] ?? 0);

        if ($unit_id <= 0) {
            wp_send_json_success(array());
        }

        $lessons = $wpdb->get_results($wpdb->prepare(
            "SELECT cl.id, cl.lesson_number, cl.lesson_title,
                    (SELECT COUNT(*) FROM {$wpdb->prefix}olama_exam_questions q WHERE q.lesson_id = cl.id) as question_count
             FROM {$wpdb->prefix}olama_curriculum_lessons cl
             WHERE cl.unit_id = %d
             ORDER BY CAST(lesson_number AS UNSIGNED) ASC, cl.id ASC",
            $unit_id
        ));

        wp_send_json_success($lessons);
    }

    /**
     * Get SIS exam schedule info for a grade + subject.
     * Returns: active exam name, exam date, auto-title, and unit IDs from exam material.
     */
    public static function handle_get_exam_schedule_info()
    {
        self::verify_request('olama_create_exams');

        global $wpdb;
        $grade_id   = intval($_POST['grade_id'] ?? 0);
        $subject_id = intval($_POST['subject_id'] ?? 0);
        $section_id = intval($_POST['section_id'] ?? 0);
        $is_placement = intval($_POST['is_placement'] ?? 0);
        $exam_type  = sanitize_text_field($_POST['exam_type'] ?? 'exam');

        if ($grade_id <= 0 || $subject_id <= 0) {
            wp_send_json_error('Missing grade or subject');
        }

        // Get active academic context
        list($active_year, $active_semester) = olama_exam_get_active_academic_context();

        if (!$active_year || !$active_semester) {
            wp_send_json_error('No active year or semester');
        }

        $semester_exam = null;
        if (!$is_placement && $exam_type === 'exam') {
            $semester_exam = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}olama_semester_exams
                 WHERE semester_id = %d AND (grade_id = %d OR grade_id IS NULL) AND is_active = 1
                 ORDER BY grade_id DESC
                 LIMIT 1",
                $active_semester->id,
                $grade_id
            ));
        }

        if (!$semester_exam && !$is_placement && $exam_type === 'exam') {
            wp_send_json_error('No active exam schedule found');
        }

        // Get the SIS exam entry for this grade + subject + semester_exam
        $sis_exam = null;
        if ($semester_exam) {
            $sis_exam = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}olama_exams
                 WHERE academic_year_id = %d AND semester_id = %d AND semester_exam_id = %d
                       AND grade_id = %d AND subject_id = %d
                 LIMIT 1",
                $active_year->id,
                $active_semester->id,
                $semester_exam->id,
                $grade_id,
                $subject_id
            ));
        }

        // Get names for auto-title
        $grade_name   = $wpdb->get_var($wpdb->prepare("SELECT grade_name FROM {$wpdb->prefix}olama_grades WHERE id = %d", $grade_id));
        $subject_name = $wpdb->get_var($wpdb->prepare("SELECT subject_name FROM {$wpdb->prefix}olama_subjects WHERE id = %d", $subject_id));
        $section_name = '';
        if ($section_id > 0) {
            $section_name = $wpdb->get_var($wpdb->prepare("SELECT section_name FROM {$wpdb->prefix}olama_sections WHERE id = %d", $section_id));
        }

        // Build auto-title
        if ($exam_type === 'quiz') {
            // Count existing quizzes for this section/subject in this semester
            $count = $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}olama_exam_exams 
                 WHERE section_id = %d AND subject_id = %d AND exam_type = 'quiz' AND semester_id = %d",
                $section_id, $subject_id, $active_semester->id
            ));
            $sequence = intval($count) + 1;

            $title_parts = array_filter([
                $active_year->year_name,
                $active_semester->semester_name,
                $grade_name,
                $section_name,
                $subject_name,
                olama_exam_translate('Quiz') . ' ' . $sequence,
            ]);
            $auto_title = implode(' - ', $title_parts);
        } else {
            $title_parts = array_filter([
                $is_placement ? olama_exam_translate('Placement Test') : '',
                $active_year->year_name,
                $active_semester->semester_name,
                ($semester_exam && !$is_placement) ? $semester_exam->exam_name : '',
                $grade_name,
                ($section_name && !$is_placement) ? $section_name : '',
                $subject_name,
            ]);
            $auto_title = implode(' - ', $title_parts);
        }

        // Extract unit IDs from exam_material_json
        $material_unit_ids = [];
        if ($sis_exam && !empty($sis_exam->exam_material_json)) {
            $material = json_decode($sis_exam->exam_material_json, true);
            if (isset($material['curriculum_items']) && is_array($material['curriculum_items'])) {
                foreach ($material['curriculum_items'] as $item) {
                    if (!empty($item['unit_id']) && !in_array(intval($item['unit_id']), $material_unit_ids)) {
                        $material_unit_ids[] = intval($item['unit_id']);
                    }
                }
            }
        }

        // Fetch unit details for those IDs
        $material_units = [];
        if (!empty($material_unit_ids)) {
            $ids_str = implode(',', $material_unit_ids);
            $material_units = $wpdb->get_results(
                "SELECT cu.id, cu.unit_number, cu.unit_name,
                        (SELECT COUNT(*) FROM {$wpdb->prefix}olama_exam_questions q WHERE q.unit_id = cu.id) as question_count
                 FROM {$wpdb->prefix}olama_curriculum_units cu
                 WHERE cu.id IN ($ids_str)
                 ORDER BY cu.unit_number ASC"
            );

            $lessons = $wpdb->get_results("SELECT cl.id, cl.unit_id, cl.lesson_number, cl.lesson_title, (SELECT COUNT(*) FROM {$wpdb->prefix}olama_exam_questions q WHERE q.lesson_id = cl.id) as question_count FROM {$wpdb->prefix}olama_curriculum_lessons cl WHERE cl.unit_id IN ($ids_str) ORDER BY CAST(lesson_number AS UNSIGNED) ASC, cl.id ASC");
            
            $lessons_by_unit = [];
            foreach ($lessons as $lesson) {
                $lessons_by_unit[$lesson->unit_id][] = $lesson;
            }
            foreach ($material_units as &$unit) {
                $unit->lessons = $lessons_by_unit[$unit->id] ?? [];
            }
        }

        wp_send_json_success([
            'auto_title'      => $auto_title,
            'exam_date'       => $sis_exam ? $sis_exam->exam_date : null,
            'semester_exam'   => $semester_exam ? [
                'id'         => $semester_exam->id,
                'exam_name'  => $semester_exam->exam_name,
                'start_date' => $semester_exam->start_date,
                'end_date'   => $semester_exam->end_date,
            ] : null,
            'material_unit_ids' => $material_unit_ids,
            'material_units'    => $material_units,
            'sis_exam_id'       => $sis_exam ? $sis_exam->id : null,
        ]);
    }


    public static function handle_stream_image()
    {
        $file = sanitize_file_name($_GET['file'] ?? '');
        if (empty($file)) {
            wp_die('No image specified.');
        }
        Olama_Exam_Question_Images::stream_image($file);
    }

    // ── Question Handlers ───────────────────────────────────────

    public static function handle_save_question()
    {
        self::verify_request('olama_manage_question_bank');

        $data = array(
            'id' => intval($_POST['id'] ?? 0),
            'category_id' => intval($_POST['category_id'] ?? 0),
            'unit_id' => intval($_POST['unit_id'] ?? 0),
            'lesson_id' => intval($_POST['lesson_id'] ?? 0),
            'profession_id' => isset($_POST['profession_id']) && $_POST['profession_id'] !== '' ? intval($_POST['profession_id']) : null,
            'grade_level_id' => isset($_POST['grade_level_id']) && $_POST['grade_level_id'] !== '' ? intval($_POST['grade_level_id']) : null,
            'type' => sanitize_text_field($_POST['type'] ?? 'mcq'),
            'question_text' => wp_kses_post(wp_unslash($_POST['question_text'] ?? '')),
            'answers_json' => wp_unslash($_POST['answers_json'] ?? '{}'),
            'difficulty' => sanitize_text_field($_POST['difficulty'] ?? 'medium'),
            'language' => sanitize_text_field($_POST['language'] ?? 'ar'),
            'explanation' => sanitize_textarea_field(wp_unslash($_POST['explanation'] ?? '')),
            'image_filename' => sanitize_file_name($_POST['image_filename'] ?? ''),
        );

        $result = Olama_Exam_Questions::save_question($data);

        if (is_wp_error($result)) {
            wp_send_json_error(array('message' => $result->get_error_message()));
        }

        wp_send_json_success(array(
            'id' => $result,
            'message' => $data['id'] > 0 ? olama_exam_translate('Question updated.') : olama_exam_translate('Question created.'),
        ));
    }

    public static function handle_delete_question()
    {
        self::verify_request('olama_manage_question_bank');

        $id = intval($_POST['id'] ?? 0);
        if ($id <= 0) {
            wp_send_json_error(array('message' => 'Invalid question ID.'));
        }

        $result = Olama_Exam_Questions::delete_question($id);
        if (is_wp_error($result)) {
            wp_send_json_error(array('message' => $result->get_error_message()));
        }

        wp_send_json_success(array('message' => olama_exam_translate('Question deleted.')));
    }

    public static function handle_bulk_delete_questions()
    {
        self::verify_request('olama_manage_question_bank');

        $ids = array_map('intval', $_POST['ids'] ?? array());
        if (empty($ids)) {
            wp_send_json_error(array('message' => 'No questions selected.'));
        }

        $deleted = Olama_Exam_Questions::bulk_delete($ids);
        wp_send_json_success(array(
            'deleted' => $deleted,
            'message' => sprintf(olama_exam_translate('%d question(s) deleted.'), $deleted),
        ));
    }

    public static function handle_duplicate_question()
    {
        self::verify_request('olama_manage_question_bank');

        $id = intval($_POST['id'] ?? 0);
        if ($id <= 0) {
            wp_send_json_error(array('message' => 'Invalid question ID.'));
        }

        $new_id = Olama_Exam_Questions::duplicate_question($id);
        if (is_wp_error($new_id)) {
            wp_send_json_error(array('message' => $new_id->get_error_message()));
        }

        wp_send_json_success(array(
            'id' => $new_id,
            'message' => olama_exam_translate('Question duplicated.'),
        ));
    }

    public static function handle_upload_question_image()
    {
        self::verify_request('olama_manage_question_bank');

        if (empty($_FILES['question_image'])) {
            wp_send_json_error(array('message' => 'No file uploaded.'));
        }

        $result = Olama_Exam_Question_Images::handle_upload($_FILES['question_image']);
        if (is_wp_error($result)) {
            wp_send_json_error(array('message' => $result->get_error_message()));
        }

        wp_send_json_success(array(
            'filename' => $result,
            'image_url' => Olama_Exam_Question_Images::get_image_url($result),
            'message' => olama_exam_translate('Image uploaded.'),
        ));
    }

    public static function handle_get_questions()
    {
        self::verify_request(array('olama_manage_question_bank', 'olama_create_exams'));

        $filters = array(
            'id' => intval($_POST['id'] ?? 0),
            'category_id' => intval($_POST['category_id'] ?? 0),
            'unit_id' => intval($_POST['unit_id'] ?? 0),
            'lesson_id' => isset($_POST['lesson_id']) ? sanitize_text_field($_POST['lesson_id']) : '',
            'grade_id' => intval($_POST['grade_id'] ?? 0),
            'subject_id' => intval($_POST['subject_id'] ?? 0),
            'type' => sanitize_text_field($_POST['type'] ?? ''),
            'difficulty' => sanitize_text_field($_POST['difficulty'] ?? ''),
            'language' => sanitize_text_field($_POST['language'] ?? ''),
            'search' => sanitize_text_field($_POST['search'] ?? ''),
            'profession_id' => isset($_POST['profession_id']) && $_POST['profession_id'] !== '' ? intval($_POST['profession_id']) : '',
            'grade_level_id' => isset($_POST['grade_level_id']) && $_POST['grade_level_id'] !== '' ? intval($_POST['grade_level_id']) : '',
        );

        // Remove empty filters
        $filters = array_filter($filters);

        $questions = Olama_Exam_Questions::get_questions($filters);

        // Add image URLs
        foreach ($questions as &$q) {
            $q->image_url = !empty($q->image_filename)
                ? Olama_Exam_Question_Images::get_image_url($q->image_filename)
                : '';
            $q->answers_decoded = json_decode($q->answers_json, true);
        }

        wp_send_json_success($questions);
    }

    // ── Import Handlers ────────────────────────────────────────

    public static function handle_import_gift()
    {
        self::verify_request('olama_manage_question_bank');

        $category_id = intval($_POST['category_id'] ?? 0);
        $unit_id = intval($_POST['unit_id'] ?? 0);
        $lesson_id = intval($_POST['lesson_id'] ?? 0);
        $profession_id = intval($_POST['profession_id'] ?? 0);
        $grade_level_id = intval($_POST['grade_level_id'] ?? 0);
        $language = sanitize_text_field($_POST['language'] ?? 'ar');
        $difficulty = sanitize_text_field($_POST['difficulty'] ?? 'medium');
        $mode = sanitize_text_field($_POST['mode'] ?? 'preview'); // preview|import

        if (empty($_POST['gift_content'])) {
            wp_send_json_error(array('message' => 'No GIFT content provided.'));
        }

        $content = wp_unslash($_POST['gift_content']);
        $parsed = Olama_Exam_Gift_Parser::parse($content);

        if ($mode === 'preview') {
            wp_send_json_success(array(
                'questions' => $parsed['questions'],
                'errors' => $parsed['errors'],
                'count' => count($parsed['questions']),
            ));
        }

        if ($unit_id <= 0 && $profession_id <= 0 && $grade_level_id <= 0) {
            wp_send_json_error(array('message' => olama_exam_translate('Please select a unit, profession, or grade level for import.')));
        }

        $result = Olama_Exam_Gift_Parser::import($parsed, $category_id, $language, $difficulty, $unit_id, $lesson_id, $profession_id, $grade_level_id);
        wp_send_json_success($result);
    }

    public static function handle_import_csv()
    {
        self::verify_request('olama_manage_question_bank');

        $category_id = intval($_POST['category_id'] ?? 0);
        $unit_id = intval($_POST['unit_id'] ?? 0);
        $lesson_id = intval($_POST['lesson_id'] ?? 0);
        $profession_id = intval($_POST['profession_id'] ?? 0);
        $mode = sanitize_text_field($_POST['mode'] ?? 'preview');

        if (empty($_FILES['csv_file'])) {
            wp_send_json_error(array('message' => 'No CSV file uploaded.'));
        }

        $file = $_FILES['csv_file'];
        if ($file['error'] !== UPLOAD_ERR_OK) {
            wp_send_json_error(array('message' => 'File upload error.'));
        }

        $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        if ($ext !== 'csv') {
            wp_send_json_error(array('message' => 'Only .csv files are allowed.'));
        }

        $parsed = Olama_Exam_Csv_Parser::parse($file['tmp_name']);

        if ($mode === 'preview') {
            wp_send_json_success(array(
                'questions' => $parsed['questions'],
                'errors' => $parsed['errors'],
                'count' => count($parsed['questions']),
            ));
        }

        if ($unit_id <= 0 && $profession_id <= 0) {
            wp_send_json_error(array('message' => olama_exam_translate('Please select a unit or profession for import.')));
        }

        $result = Olama_Exam_Csv_Parser::import($parsed, $category_id, $unit_id, $lesson_id, $profession_id);
        wp_send_json_success($result);
    }

    public static function handle_import_json()
    {
        self::verify_request('olama_manage_question_bank');

        $content = wp_unslash($_POST['json_content'] ?? '');
        $mode = sanitize_text_field($_POST['mode'] ?? 'preview');
        if ($content === '') {
            wp_send_json_error(array('message' => 'No OEE JSON content provided.'));
        }
        if (strlen($content) > 2 * 1024 * 1024) {
            wp_send_json_error(array('message' => 'The JSON file exceeds the 2 MB import limit.'));
        }

        $parsed = Olama_Exam_Json_Parser::parse($content);
        if ($mode === 'preview') {
            wp_send_json_success(array(
                'questions' => $parsed['questions'],
                'errors' => $parsed['errors'],
                'metadata' => $parsed['metadata'],
                'count' => count($parsed['questions']),
            ));
        }

        $target = array(
            'category_id' => intval($_POST['category_id'] ?? 0),
            'unit_id' => intval($_POST['unit_id'] ?? 0),
            'lesson_id' => intval($_POST['lesson_id'] ?? 0),
            'profession_id' => intval($_POST['profession_id'] ?? 0),
            'grade_level_id' => intval($_POST['grade_level_id'] ?? 0),
        );
        if ($target['unit_id'] <= 0 && $target['profession_id'] <= 0 && $target['grade_level_id'] <= 0) {
            wp_send_json_error(array('message' => 'Select a unit, profession, or grade level before importing.'));
        }

        wp_send_json_success(Olama_Exam_Json_Parser::import($parsed, $target));
    }

    public static function handle_import_tex()
    {
        self::verify_request('olama_manage_question_bank');

        $content = wp_unslash($_POST['tex_content'] ?? '');
        $mode = sanitize_text_field($_POST['mode'] ?? 'preview');
        $review = json_decode(wp_unslash($_POST['review_json'] ?? '{}'), true);
        if (!is_array($review)) {
            $review = array();
        }
        if ($content === '') {
            wp_send_json_error(array('message' => 'No TeX content provided.'));
        }

        $parsed = Olama_Exam_Tex_Parser::parse($content, $review);
        if ($mode === 'preview') {
            wp_send_json_success(array(
                'questions' => $parsed['questions'],
                'errors' => $parsed['errors'],
                'metadata' => $parsed['metadata'],
                'count' => count($parsed['questions']),
            ));
        }

        $target = array(
            'category_id' => intval($_POST['category_id'] ?? 0),
            'unit_id' => intval($_POST['unit_id'] ?? 0),
            'lesson_id' => intval($_POST['lesson_id'] ?? 0),
            'profession_id' => intval($_POST['profession_id'] ?? 0),
            'grade_level_id' => intval($_POST['grade_level_id'] ?? 0),
        );
        if ($target['unit_id'] <= 0 && $target['profession_id'] <= 0 && $target['grade_level_id'] <= 0) {
            wp_send_json_error(array('message' => 'Select a unit, profession, or grade level before importing.'));
        }

        wp_send_json_success(Olama_Exam_Tex_Parser::import($parsed, $target));
    }

    public static function handle_download_csv_template()
    {
        self::verify_request('olama_manage_question_bank');

        $path = Olama_Exam_Csv_Parser::get_template_path();
        if (!file_exists($path)) {
            wp_die('Template file not found.');
        }

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="questions-csv-template.csv"');
        // Add UTF-8 BOM for Excel compatibility
        echo "\xEF\xBB\xBF";
        readfile($path);
        exit;
    }

    // ── Exam Management Handlers (Phase 3) ────────────────────

    public static function handle_direct_bulk()
    {
        self::verify_request(array('olama_create_exams', 'olama_access_exams_mgmt', 'olama_access_supervision'));
        $operation = sanitize_text_field($_POST['operation'] ?? 'plan');
        $result = $operation === 'plan' ? Olama_Exam_Direct_Bulk::plan($_POST) : Olama_Exam_Direct_Bulk::execute($_POST, $operation);
        if (is_wp_error($result)) {
            wp_send_json_error(array('message' => $result->get_error_message()), 400);
        }
        unset($result['_jobs'], $result['_exams']);
        wp_send_json_success($result);
    }

    public static function handle_save_exam()
    {
        self::verify_request(array('olama_create_exams', 'olama_access_exams_mgmt', 'olama_access_supervision'));

        // For updates, verify the teacher is allowed to edit this exam.
        // For new exams, verify the teacher is assigned to the selected subject+section.
        $edit_id = intval($_POST['id'] ?? 0);
        if ($edit_id > 0) {
            // Editing existing exam — check against stored exam record
            self::abort_if_no_exam_access($edit_id);
        } else {
            // Creating new exam — check against the submitted subject_id + section_id
            $check_obj = (object) array(
                'subject_id' => intval($_POST['subject_id'] ?? 0),
                'section_id' => intval($_POST['section_id'] ?? 0),
            );
            self::abort_if_no_exam_access($check_obj);
        }

        // Also validate the destination assignment when an existing exam changes scope.
        self::abort_if_no_exam_access((object) array(
            'subject_id' => intval($_POST['subject_id'] ?? 0),
            'section_id' => intval($_POST['section_id'] ?? 0),
        ));
        $result = Olama_Exam_Manager::save_exam($_POST);

        if (is_wp_error($result)) {
            wp_send_json_error(array('message' => $result->get_error_message()));
        }

        wp_send_json_success(array(
            'message' => olama_exam_translate('Exam saved successfully.'),
            'id' => $result,
        ));
    }

    /**
     * Rename an exam without submitting or changing the rest of its settings.
     */
    public static function handle_update_exam_title()
    {
        self::verify_request(array('olama_create_exams', 'olama_access_exams_mgmt', 'olama_access_supervision'));

        $id = intval($_POST['id'] ?? 0);
        self::abort_if_no_exam_access($id);

        $result = Olama_Exam_Manager::update_title($id, wp_unslash($_POST['title'] ?? ''));

        if (is_wp_error($result)) {
            wp_send_json_error(array('message' => $result->get_error_message()));
        }

        wp_send_json_success(array(
            'message' => olama_exam_translate('Exam name updated.'),
            'title'   => $result,
        ));
    }

    public static function handle_delete_exam()
    {
        self::verify_request('olama_create_exams');

        $id = intval($_POST['id'] ?? 0);
        self::abort_if_no_exam_access($id);

        $result = Olama_Exam_Manager::delete_exam($id);

        if (is_wp_error($result)) {
            wp_send_json_error(array('message' => $result->get_error_message()));
        }

        wp_send_json_success(array('message' => olama_exam_translate('Exam deleted.')));
    }

    public static function handle_update_status()
    {
        self::verify_request('olama_create_exams');

        $id = intval($_POST['id'] ?? 0);
        self::abort_if_no_exam_access($id);

        $status = sanitize_text_field($_POST['status'] ?? '');

        $result = Olama_Exam_Manager::update_status($id, $status);

        if (is_wp_error($result)) {
            wp_send_json_error(array('message' => $result->get_error_message()));
        }

        wp_send_json_success(array(
            'message' => olama_exam_translate('Status updated.'),
            'status' => $status,
        ));
    }

    public static function handle_preview()
    {
        self::verify_request('olama_create_exams');

        $id = intval($_POST['id'] ?? 0);
        self::abort_if_no_exam_access($id);

        $result = Olama_Exam_Manager::preview_exam($id);

        if (is_wp_error($result)) {
            wp_send_json_error(array('message' => $result->get_error_message()));
        }

        wp_send_json_success($result);
    }

    public static function handle_publish_results()
    {
        self::handle_results_visibility(true);
    }

    public static function handle_hide_results()
    {
        self::handle_results_visibility(false);
    }

    private static function handle_results_visibility($show)
    {
        self::verify_request(array('olama_create_exams', 'olama_access_supervision', 'manage_options'));
        if (!self::can_supervise_exams()) {
            wp_send_json_error(array('message' => 'ليس لديك صلاحية التحكم بإظهار النتائج.'), 403);
        }
        list($year, $semester) = olama_exam_get_active_academic_context();
        $method = $show ? 'publish_results' : 'hide_results';
        $result = Olama_Exam_Manager::$method(
            $year ? absint($year->id) : 0,
            $semester ? absint($semester->id) : 0,
            isset($_POST['grade_id']) ? absint($_POST['grade_id']) : 0
        );
        if (is_wp_error($result)) {
            wp_send_json_error(array('message' => $result->get_error_message()), 400);
        }
        wp_send_json_success(array('updated' => $result));
    }

    public static function handle_get_exams()
    {
        self::verify_request(array('olama_create_exams', 'olama_view_exam_results', 'olama_grade_exams', 'olama_access_exams_mgmt', 'olama_access_supervision'));

        $section_scope = array();
        if (($_POST['list_scope'] ?? '') === 'section') {
            $section_scope = Olama_Exam_Manager::get_section_list_scope($_POST);
            if (is_wp_error($section_scope)) {
                wp_send_json_error(array('message' => $section_scope->get_error_message()), 400);
            }
        }
        $filters = array();

        // Role-based filtering: Teachers only see their assigned subjects, while Admins/Supervisors see all.
        $is_supervisor = self::can_supervise_exams();
        $teacher_allowed_subjects = null;
        
        if (!$is_supervisor) {
            if (class_exists('Olama_School_Teacher')) {
                $teacher_id = get_current_user_id();
                $active_year = class_exists('Olama_School_Academic') ? Olama_School_Academic::get_active_year() : null;
                $active_year_id = $active_year ? intval($active_year->id) : 0;

                // Get all assignments for this teacher
                $assignments = Olama_School_Teacher::get_all_assignments($teacher_id, $active_year_id);
                if (!empty($assignments)) {
                    $teacher_allowed_subjects = array_unique(wp_list_pluck($assignments, 'subject_id'));
                    $filters['subject_id'] = $teacher_allowed_subjects;
                } else {
                    // No assignments = no exams visible
                    $filters['subject_id'] = array(-1); 
                    $teacher_allowed_subjects = array(-1);
                }
            } else {
                // Fallback to old behavior: only show exams created by this teacher
                $filters['teacher_id'] = get_current_user_id();
            }
        }

        if (!empty($_POST['grade_id']))
            $filters['grade_id'] = intval($_POST['grade_id']);
        
        if (!empty($_POST['section_id']))
            $filters['section_id'] = intval($_POST['section_id']);

        if (!empty($_POST['subject_id'])) {
            $requested_subject_id = intval($_POST['subject_id']);
            // Security: If teacher, ensure requested subject is one they are assigned to
            if ($teacher_allowed_subjects !== null) {
                if (in_array($requested_subject_id, $teacher_allowed_subjects)) {
                    $filters['subject_id'] = $requested_subject_id;
                } else {
                    // Requested subject not allowed — stick to all allowed subjects or set to nothing
                    $filters['subject_id'] = array(-1); 
                }
            } else {
                $filters['subject_id'] = $requested_subject_id;
            }
        }

        if (!empty($_POST['status']))
            $filters['status'] = sanitize_text_field($_POST['status'] ?? '');
        if (!empty($_POST['search']))
            $filters['search'] = sanitize_text_field($_POST['search'] ?? '');
        if (!empty($_POST['academic_year_id']))
            $filters['academic_year_id'] = intval($_POST['academic_year_id'] ?? 0);
        if (!empty($_POST['semester_id']))
            $filters['semester_id'] = intval($_POST['semester_id'] ?? 0);
        if (!empty($_POST['exam_type']))
            $filters['exam_type'] = sanitize_text_field($_POST['exam_type'] ?? '');

        // The visible academic year is fixed by the system, never by request data.
        $filters = array_merge($filters, $section_scope);
        $exams = Olama_Exam_Manager::get_exams($filters, true);
        if (($filters['exam_type'] ?? '') === 'direct') {
            $exams = array_values(array_filter($exams, array(__CLASS__, 'can_teacher_access_exam')));
        }
        if (($filters['exam_type'] ?? '') === 'exam' && $section_scope) {
            $summaries = Olama_Exam_Manager::get_exam_summaries(array_column($exams, 'id'));
            foreach ($exams as $exam) $exam->summary = $summaries[$exam->id];
        }

        // Compute question_count efficiently without N+1 queries
        foreach ($exams as &$exam) {
            if ($exam->question_mode === 'random') {
                // For random mode, the count is stored directly
                $exam->question_count = intval($exam->random_count ?? 0);
            } else {
                // For manual mode, count the IDs from the JSON stored in DB
                global $wpdb;
                $ids_json = $wpdb->get_var($wpdb->prepare(
                    "SELECT manual_question_ids FROM {$wpdb->prefix}olama_exam_exams WHERE id = %d",
                    $exam->id
                ));
                $ids = $ids_json ? json_decode($ids_json, true) : array();
                $exam->question_count = is_array($ids) ? count($ids) : 0;
            }
        }

        wp_send_json_success($exams);
    }


    public static function handle_replicate_exam()
    {
        self::verify_request('olama_create_exams');

        $id = intval($_POST['id'] ?? 0);
        self::abort_if_no_exam_access($id);

        $result = Olama_Exam_Manager::replicate_exam($id);

        if (is_wp_error($result)) {
            wp_send_json_error(array('message' => $result->get_error_message()));
        }

        wp_send_json_success(array(
            'message' => olama_exam_translate('Exam replicated as draft.'),
            'id' => $result,
        ));
    }

    /**
     * Start a placement test for a prospective student
     */
    public static function handle_start_placement()
    {
        if (!check_ajax_referer('olama_exam_nonce', 'nonce', false)) {
            wp_send_json_error(array('message' => 'Security check failed.'), 403);
        }

        global $wpdb;
        $exam_id = intval($_POST['exam_id'] ?? 0);
        $student_name = sanitize_text_field($_POST['student_name'] ?? '');
        $guardian_name = sanitize_text_field($_POST['guardian_name'] ?? '');
        $mobile = sanitize_text_field($_POST['mobile'] ?? '');
        $old_school = sanitize_text_field($_POST['old_school'] ?? '');
        $last_finished_grade = sanitize_text_field($_POST['last_finished_grade'] ?? '');
        $address = sanitize_textarea_field($_POST['address'] ?? '');

        if (empty($student_name)) {
            wp_send_json_error(array('message' => 'Student name is required.'));
        }

        $exam = Olama_Exam_Manager::get_exam($exam_id);
        $is_accessible = $exam && $exam->status === 'active';
        if (!$exam || !$exam->is_placement || !$is_accessible) {
            wp_send_json_error(array('message' => 'Invalid or inactive placement test.'));
        }

        $now = current_time('mysql');
        if ($now < $exam->start_time || $now >= $exam->end_time) {
            wp_send_json_error(array('message' => olama_exam_translate('This exam is outside its scheduled time window.')));
        }

        // Generate a unique UID for this placement session
        $student_uid = 'placement_' . substr(md5($student_name . time() . rand()), 0, 10);

        // Start the exam via the engine
        $result = Olama_Exam_Engine::start_exam($exam_id, $student_uid, false, true, 'school');

        if (is_wp_error($result)) {
            wp_send_json_error(array('message' => $result->get_error_message()));
        }

        // Save metadata
        $wpdb->insert("{$wpdb->prefix}olama_exam_placement_info", array(
            'attempt_id' => $result['attempt_id'],
            'student_name' => $student_name,
            'guardian_name' => $guardian_name,
            'mobile' => $mobile,
            'old_school' => $old_school,
            'last_finished_grade' => $last_finished_grade,
            'address' => $address,
            'created_at' => current_time('mysql')
        ));

        wp_send_json_success(array(
            'exam_id' => $exam_id,
            'student_uid' => $student_uid,
            'attempt_id' => $result['attempt_id']
        ));
    }
    
    // ── Student Engine Handlers (Phase 4) ─────────────────────

    public static function handle_start()
    {
        ob_start();
        // error_log("Olama Exam [AJAX]: handle_start hit. Exam ID: " . ($_POST['exam_id'] ?? 'N/A') . " Student UID: " . ($_POST['student_uid'] ?? 'N/A'));
        self::verify_request(null, true);

        $exam_id = intval($_POST['exam_id'] ?? 0);
        $student_uid = sanitize_text_field($_POST['student_uid'] ?? '');
        $is_preview = !empty($_POST['is_preview']) && (self::can_manage_exams() || self::can_teacher_access_exam($exam_id));

        if (empty($student_uid) && !$is_preview) {
            olama_exam_log("Olama Exam [AJAX]: Error - Empty Student UID", 'info');
            ob_clean();
            wp_send_json_error(array('message' => 'Student ID is required.'));
        }

        // Public applicant flows use generated UIDs; school exams require the
        // canonical student to belong to the current Olama principal.
        $is_placement = self::is_placement_exam($exam_id);
        $is_acceptance = false;
        if (class_exists('OEE_Acceptance_Tests') && OEE_Acceptance_Tests::get($exam_id)) {
            $is_acceptance = true;
        }
        $is_student_acceptance = false;
        if (class_exists('OEE_Student_Tests') && OEE_Student_Tests::get($exam_id)) {
            $is_student_acceptance = true;
        }
        
        if (!self::can_manage_exams() && !$is_placement && !$is_acceptance && !$is_student_acceptance) {
            self::abort_if_no_student_access($student_uid);
        }

        $is_admin_override = self::can_manage_exams();

        // Password validation (skip if admin override or preview)
        $exam = Olama_Exam_Manager::get_exam($exam_id);
        if ($exam && !empty($exam->password) && !$is_admin_override && !$is_preview) {
            $provided_password = sanitize_text_field(wp_unslash($_POST['password'] ?? ''));
            if ($provided_password !== $exam->password) {
                // Check if they already have an active attempt (allow resume without re-entering password)
                global $wpdb;
                $existing = $wpdb->get_row($wpdb->prepare(
                    "SELECT id FROM {$wpdb->prefix}olama_exam_attempts 
                     WHERE exam_id = %d AND student_uid = %s AND exam_type = 'school' AND is_preview = 0 AND submitted_at IS NULL",
                    $exam_id, $student_uid
                ));
                
                if (!$existing) {
                    ob_clean();
                    wp_send_json_error(array(
                        'code' => 'PASSWORD_REQUIRED',
                        'message' => olama_exam_translate('This exam requires a password.')
                    ));
                }
            }
        }

        // error_log("Olama Exam [AJAX]: Calling Engine::start_exam...");
        
        $exam_type_override = sanitize_text_field($_POST['exam_type'] ?? '');
        $result = Olama_Exam_Engine::start_exam($exam_id, $student_uid, $is_preview, $is_admin_override, $exam_type_override);

        if (is_wp_error($result)) {
            olama_exam_log("Olama Exam [AJAX]: Engine returned error: " . $result->get_error_message());
            ob_clean();
            wp_send_json_error(array('message' => $result->get_error_message()));
        }

        // error_log("Olama Exam [AJAX]: SUCCESS - Sending result to JS.");
        ob_clean();
        wp_send_json_success($result);
    }

    public static function handle_monitor()
    {
        self::verify_request(null);
        if (!self::can_supervise_exams()) {
            wp_send_json_error(array('message' => olama_exam_translate('Access Denied')), 403);
        }
        $result = Olama_Exam_Monitor::request($_POST);
        if (is_wp_error($result)) {
            wp_send_json_error(array('message' => $result->get_error_message()));
        }
        wp_send_json_success($result);
    }

    public static function handle_heartbeat()
    {
        global $wpdb;
        self::verify_request(null, true);
        $attempt = $wpdb->get_row($wpdb->prepare(
            "SELECT id, exam_id, student_uid, exam_type, started_at, deadline_override, monitor_revision, question_count
             FROM {$wpdb->prefix}olama_exam_attempts WHERE id = %d AND is_preview = 0 AND submitted_at IS NULL",
            intval($_POST['attempt_id'] ?? 0)
        ));
        $uid = sanitize_text_field($_POST['student_uid'] ?? '');
        if (!$attempt || !$uid || !hash_equals((string) $attempt->student_uid, $uid)) {
            wp_send_json_error(array('message' => 'Attempt unavailable.'), 403);
        }
        self::abort_if_no_attempt_access($attempt, $uid, true);
        $result = Olama_Exam_Monitor::heartbeat($attempt, intval($_POST['answered'] ?? 0), !empty($_POST['save_issue']));
        if (is_wp_error($result)) {
            wp_send_json_error(array('message' => $result->get_error_message()));
        }
        wp_send_json_success($result);
    }

    public static function handle_autosave()
    {
        self::verify_request(null, true);

        $attempt_id = intval($_POST['attempt_id'] ?? 0);
        $student_uid = sanitize_text_field($_POST['student_uid'] ?? '');
        $answers_json = wp_unslash($_POST['answers_json'] ?? '');

        global $wpdb;
        $attempt = $wpdb->get_row($wpdb->prepare("SELECT id, exam_id, exam_type, student_uid, is_preview FROM {$wpdb->prefix}olama_exam_attempts WHERE id = %d", $attempt_id));
        $exam_id = $attempt ? intval($attempt->exam_id) : 0;
        $exam_type = $attempt ? $attempt->exam_type : '';
        $is_placement = self::is_placement_exam($exam_id);
        $is_acceptance = ($exam_type === 'acceptance');
        $is_student_acceptance = ($exam_type === 'student_acceptance');

        $is_preview = !empty($_POST['is_preview']) && (self::can_manage_exams() || self::can_teacher_access_exam($exam_id));

        if (empty($student_uid) && !$is_preview) {
            wp_send_json_error(array('message' => 'Student ID is required.'));
        }

        self::abort_if_no_attempt_access(
            $attempt,
            $student_uid,
            $is_placement || $is_acceptance || $is_student_acceptance,
            $is_preview
        );

        $result = Olama_Exam_Engine::autosave($attempt_id, $answers_json,
            sanitize_text_field($_POST['base_token'] ?? ''), sanitize_text_field($_POST['save_token'] ?? ''));
        if ($attempt && !$attempt->is_preview) {
            do_action('olama_exam_write_result', 'autosave', $exam_id, $attempt_id,
                is_wp_error($result) ? $result->get_error_code() : 'ok');
        }

        if (is_wp_error($result)) {
            olama_exam_log("Olama Exam Debug: Autosave error: " . $result->get_error_message());
            wp_send_json_error(array('message' => $result->get_error_message(), 'code' => $result->get_error_code()));
        }

        wp_send_json_success($result);
    }

    public static function handle_submit()
    {
        self::verify_request(null, true);

        $attempt_id = intval($_POST['attempt_id'] ?? 0);
        $student_uid = sanitize_text_field($_POST['student_uid'] ?? '');

        global $wpdb;
        $attempt = $wpdb->get_row($wpdb->prepare("SELECT id, exam_id, exam_type, student_uid, is_preview FROM {$wpdb->prefix}olama_exam_attempts WHERE id = %d", $attempt_id));
        $exam_id = $attempt ? intval($attempt->exam_id) : 0;
        $exam_type = $attempt ? $attempt->exam_type : '';
        $is_placement = self::is_placement_exam($exam_id);
        $is_acceptance = ($exam_type === 'acceptance');
        $is_student_acceptance = ($exam_type === 'student_acceptance');

        $is_preview = !empty($_POST['is_preview']) && (self::can_manage_exams() || self::can_teacher_access_exam($exam_id));

        if (empty($student_uid) && !$is_preview) {
            wp_send_json_error(array('message' => 'Student ID is required.'));
        }

        self::abort_if_no_attempt_access(
            $attempt,
            $student_uid,
            $is_placement || $is_acceptance || $is_student_acceptance,
            $is_preview
        );

        // error_log("Olama Exam Debug: Submit hit. Attempt: " . $attempt_id . " Student: " . $student_uid);

        $final = isset($_POST['answers_json']) ? wp_unslash($_POST['answers_json']) : null;
        if (!empty($_POST['final_snapshot']) && null === $final) {
            $final = ''; // Reject an incomplete new-client submission.
        }
        $result = Olama_Exam_Engine::submit($attempt_id, $final,
            sanitize_text_field($_POST['base_token'] ?? ''), sanitize_text_field($_POST['pending_token'] ?? ''),
            isset($_POST['timer_revision']) ? (int) $_POST['timer_revision'] : null);
        if ($attempt && !$attempt->is_preview) {
            do_action('olama_exam_write_result', 'submit', $exam_id, $attempt_id,
                is_wp_error($result) ? $result->get_error_code() : 'ok');
        }

        if (is_wp_error($result)) {
            olama_exam_log("Olama Exam Debug: Submit error: " . $result->get_error_message());
            wp_send_json_error(array('message' => $result->get_error_message()));
        }

        // Read the persisted times even when a preview submission is retried.
        if ($attempt->is_preview && empty($result['time_extended'])) {
            $timing = $wpdb->get_row($wpdb->prepare(
                "SELECT started_at, submitted_at, duration_seconds FROM {$wpdb->prefix}olama_exam_attempts WHERE id = %d",
                $attempt_id
            ));
            if ($timing && $timing->submitted_at) {
                $result['preview_timing'] = array(
                    'start' => date('d/m/Y H:i:s', strtotime($timing->started_at)),
                    'end' => date('d/m/Y H:i:s', strtotime($timing->submitted_at)),
                    'duration' => Olama_Exam_Engine::format_duration($timing),
                );
            }
        }

        wp_send_json_success($result);
    }

    public static function handle_resume()
    {
        self::verify_request(null);

        $attempt_id = intval($_POST['attempt_id'] ?? 0);
        $student_uid = sanitize_text_field($_POST['student_uid'] ?? '');
        global $wpdb;
        $attempt = $wpdb->get_row($wpdb->prepare(
            "SELECT id, exam_id, exam_type, student_uid, is_preview
             FROM {$wpdb->prefix}olama_exam_attempts WHERE id = %d",
            $attempt_id
        ));
        self::abort_if_no_attempt_access($attempt, $student_uid, false);

        $result = Olama_Exam_Engine::resume_exam($attempt_id);

        if (is_wp_error($result)) {
            wp_send_json_error(array('message' => $result->get_error_message()));
        }

        wp_send_json_success($result);
    }

    public static function handle_grade_essay()
    {
        self::verify_request('olama_grade_exams');

        $attempt_id = intval($_POST['attempt_id'] ?? 0);
        $question_id = intval($_POST['question_id'] ?? 0);
        $score = $_POST['score'] ?? null;
        $comment = sanitize_textarea_field($_POST['comment'] ?? '');

        $result = Olama_Exam_Grader::grade_essay($attempt_id, $question_id, $score, $comment);

        if (is_wp_error($result)) {
            wp_send_json_error(array('message' => $result->get_error_message()));
        }

        wp_send_json_success(array(
            'message' => olama_exam_translate('Essay graded.'),
            'result' => $result,
        ));
    }

    public static function handle_apply_unanswered_zero()
    {
        self::verify_request(null);
        if (!self::can_supervise_exams()) {
            wp_send_json_error(array('message' => 'لا يمكنك تعديل نتائج جميع الامتحانات.'), 403);
        }

        $batch = Olama_Exam_Grader::apply_unanswered_zero(absint($_POST['after_id'] ?? 0));
        if (is_wp_error($batch)) {
            wp_send_json_error(array('message' => $batch->get_error_message()), 500);
        }

        wp_send_json_success($batch);
    }

    public static function handle_delete_attempt()
    {
        self::verify_request('olama_grade_exams');

        $attempt_id = intval($_POST['attempt_id'] ?? 0);
        if ($attempt_id <= 0) {
            wp_send_json_error(array('message' => 'Invalid attempt ID.'));
        }

        global $wpdb;
        // Delete essay grades first due to FK or logic
        $wpdb->delete("{$wpdb->prefix}olama_exam_essay_grades", array('attempt_id' => $attempt_id));

        // Delete applicant records for student_acceptance or acceptance attempts to avoid orphaned records
        $exam_type = $wpdb->get_var($wpdb->prepare(
            "SELECT exam_type FROM {$wpdb->prefix}olama_exam_attempts WHERE id = %d LIMIT 1",
            $attempt_id
        ));

        if ($exam_type === 'student_acceptance') {
            $wpdb->delete("{$wpdb->prefix}oee_student_applicants", array('attempt_id' => $attempt_id));
        } elseif ($exam_type === 'acceptance') {
            $wpdb->delete("{$wpdb->prefix}oee_acceptance_applicants", array('attempt_id' => $attempt_id));
        }

        $result = $wpdb->delete("{$wpdb->prefix}olama_exam_attempts", array('id' => $attempt_id));

        if ($result === false) {
            wp_send_json_error(array('message' => 'Failed to delete attempt.'));
        }

        wp_send_json_success(array('message' => olama_exam_translate('Attempt deleted.')));
    }

    public static function handle_retake_attempt()
    {
        // For now, retake is just delete and let them start over
        self::handle_delete_attempt();
    }

    // ── Reporting Handlers (Phase 5 stubs) ─────────────────────

    public static function handle_get_results()
    {
        self::verify_request('olama_view_exam_results');

        $exam_id = intval($_POST['exam_id'] ?? 0);

        global $wpdb;
        $attempts = $wpdb->get_results($wpdb->prepare(
            "SELECT a.*, COALESCE(s.student_name, u.display_name, pi.student_name, a.student_uid) as student_name
             FROM {$wpdb->prefix}olama_exam_attempts a
             LEFT JOIN {$wpdb->prefix}olama_students s ON a.student_uid = s.student_uid
             LEFT JOIN {$wpdb->users} u ON a.student_uid = u.user_login
             LEFT JOIN {$wpdb->prefix}olama_exam_placement_info pi ON a.id = pi.attempt_id
             WHERE a.exam_id = %d AND a.submitted_at IS NOT NULL
             ORDER BY a.percentage DESC",
            $exam_id
        ));

        wp_send_json_success(array('attempts' => $attempts));
    }

    public static function handle_export_csv()
    {
        self::verify_request('olama_view_exam_results');

        $exam_id = intval($_POST['exam_id'] ?? 0);

        global $wpdb;
        $exam = Olama_Exam_Manager::get_exam($exam_id);
        if (!$exam) {
            wp_send_json_error(array('message' => 'Exam not found.'));
        }

        $attempts = $wpdb->get_results($wpdb->prepare(
            "SELECT a.*, COALESCE(s.student_name, u.display_name, pi.student_name, a.student_uid) as student_name
             FROM {$wpdb->prefix}olama_exam_attempts a
             LEFT JOIN {$wpdb->prefix}olama_students s ON a.student_uid = s.student_uid
             LEFT JOIN {$wpdb->users} u ON a.student_uid = u.user_login
             LEFT JOIN {$wpdb->prefix}olama_exam_placement_info pi ON a.id = pi.attempt_id
             WHERE a.exam_id = %d AND a.submitted_at IS NOT NULL
             ORDER BY a.percentage DESC",
            $exam_id
        ));

        // Build CSV
        $rows = array();
        $rows[] = implode(',', array(
            olama_exam_translate('Student'),
            olama_exam_translate('Score'),
            'Max',
            olama_exam_translate('Percentage'),
            olama_exam_translate('Result'),
            olama_exam_translate('Start Time'),
            olama_exam_translate('End Time'),
            olama_exam_translate('Duration') . ' (HH:MM:SS)',
        ));

        foreach ($attempts as $a) {
            $rows[] = implode(',', array(
                '"' . str_replace('"', '""', $a->student_name ?? 'UID: ' . $a->student_uid) . '"',
                $a->score ?? 0,
                $a->max_score ?? 0,
                ($a->percentage ?? 0) . '%',
                $a->result,
                $a->started_at,
                $a->submitted_at,
                Olama_Exam_Engine::format_duration($a),
            ));
        }

        $csv_content = implode("\n", $rows);
        $filename = sanitize_file_name($exam->title) . '_results_' . date('Y-m-d') . '.csv';

        wp_send_json_success(array(
            'csv' => $csv_content,
            'filename' => $filename,
        ));
    }

    public static function handle_get_question_stats()
    {
        self::verify_request('olama_view_exam_results');

        $exam_id = intval($_POST['exam_id'] ?? 0);

        global $wpdb;
        $attempts = $wpdb->get_results($wpdb->prepare(
            "SELECT questions_snapshot_json, answers_json
             FROM {$wpdb->prefix}olama_exam_attempts
             WHERE exam_id = %d AND submitted_at IS NOT NULL",
            $exam_id
        ));

        $stats = array();
        foreach ($attempts as $a) {
            $snapshot = json_decode($a->questions_snapshot_json, true) ?: array();
            $answers = json_decode($a->answers_json, true) ?: array();

            foreach ($snapshot as $q) {
                $qid = $q['question_id'];
                if (!isset($stats[$qid])) {
                    $stats[$qid] = array(
                        'question_id' => $qid,
                        'text' => mb_substr(strip_tags($q['question_text']), 0, 100),
                        'type' => $q['type'],
                        'total' => 0,
                        'correct' => 0,
                        'incorrect' => 0,
                    );
                }
                $stats[$qid]['total']++;
                $sa = $answers[$qid] ?? null;
                if (!Olama_Exam_Grader::has_answer($sa)) {
                    $stats[$qid]['incorrect']++;
                } elseif ($q['type'] !== 'essay') {
                    $earned = Olama_Exam_Grader::grade_question($q['type'], $sa, $q['correct'] ?? array(), $q['points'] ?? 1);
                    if ($earned >= ($q['points'] ?? 1)) {
                        $stats[$qid]['correct']++;
                    } else {
                        $stats[$qid]['incorrect']++;
                    }
                }
            }
        }

        wp_send_json_success(array('stats' => array_values($stats)));
    }
}
