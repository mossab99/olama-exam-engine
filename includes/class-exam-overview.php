<?php
if (!defined('ABSPATH')) exit;

/** Supervisor-only summary. Shared cache contains no names, student IDs or answers. */
class Olama_Exam_Overview
{
    const CACHE = 'oee_live_overview_v1';

    public static function load()
    {
        global $wpdb;
        $data = get_transient(self::CACHE);
        if (!$data || time() - $data['generated'] >= 15) {
            // Only one dashboard assembles the next sample. Other tabs can use the previous one.
            $lock = 'oee_monitor_' . md5($wpdb->prefix);
            if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock)) === 1) {
                try {
                    $data = self::build();
                    if (is_wp_error($data)) return $data;
                    set_transient(self::CACHE, $data, 45);
                } finally {
                    $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
                }
            } elseif (!$data) {
                return new WP_Error('busy', 'جارٍ إعداد الملخص، ستتم إعادة المحاولة تلقائياً.');
            }
        }
        if (current_user_can('olama_access_tools') || current_user_can('manage_options')) {
            $data['performance'] = self::performance();
        }
        return $data;
    }

    private static function card($row, $type, $group)
    {
        return array('id' => (int) $row->id, 'type' => $type, 'group' => $group, 'title' => $row->title,
            'start' => $row->start_time ?? null, 'end' => $row->end_time ?? null,
            'section' => $row->section_name ?? '', 'grade' => $row->grade_name ?? '',
            'subject' => $row->subject_name ?? '', 'enrolled' => null, 'started' => 0,
            'online' => 0, 'submitted' => 0, 'away' => 0, 'expired' => 0, 'issues' => 0, 'attention' => 0);
    }

    private static function count_attempt(&$card, $row, $now)
    {
        $card['started']++;
        if ($row->submitted_at) {
            $card['submitted']++;
            return;
        }
        $deadline = Olama_Exam_Engine::deadline($row, $row);
        $away = $now - strtotime($row->last_seen_at ?: $row->started_at) > 90;
        $status = $deadline !== null && $deadline <= $now ? 'expired' : ($away ? 'away' : 'online');
        $card[$status]++;
        if ($row->save_issue) $card['issues']++;
        if ($row->save_issue || $status !== 'online') $card['attention']++;
    }

    private static function build()
    {
        global $wpdb;
        $now = current_time('timestamp');
        $stamp = current_time('mysql');
        $p = $wpdb->prefix;
        $live = $soon = $sections = $ids = array();
        $scheduled = $wpdb->get_results($wpdb->prepare(
            "SELECT e.id, e.title, e.start_time, e.end_time, e.section_id, e.academic_year_id, e.is_placement,
                    s.section_name, g.grade_name, sub.subject_name
             FROM {$p}olama_exam_exams e
             LEFT JOIN {$p}olama_sections s ON s.id=e.section_id
             LEFT JOIN {$p}olama_grades g ON g.id=s.grade_id
             LEFT JOIN {$p}olama_subjects sub ON sub.id=e.subject_id
             WHERE e.status='active' AND e.exam_type <> 'direct' AND e.start_time <= %s
               AND e.end_time > %s AND e.end_time > e.start_time ORDER BY e.start_time,e.id",
            gmdate('Y-m-d H:i:s', $now + 3600), $stamp
        ));
        if ($wpdb->last_error) return self::error();
        foreach ($scheduled as $exam) {
            $key = 'school:' . $exam->id;
            $card = self::card($exam, 'school', 'scheduled');
            if (!$exam->is_placement && $exam->section_id) {
                $sections[$key] = array((int) $exam->section_id, (int) $exam->academic_year_id);
            }
            if ($exam->start_time > $stamp) {
                $card['minutes'] = (int) ceil((strtotime($exam->start_time) - $now) / 60);
                $soon[$key] = $card;
            } else {
                $live[$key] = $card;
                $ids[] = (int) $exam->id;
            }
        }
        if ($sections) {
            $counts = self::enrollment($sections);
            if (is_wp_error($counts)) return $counts;
            foreach ($counts as $key => $number) {
                if (isset($live[$key])) $live[$key]['enrolled'] = $number;
                else $soon[$key]['enrolled'] = $number;
            }
        }
        $in = $ids ? implode(',', $ids) : '0';
        if ($ids) {
            // Retakes count once per student. No snapshot or answer data is read.
            $rows = $wpdb->get_results("SELECT a.exam_id, a.started_at, a.last_seen_at, a.submitted_at,
                    a.deadline_override, a.save_issue, e.duration_minutes, e.exam_type
                FROM (SELECT MAX(id) latest FROM {$p}olama_exam_attempts
                      WHERE exam_type='school' AND is_preview=0 AND exam_id IN ($in)
                      GROUP BY exam_id,student_uid) l
                JOIN {$p}olama_exam_attempts a ON a.id=l.latest
                JOIN {$p}olama_exam_exams e ON e.id=a.exam_id");
            if ($wpdb->last_error) return self::error();
            foreach ($rows as $row) self::count_attempt($live['school:' . $row->exam_id], $row, $now);
        }

        // Independent catalogs have overlapping IDs. Only open, still-running attempts qualify
        // outside the scheduled window. Untimed practice needs a recent browser signal.
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT a.exam_id id, a.exam_type catalog, a.started_at, a.last_seen_at, a.submitted_at,
                    a.deadline_override, a.save_issue, e.exam_type,
                    COALESCE(e.title,j.title,t.title) title,
                    COALESCE(e.duration_minutes,j.duration_min,t.duration_min) duration_minutes
             FROM {$p}olama_exam_attempts a
             LEFT JOIN {$p}olama_exam_exams e ON a.exam_type='school' AND e.id=a.exam_id
             LEFT JOIN {$p}oee_acceptance_tests j ON a.exam_type='acceptance' AND j.id=a.exam_id
             LEFT JOIN {$p}oee_student_tests t ON a.exam_type='student_acceptance' AND t.id=a.exam_id
             WHERE a.submitted_at IS NULL AND a.is_preview=0 AND (
               (e.status IN ('active','closed') AND e.id NOT IN ($in) AND
                ((e.exam_type='direct' AND COALESCE(a.last_seen_at,a.started_at) >= %s)
                 OR (e.exam_type <> 'direct' AND e.start_time <= %s AND e.end_time <= %s)))
               OR j.status='active' OR t.status='active')
               AND (e.exam_type='direct' OR a.deadline_override > %s OR
                    (a.deadline_override IS NULL AND UNIX_TIMESTAMP(a.started_at) +
                     COALESCE(e.duration_minutes,j.duration_min,t.duration_min)*60 > UNIX_TIMESTAMP(%s)))",
            gmdate('Y-m-d H:i:s', $now - 90), $stamp, $stamp, $stamp, $stamp
        ));
        if ($wpdb->last_error) return self::error();
        foreach ($rows as $row) {
            $key = $row->catalog . ':' . $row->id;
            $group = $row->catalog === 'school' ? ($row->exam_type === 'direct' ? 'practice' : 'overtime') : 'admission';
            if (!isset($live[$key])) $live[$key] = self::card($row, $row->catalog, $group);
            self::count_attempt($live[$key], $row, $now);
        }
        uasort($live, static function ($a, $b) {
            return ($b['issues'] <=> $a['issues']) ?: ($b['attention'] <=> $a['attention']) ?: ($a['id'] <=> $b['id']);
        });
        $events = $wpdb->get_results("SELECT occurred_at, event_name, exam_id, exam_type, attempt_id
            FROM {$p}olama_exam_audit ORDER BY id DESC LIMIT 10");
        if ($wpdb->last_error) return self::error();
        return array('live' => $live, 'soon' => array_values($soon), 'events' => $events,
            'time' => $stamp, 'generated' => time());
    }

    private static function enrollment($sections)
    {
        global $wpdb;
        $ids = array_unique(array_column($sections, 0));
        sort($ids);
        $cache = 'oee_section_counts_' . md5(implode(',', $ids));
        $counts = get_transient($cache);
        if ($counts === false) {
            $in = implode(',', $ids);
            $rows = $wpdb->get_results("SELECT section_id, academic_year_id, COUNT(DISTINCT student_id) n
                FROM {$wpdb->prefix}olama_student_enrollment WHERE section_id IN ($in) AND status='active'
                GROUP BY section_id,academic_year_id");
            if ($wpdb->last_error) return self::error();
            $counts = array();
            foreach ($rows as $row) $counts[$row->section_id][$row->academic_year_id] = (int) $row->n;
            set_transient($cache, $counts, 300);
        }
        $result = array();
        foreach ($sections as $key => list($section, $year)) {
            $years = $counts[$section] ?? array();
            $result[$key] = $year ? ($years[$year] ?? 0) : array_sum($years);
        }
        return $result;
    }

    private static function error()
    {
        return new WP_Error('read', 'تعذّر تحميل ملخص الاختبارات.');
    }

    private static function performance()
    {
        if (!class_exists('Olama_Operations')) return null;
        // Read the existing minute summary. Never start capture, call snapshot() or scan log rows.
        $cursor = (int) get_option('olama_ops_cursor', 0);
        $cached = get_transient('oee_ops_sample_v1');
        if (!$cached || $cached['cursor'] !== $cursor) {
            $history = get_option('olama_ops_history', array());
            $sample = is_array($history) ? end($history) : null;
            $sample = array_intersect_key((array) $sample, array_flip(array('time','host','signals','save_count',
                'save_ms','save_p95','confirmed','failed','write_errors','unknown_writes','sampled','errors','deadlocks','n')));
            set_transient('oee_ops_sample_v1', array('cursor' => $cursor, 'sample' => $sample), 60);
        } else {
            $sample = $cached['sample'];
        }
        if (empty($sample['time'])) return null;
        $age = time() - (int) $sample['time'];
        if ($age < 0 || $age > 180) return array('stale' => true, 'age' => $age);
        $safe = array_intersect_key($sample, array_flip(array('save_count','save_ms','save_p95','confirmed',
            'failed','write_errors','unknown_writes','sampled','errors','deadlocks','n')));
        $safe['age'] = $age;
        $host = $sample['host'] ?? array();
        if (!empty($host['time']) && abs(time() - $host['time']) <= 180) {
            $safe += array_intersect_key($host, array_flip(array('cpu','ram','cpu_pressure','queue')));
        }
        $safe['signals'] = array_values(array_intersect(array_keys($sample['signals'] ?? array()),
            array('slow','extreme','failed','sql_delay','burst')));
        return $safe;
    }
}
