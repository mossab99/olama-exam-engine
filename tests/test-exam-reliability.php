<?php
/** Run with php tests/test-exam-reliability.php (pdo_sqlite). */
if (PHP_SAPI !== 'cli') exit;
ob_start();
require __DIR__ . '/test-exam-integrity.php';
ob_end_clean();
require dirname(__DIR__) . '/includes/class-exam-audit.php';
require dirname(__DIR__) . '/includes/class-exam-db.php';

function current_user_can($cap) { global $admin; return $admin && $cap === 'manage_options'; }
function wp_die($message) { throw new RuntimeException($message); }
function submit_button(...$args) {}
function admin_url($path) { return '/wp-admin/' . $path; }
function esc_url($value) { return esc_html($value); }

check_lifecycle(in_array('olama_exam_audit', Olama_Exam_DB::get_tables(), true), 'Audit table missing from plugin tables.');
$wpdb->fail_essay = false;
$wpdb->db->exec("CREATE TABLE wp_olama_exam_audit (id INTEGER PRIMARY KEY, occurred_at TEXT, actor_id INTEGER,
    event_name TEXT, exam_type TEXT, exam_id INTEGER, attempt_id INTEGER, question_id INTEGER, old_value TEXT, new_value TEXT)");
$test_now = '2026-10-31 12:00:10';
$essay = integrity_attempt('school', [
    ['question_id'=>1,'question_text'=>'First','type'=>'essay','points'=>5],
    ['question_id'=>2,'question_text'=>'Second','type'=>'essay','points'=>5]
]);
$wpdb->fail_grade = true;
$receipt = Olama_Exam_Engine::submit($essay, '{"1":"Private response","2":"Also private"}');
check_lifecycle(!empty($receipt['grading_pending']), 'Should acknowledge durable submission after a grading failure.');
$lease = Olama_Exam_Engine::get_attempt($essay)->grade_due;
$failed = Olama_Exam_Grader::grade_essay($essay, 1, 4, 'Private comment');
check_lifecycle(is_wp_error($failed) && $failed->code === 'grading_update_failed', 'Expected attempt update failure.');
check_lifecycle(!$wpdb->get_var("SELECT COUNT(*) FROM wp_olama_exam_essay_grades WHERE attempt_id=$essay"), 'Essay insert must roll back with failed total.');
$wpdb->fail_grade = false;
$first = Olama_Exam_Grader::grade_essay($essay, 1, 4, 'Private comment');
check_lifecycle($first['result'] === 'pending' && $first['score'] == 4, 'Remaining essay must be pending.');
check_lifecycle(!Olama_Exam_Grader::recover_attempt($essay, $lease), 'An obsolete lease may not overwrite teacher marks.');
check_lifecycle(is_wp_error(Olama_Exam_Grader::grade($essay)), 'A delayed first grading pass must not overwrite a teacher.');
Olama_Exam_Grader::grade_essay($essay, 2, 3, '');
Olama_Exam_Grader::grade_essay($essay, 1, 0, 'Changed');
$events = $wpdb->get_results("SELECT * FROM wp_olama_exam_audit WHERE attempt_id=$essay ORDER BY id");
check_lifecycle(array_column($events, 'event_name') === ['submitted','grading_deferred','essay_graded','essay_graded','essay_graded'], 'Missing or duplicate audit entries.');
check_lifecycle($events[4]->old_value == 4 && $events[4]->new_value === '0' && $events[4]->actor_id == 1 && $events[4]->question_id == 1, 'Audit must preserve actor and change to zero.');
check_lifecycle(stripos(json_encode($events), 'private') === false, 'Audit must exclude answer and comment text.');

// A bad row must not prevent the rest of the batch from recovering.
$bad = integrity_attempt();
$good = integrity_attempt();
$wpdb->db->exec("UPDATE wp_olama_exam_attempts SET submitted_at='$test_now', grade_due='$test_now', score=0 WHERE id IN ($essay,$bad,$good);
    UPDATE wp_olama_exam_attempts SET questions_snapshot_json='broken' WHERE id=$bad;
    UPDATE wp_olama_exam_attempts SET answers_json='{\"1\":0}' WHERE id=$good");
Olama_Exam_Engine::recover_grades();
$recovered = Olama_Exam_Engine::get_attempt($essay);
check_lifecycle($recovered->grade_due === null && $recovered->score == 3 && $recovered->result === 'fail', 'Recovery discarded saved essay grades.');
check_lifecycle(Olama_Exam_Engine::get_attempt($bad)->grade_due > $test_now, 'Corrupt record must stay scheduled.');
check_lifecycle(Olama_Exam_Engine::get_attempt($good)->score == 1, 'Later attempt in batch did not recover.');
Olama_Exam_Engine::recover_grades();
check_lifecycle($wpdb->get_var("SELECT COUNT(*) FROM wp_olama_exam_audit WHERE event_name='grade_recovered'") == 2, 'Repeated cron must be idempotent.');
$preview = integrity_attempt();
$wpdb->db->exec("UPDATE wp_olama_exam_attempts SET is_preview=1 WHERE id=$preview");
Olama_Exam_Engine::submit($preview, '{"1":0}');
check_lifecycle(!$wpdb->get_var("SELECT COUNT(*) FROM wp_olama_exam_audit WHERE attempt_id=$preview"), 'Preview polluted the audit log.');
$broken = integrity_attempt();
$wpdb->db->exec("UPDATE wp_olama_exam_attempts SET questions_snapshot_json='broken', score=NULL WHERE id=$broken");
$pending = Olama_Exam_Engine::submit($broken);
check_lifecycle(!empty($pending['grading_pending']) && Olama_Exam_Engine::get_attempt($broken)->score === null, 'Unreadable questions must never be finalized as a zero.');
$wpdb->exam(41, 'active', '2026-11-01 00:00:00', '2026-10-01 00:00:00');
check_lifecycle(Olama_Exam_Manager::update_status(41, 'closed') === true, 'Could not close test exam.');
check_lifecycle($wpdb->get_var("SELECT COUNT(*) FROM wp_olama_exam_audit WHERE exam_id=41 AND event_name='status_changed' AND old_value='active' AND new_value='closed'") == 1, 'Status transition missing from audit.');
$admin = false;
try {
    Olama_Exam_Audit::render();
    check_lifecycle(false, 'Non-admin read audit log.');
} catch (RuntimeException $error) {
    check_lifecycle($error->getMessage() === 'Access Denied', 'Unexpected audit access error.');
}
$admin = true;
$_GET = ['attempt_id'=>$essay];
ob_start();
Olama_Exam_Audit::render();
$html = ob_get_clean();
check_lifecycle(strpos($html, 'Essay graded') !== false && strpos($html, 'Recovery deferred') === false, 'Audit filter did not isolate the attempt.');
echo "Atomic essay writes, grade recovery and audit checks passed.\n";
