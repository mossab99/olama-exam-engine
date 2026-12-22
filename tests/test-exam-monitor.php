<?php
/** Run with php tests/test-exam-monitor.php (pdo_sqlite). */
if (PHP_SAPI !== 'cli') exit;
ob_start();
require __DIR__ . '/test-direct-practice.php';
ob_end_clean();
foreach (['audit','monitor','ajax'] as $module) require dirname(__DIR__) . '/includes/class-exam-' . $module . '.php';

function current_user_can($cap) { global $supervisor; return $supervisor && $cap === 'manage_options'; }
function is_user_logged_in() { return true; }
function check_ajax_referer(...$args) { global $nonce_valid; return $nonce_valid; }
function wp_send_json_error($data, $status = 200) { throw new RuntimeException($data['message'], $status); }
function wp_send_json_success($data) { throw new RuntimeException(json_encode($data), 200); }
function ajax_monitor($method, $input, $code) {
    $_POST = $input;
    try {
        Olama_Exam_Ajax::$method();
    } catch (RuntimeException $e) {
        check_lifecycle($e->getCode() === $code, $method . ' unexpected response: ' . $e->getMessage());
        return json_decode($e->getMessage(), true);
    }
    check_lifecycle(false, 'Missing AJAX response.');
}

$wpdb = new Practice_DB();
$wpdb->exam(40, 'active');
$wpdb->db->exec("ALTER TABLE wp_olama_exam_exams ADD COLUMN academic_year_id INTEGER DEFAULT 5;
    ALTER TABLE wp_olama_students ADD COLUMN id INTEGER;
    UPDATE wp_olama_students SET id=1;
    INSERT INTO wp_olama_students VALUES ('S2','Waiting',2), ('S3','Inactive',3), ('S4','Former',4);
    CREATE TABLE wp_olama_student_enrollment (student_id INTEGER, section_id INTEGER, academic_year_id INTEGER, status TEXT);
    INSERT INTO wp_olama_student_enrollment VALUES (1,10,5,'active'),(2,10,5,'active'),(3,10,5,'inactive'),(4,10,4,'active');
    UPDATE wp_olama_exam_exams SET section_id=10, show_results=0, duration_minutes=5 WHERE id=40;
    CREATE TABLE wp_olama_exam_audit (id INTEGER PRIMARY KEY, occurred_at TEXT, actor_id INTEGER, event_name TEXT,
        exam_type TEXT, exam_id INTEGER, attempt_id INTEGER, question_id INTEGER, old_value TEXT, new_value TEXT);
    CREATE TABLE wp_olama_exam_essay_grades (attempt_id INTEGER, question_id INTEGER, score REAL);
    CREATE TABLE wp_oee_acceptance_tests (id INTEGER, title TEXT, duration_min INTEGER, status TEXT, expires_at TEXT);
    INSERT INTO wp_oee_acceptance_tests VALUES (40,'Job',30,'active',NULL);
    CREATE TABLE wp_oee_student_tests AS SELECT * FROM wp_oee_acceptance_tests");
$test_now = '2026-10-31 12:00:00';
$base = ['exam_type'=>'school','exam_id'=>40];
$supervisor = false;
$nonce_valid = true;
ajax_monitor('handle_monitor', $base, 403);
$supervisor = true;
$nonce_valid = false;
ajax_monitor('handle_monitor', $base, 403);
$nonce_valid = true;
$start = Olama_Exam_Engine::start_exam(40, 'S1', false, false, 'school');
$id = $start['attempt_id'];
$attempt = ['attempt_id'=>$id] + $base;
foreach (['acceptance','student_acceptance','school'] as $type) {
    $wpdb->insert('wp_olama_exam_attempts', ['exam_id'=>40,'student_uid'=>'secret','exam_type'=>$type,'started_at'=>$test_now,
        'is_preview'=>(int) ($type === 'school'), 'question_count'=>4]);
}
$supervisor = false;
ajax_monitor('handle_heartbeat', ['attempt_id'=>$id,'student_uid'=>'S2'], 403);
$ping = ajax_monitor('handle_heartbeat', ['attempt_id'=>$id,'student_uid'=>'S1','answered'=>20,'save_issue'=>1], 200);
check_lifecycle($ping['remaining_seconds'] === 300, 'Heartbeat returned wrong deadline.');
$supervisor = true;
$rows = ajax_monitor('handle_monitor', $base, 200)['students'];
check_lifecycle(count($rows) === 2 && $rows[1]['status'] === 'absent', 'Enrollment scope or preview isolation failed.');
check_lifecycle($rows[0]['issue'] && $rows[0]['progress'] === 1 && $rows[0]['saved_count'] === 0, 'Live progress should be bounded and independent of saved answers.');
check_lifecycle(!preg_match('/student_uid|answers_json|save_token|snapshot|secret/', json_encode($rows)), 'Sensitive data in monitor.');
$test_now = '2026-10-31 12:01:31';
check_lifecycle(Olama_Exam_Monitor::request($base)['students'][0]['status'] === 'away', 'Missing stale heartbeat warning.');
Olama_Exam_Engine::autosave($id, '{"101":false}');
$row = Olama_Exam_Monitor::request($base)['students'][0];
check_lifecycle(!$row['issue'] && $row['saved_count'] === 1 && $row['saved'] === 0 && $row['status'] === 'online', 'Successful save must clear warning and count false.');
$extend = ['operation'=>'extend','minutes'=>5,'revision'=>0] + $attempt;
foreach ([['minutes'=>0],['minutes'=>181],['minutes'=>'1.5'],['exam_type'=>'acceptance'],['attempt_id'=>$wpdb->insert_id]] as $invalid) {
    check_lifecycle(is_wp_error(Olama_Exam_Monitor::request($invalid + $extend)), 'Invalid intervention accepted.');
}
check_lifecycle(Olama_Exam_Monitor::request($extend)['deadline'] === '2026-10-31 12:10:00', 'Extension must add to remaining time.');
check_lifecycle(is_wp_error(Olama_Exam_Monitor::request($extend)), 'Duplicate extension applied.');
$test_now = '2026-10-31 12:05:00';
$timer = Olama_Exam_Engine::submit($id, '{"101":true}', '', '', 0);
check_lifecycle(!empty($timer['time_extended']) && $timer['remaining_seconds'] === 300, 'Last-second extension must stop stale timeout.');
$test_now = '2026-10-31 12:06:00';
check_lifecycle(Olama_Exam_Engine::resume_exam($id)['remaining_seconds'] === 240, 'Resume lost extension.');
check_lifecycle(!is_wp_error(Olama_Exam_Engine::autosave($id, '{"101":true}')), 'Extended save rejected.');
Olama_Exam_Engine::submit($id, '{"101":true}');
check_lifecycle(Olama_Exam_Monitor::request($base)['students'][0]['status'] === 'submitted', 'Missing submission status.');
check_lifecycle((int) Olama_Exam_Engine::get_attempt($id)->duration_seconds === 360, 'Incorrect saved session duration.');
check_lifecycle(Olama_Exam_Engine::format_duration((object) ['started_at'=>'2026-10-30 23:59:59', 'submitted_at'=>'2026-10-31 00:01:00']) === '00:01:01', 'Legacy duration failed across midnight.');
$reopen = ['operation'=>'reopen','revision'=>1] + $extend;
$wpdb->db->exec("INSERT INTO wp_olama_exam_essay_grades VALUES ($id,101,1)");
check_lifecycle(is_wp_error(Olama_Exam_Monitor::request($reopen)), 'Manually graded attempt reopened.');
$wpdb->db->exec("DELETE FROM wp_olama_exam_essay_grades; UPDATE wp_olama_exam_exams SET show_results=1 WHERE id=40");
check_lifecycle(is_wp_error(Olama_Exam_Monitor::request($reopen)), 'Published result reopened.');
$wpdb->db->exec("UPDATE wp_olama_exam_exams SET show_results=0 WHERE id=40");
check_lifecycle(Olama_Exam_Monitor::request($reopen)['deadline'] === '2026-10-31 12:11:00', 'Reopen should grant exactly five minutes.');
check_lifecycle(Olama_Exam_Engine::get_attempt($id)->duration_seconds === null, 'Reopened attempt retained duration.');
$resumed = Olama_Exam_Engine::start_exam(40, 'S1', false, false, 'school');
check_lifecycle($resumed['answers'][101] === true && $resumed['remaining_seconds'] === 300 && $resumed['attempt_id'] === $id, 'Reopening lost answers or consumed a new attempt.');
check_lifecycle(is_wp_error(Olama_Exam_Engine::submit($id, '{"101":false}')), 'Old tab overwrote reopened attempt.');
$history = Olama_Exam_Monitor::request(['operation'=>'history'] + $attempt);
check_lifecycle(count($history['attempts']) === 1 && array_column($history['events'], 'event_name') === ['attempt_reopened','submitted','time_extended','started'], 'Incomplete history.');
$test_now = '2026-10-31 12:11:31';
check_lifecycle(is_wp_error(Olama_Exam_Engine::autosave($id, '{}', $resumed['save_token'], str_repeat('b',32))), 'Extended deadline ignored.');
Olama_Exam_Engine::submit($id, '{}', $resumed['save_token']);
check_lifecycle(Olama_Exam_Engine::get_attempt($id)->score == 1, 'Timeout did not preserve saved answers.');
foreach (['acceptance','student_acceptance'] as $type) {
    $applicants = Olama_Exam_Monitor::request(['exam_type'=>$type] + $base)['students'];
    check_lifecycle(count($applicants) === 1 && $applicants[0]['total'] === 4 && $applicants[0]['remaining'] === 1109, 'Acceptance catalog collision.');
}
$wpdb->db->exec("UPDATE wp_olama_exam_exams SET exam_type='direct' WHERE id=40");
check_lifecycle(is_wp_error(Olama_Exam_Monitor::request(['revision'=>2] + $reopen)), 'Untimed practice reopened.');
echo "Monitoring access, roster, progress, deadlines, history and interventions passed.\n";
