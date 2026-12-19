<?php
/** Run with php tests/test-exam-integrity.php (pdo_sqlite). */
if (PHP_SAPI !== 'cli') exit;
ob_start();
require __DIR__ . '/test-direct-practice.php';
ob_end_clean();
require dirname(__DIR__) . '/includes/class-exam-shortcodes.php';

function esc_html($text) { return htmlspecialchars((string) $text); }
function esc_attr($text) { return esc_html($text); }
function wp_kses_post($text) { return $text; }
function add_shortcode($name, $callback) {}
class Olama_Exam_Ajax {
    public static function can_manage_exams() { return false; }
}
class OEE_Acceptance_Tests {
    public static function get($id) { return (object) ['duration_min'=>1, 'pass_score_pct'=>50]; }
}
class OEE_Student_Tests extends OEE_Acceptance_Tests {}
class Integrity_DB extends Practice_DB {
    public $fail_essay = false;
    public function insert($table, $fields) {
        if ($this->fail_essay && $table === 'wp_olama_exam_essay_grades') return false;
        return parent::insert($table, $fields);
    }
    public function update($table, $fields, $where) {
        if ($this->fail_essay && $table === 'wp_olama_exam_essay_grades') return false;
        return parent::update($table, $fields, $where);
    }
}
$wpdb = new Integrity_DB();
$wpdb->exam(30, 'active', '2026-11-01 00:00:00', '2026-10-01 00:00:00');
$wpdb->db->exec("UPDATE wp_olama_exam_exams SET duration_minutes=1 WHERE id=30;
    CREATE TABLE wp_olama_exam_essay_grades (id INTEGER PRIMARY KEY, attempt_id INTEGER, question_id INTEGER,
    score REAL, max_score REAL, teacher_comment TEXT, graded_by INTEGER, graded_at TEXT)");
$test_now = '2026-10-31 12:01:30';
function integrity_attempt($type = 'school', $questions = null) {
    global $wpdb;
    $questions = $questions ?? [['question_id'=>1, 'question_text'=>'Select', 'type'=>'mcq',
        'answers'=>['choices'=>['First','Second']], 'correct'=>['correct'=>0,'correct_text'=>'KEY_TEXT'],
        'explanation'=>'KEY_REASON', 'points'=>1]];
    $wpdb->insert('wp_olama_exam_attempts', ['exam_id'=>30, 'exam_type'=>$type, 'student_uid'=>'S1',
        'started_at'=>'2026-10-31 12:00:00', 'questions_snapshot_json'=>json_encode($questions), 'answers_json'=>'{}']);
    return $wpdb->insert_id;
}
$review = new ReflectionMethod(Olama_Exam_Shortcodes::class, 'render_results');
$shortcodes = new Olama_Exam_Shortcodes();
foreach (['school','acceptance','student_acceptance'] as $type) {
    $test_now = '2026-10-31 12:01:30';
    $id = integrity_attempt($type);
    $token = str_repeat('a', 32);
    check_lifecycle(!is_wp_error(Olama_Exam_Engine::autosave($id, '{"1":1}', '', $token)), 'Grace boundary must allow saving.');
    $stale = Olama_Exam_Engine::autosave($id, '{"1":0}', '', str_repeat('b', 32));
    check_lifecycle(is_wp_error($stale) && $stale->code === 'save_conflict', 'Valid stale autosave must reach the token check.');
    $stale = Olama_Exam_Engine::submit($id, '{"1":0}', '', str_repeat('b', 32));
    check_lifecycle(is_wp_error($stale) && $stale->code === 'submit_failed', 'Valid stale submission must reach the token check.');
    $test_now = '2026-10-31 12:01:31';
    $late = Olama_Exam_Engine::autosave($id, '{"1":0}', $token, str_repeat('b', 32));
    check_lifecycle(is_wp_error($late) && $late->code === 'time_expired', 'Late autosave must be refused.');
    $result = Olama_Exam_Engine::submit($id, '{"1":0}', $token);
    $row = Olama_Exam_Engine::get_attempt($id);
    check_lifecycle($row->answers_json === '{"1":1}' && $row->submit_type === 'auto_timeout' && $result['score'] == 0, 'Timeout must grade the saved version.');
    check_lifecycle(!empty(Olama_Exam_Engine::submit($id, '{"1":0}', $token)['already_received']), 'Timeout retry must receive a receipt.');
    check_lifecycle(isset($result['details'][0]) && !array_intersect(['correct_answer','explanation'], array_keys($result['details'][0])), 'Hidden keys must be absent from results.');
    if ($type === 'school') {
        $html = $review->invoke($shortcodes, $id);
        check_lifecycle(strpos($html, 'Select') !== false && strpos($html, 'KEY_') === false, 'Review exposed a hidden key.');
        $wpdb->db->exec('UPDATE wp_olama_exam_exams SET show_correct_answers=1 WHERE id=30');
        $html = $review->invoke($shortcodes, $id);
        check_lifecycle(strpos($html, 'KEY_TEXT') !== false && strpos($html, 'KEY_REASON') !== false, 'Enabled review must show answers.');
    }
    $expired_id = integrity_attempt($type);
    Olama_Exam_Engine::resume_exam($expired_id);
    check_lifecycle(Olama_Exam_Engine::get_attempt($expired_id)->submit_type === 'auto_timeout', 'Expired resume must close the attempt.');
}
$test_now = '2026-10-31 12:01:30';
$id = integrity_attempt();
foreach (['bad', '0junk', -1, 2, false, [1], 0.5] as $bad) {
    $json = json_encode([1=>$bad]);
    check_lifecycle(is_wp_error(Olama_Exam_Engine::autosave($id, $json)) && is_wp_error(Olama_Exam_Engine::submit($id, $json)), 'Invalid choice persisted.');
    check_lifecycle(Olama_Exam_Grader::grade_question('mcq', $bad, ['correct'=>0], 5) === 0, 'Invalid choice earned points.');
}
$grade = Olama_Exam_Engine::submit($id, '{"1":"0","__flags":{}}');
check_lifecycle($grade['score'] == 1 && isset($grade['details'][0]['correct_answer']), 'Valid string index at cutoff must score.');
$id = integrity_attempt('school', [
    ['question_id'=>1,'question_text'=>'Short','type'=>'short','correct'=>['answers'=>['Text']]],
    ['question_id'=>2,'question_text'=>'Match','type'=>'matching','correct'=>['pairs'=>[['right'=>'B']]]],
    ['question_id'=>3,'question_text'=>'Order','type'=>'ordering','correct'=>['correct_order'=>['A','B']]],
    ['question_id'=>4,'question_text'=>'Fill','type'=>'fill_blank','correct'=>['answers'=>['X','Y']]],
    ['question_id'=>5,'question_text'=>'TF','type'=>'tf','correct'=>['correct'=>false]]
]);
$json = '{"1":" text ","2":["B"],"3":["A","B"],"4":["X",""],"5":"false","__flags":{"1":true}}';
check_lifecycle(!is_wp_error(Olama_Exam_Engine::autosave($id, $json)), 'Valid mixed answers must save.');
$grade = Olama_Exam_Engine::submit($id, $json);
check_lifecycle($grade['score'] == 4.5, 'Mixed answers must preserve partial marks and false answers.');
$wpdb->db->exec('UPDATE wp_olama_exam_exams SET show_results=0 WHERE id=30');
$hidden = Olama_Exam_Engine::submit(integrity_attempt(), '{"1":0}');
check_lifecycle($hidden['show_results'] === 0 && !isset($hidden['details']) && !isset($hidden['score']), 'Hidden results must remain private.');
$wpdb->db->exec('UPDATE wp_olama_exam_exams SET show_results=1 WHERE id=30');
foreach (['short','tf','matching','ordering','fill_blank'] as $type) {
    $id = integrity_attempt('school', [['question_id'=>1,'question_text'=>'Test','type'=>$type]]);
    check_lifecycle(is_wp_error(Olama_Exam_Engine::autosave($id, '{"1":[["x"]]}')) && is_wp_error(Olama_Exam_Engine::submit($id, '{"1":[["x"]]}')), 'Nested answer must be rejected.');
    check_lifecycle(Olama_Exam_Grader::grade_question($type, [['x']], ['answers'=>['x']], 1) === 0, 'Malformed historical answer must score zero.');
}
$id = integrity_attempt('school', [
    ['question_id'=>1,'question_text'=>'Essay','type'=>'essay','points'=>5],
    ['question_id'=>2,'question_text'=>'TF','type'=>'tf','correct'=>['correct'=>true]]
]);
Olama_Exam_Engine::autosave($id, '{"1":"Response","2":true}');
check_lifecycle(is_wp_error(Olama_Exam_Grader::grade_essay($id, 1, 1, '')), 'Active attempt cannot be graded.');
Olama_Exam_Engine::submit($id);
foreach ([-1,5.01,'bad',null,INF,NAN] as $score) {
    check_lifecycle(is_wp_error(Olama_Exam_Grader::grade_essay($id, 1, $score, '')), 'Invalid essay score accepted.');
}
check_lifecycle(is_wp_error(Olama_Exam_Grader::grade_essay($id, 2, 1, '')), 'Non-essay cannot be manually graded.');
$wpdb->fail_essay = true;
$failure = Olama_Exam_Grader::grade_essay($id, 1, 4, '');
check_lifecycle(is_wp_error($failure) && $failure->code === 'essay_save_failed' && Olama_Exam_Engine::get_attempt($id)->result === 'pending', 'Failed insert must leave grading pending.');
$wpdb->fail_essay = false;
$grade = Olama_Exam_Grader::grade_essay($id, 1, '4.25', '');
check_lifecycle($grade['score'] == 5.25 && $wpdb->get_var('SELECT max_score FROM wp_olama_exam_essay_grades') == 5, 'Essay maximum must come from snapshot.');
$wpdb->fail_essay = true;
$failure = Olama_Exam_Grader::grade_essay($id, 1, 0, '');
check_lifecycle(is_wp_error($failure) && $failure->code === 'essay_save_failed' && Olama_Exam_Engine::get_attempt($id)->score == 5.25, 'Failed update must retain prior total.');
foreach (['check_user.php','debug_user.php','debug_user.txt'] as $file) {
    check_lifecycle(!file_exists(dirname(__DIR__) . '/scratch/' . $file), 'Debug artifact in plugin.');
}
echo "Exam integrity checks passed.\n";
