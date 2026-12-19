<?php
/** Run with php tests/test-exam-overview.php (pdo_sqlite). */
if (PHP_SAPI !== 'cli') exit;
ob_start();
require __DIR__ . '/test-exam-monitor.php';
ob_end_clean();
require dirname(__DIR__) . '/includes/class-exam-overview.php';

$cache = $options = $reads = array();
function get_transient($key) { global $cache; return $cache[$key] ?? false; }
function set_transient($key, $value, $ttl) { global $cache; $cache[$key] = $value; }
function get_option($key, $default = null) {
    global $options, $reads;
    $reads[$key] = ($reads[$key] ?? 0) + 1;
    return $options[$key] ?? $default;
}
class Dashboard_DB extends Practice_DB {
    public $queries = array();
    public function get_results($sql) { $this->queries[] = $sql; return parent::get_results($sql); }
    public function get_var($sql) { $this->queries[] = $sql; return parent::get_var($sql); }
    public function get_row($sql) { $this->queries[] = $sql; return parent::get_row($sql); }
}
$fixture = $wpdb;
$wpdb = new Dashboard_DB();
$wpdb->db = $fixture->db;
$wpdb->db->sqliteCreateFunction('UNIX_TIMESTAMP', static function ($v) { return strtotime($v); });
$wpdb->db->exec("UPDATE wp_olama_exam_exams SET exam_type='exam' WHERE id=40;
    INSERT INTO wp_olama_sections VALUES (10,1,'Blue');
    INSERT INTO wp_olama_grades VALUES (1,'Grade 1');
    INSERT INTO wp_olama_subjects VALUES (10,'Math');
    UPDATE wp_olama_exam_exams SET subject_id=10 WHERE id=40");
$test_now = '2026-10-31 12:12:00';
$wpdb->exam(41,'active','2026-10-31 14:00:00','2026-10-31 13:12:00');
$wpdb->exam(42,'active','2026-10-31 14:00:00','2026-10-31 13:12:01');
$wpdb->exam(43,'draft');
$wpdb->exam(44,'closed','2026-10-31 12:10:00');
$wpdb->exam(45,'active');
$wpdb->exam(46,'active');
$wpdb->exam(47,'active','2026-10-31 12:12:00');
$wpdb->db->exec("UPDATE wp_olama_exam_exams SET exam_type='direct' WHERE id IN (45,46);
    INSERT INTO wp_olama_exam_attempts(exam_id,student_uid,started_at,last_seen_at,deadline_override,save_issue) VALUES
    (44,'S1','2026-10-31 10:00:00','$test_now','2026-10-31 12:15:00',0),
    (45,'S1','2026-10-31 10:00:00','$test_now',NULL,0),
    (46,'S2','2026-10-31 10:00:00','2026-10-31 12:10:29',NULL,0),
    (40,'S2','2026-10-31 12:10:00','2026-10-31 12:10:00',NULL,1)");
$overview = ['operation'=>'overview'];
$supervisor = false;
check_lifecycle(is_wp_error(Olama_Exam_Monitor::request($overview)) && !$wpdb->queries, 'Unauthorized dashboard queried data.');
$supervisor = true;
$first = Olama_Exam_Monitor::request($overview);
$cold = count($wpdb->queries);
check_lifecycle($cold === 7 && $first['performance'] === null, 'Expected five batched reads and two lock calls without Performance Monitor.');
check_lifecycle(count($first['live']) === 5 && $first['live'][0]['id'] === 40 && $first['live'][0]['type'] === 'school', 'Wrong order, stale practice, inactive or future exam in overview.');
$card = $first['live'][0];
check_lifecycle($card['started'] === 2 && $card['submitted'] === 1 && $card['issues'] === 1 && $card['away'] === 1 && $card['attention'] === 1 && $card['enrolled'] === 2 && $card['subject'] === 'Math', 'Wrong counts or duplicated issue.');
check_lifecycle(count($first['soon']) === 1 && $first['soon'][0]['id'] === 41 && $first['soon'][0]['minutes'] === 60, 'Upcoming window wrong.');
check_lifecycle(in_array('practice',array_column($first['live'],'group')) && in_array('overtime',array_column($first['live'],'group')), 'Live practice or time extension missing.');
check_lifecycle(!preg_match('/answers_json|snapshot_json|olama_performance_logs|student_name/',implode(' ',$wpdb->queries)), 'Unnecessary private data read.');
check_lifecycle(!isset($first['students']) && strpos(json_encode($first),'S1') === false, 'Student details leaked into overview.');
$wpdb->queries = [];
for ($i=0;$i<10;$i++) Olama_Exam_Monitor::request($overview);
check_lifecycle(!$wpdb->queries, 'Cached summary repeated dashboard queries.');
$detail = Olama_Exam_Monitor::request(['selected'=>'school:44'] + $overview);
check_lifecycle(count($detail['students']) === 1 && !$detail['students'][0]['action'], 'Extension must remain visible after closure.');
if (!class_exists('Olama_Operations')) {
    class Olama_Operations {
        public static function snapshot() { throw new RuntimeException('Must never start another snapshot'); }
    }
}
$options['olama_ops_cursor'] = time();
$options['olama_ops_history'] = [['time'=>time()-10,'host'=>['time'=>time(),'cpu'=>81,'private'=>'secret'],
    'signals'=>['slow'=>['count'=>2]],'save_p95'=>3200,'top'=>['secret'],'write_errors'=>1]];
$metrics = Olama_Exam_Monitor::request($overview)['performance'];
check_lifecycle($metrics['cpu'] === 81 && $metrics['save_p95'] === 3200 && $metrics['signals'] === ['slow'] && strpos(json_encode($metrics),'secret') === false, 'Monitor summary must use only permitted fields.');
Olama_Exam_Monitor::request($overview);
check_lifecycle($reads['olama_ops_history'] === 1, 'Repeated monitor history read.');
$options['olama_ops_cursor']++;
$options['olama_ops_history'][0]['time'] = time()-181;
$stale = Olama_Exam_Monitor::request($overview)['performance'];
check_lifecycle($stale['stale'] && !isset($stale['cpu']), 'Stale sample presented as live.');
for ($i=100;$i<200;$i++) $wpdb->exam($i,'active');
$cache = $wpdb->queries = [];
$many = Olama_Exam_Monitor::request($overview);
check_lifecycle(count($many['live'])===105 && count($wpdb->queries)===$cold, 'Adding 100 exams increased query count.');
$test_now='2026-10-31 13:12:00';
$cache = [];
$next = Olama_Exam_Monitor::request($overview);
check_lifecycle(array_column($next['live'],'id') === [41] && $next['soon'][0]['id'] === 42, 'Clock transition or expiry failed.');
echo "Schedule, admission, practice, extra time, scope, performance cache and constant query count passed.\n";
