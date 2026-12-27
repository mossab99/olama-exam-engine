<?php
if (!defined('ABSPATH')) {
    exit;
}

/** Keep only identifiers and changes to marks or status. Never store answer payloads. */
class Olama_Exam_Audit
{
    private const EVENTS = array(
        'time_extended' => 'Time extended',
        'attempt_reopened' => 'Attempt reopened',
        'started' => 'Attempt started',
        'submitted' => 'Attempt submitted',
        'timed_out' => 'Time expired',
        'grading_deferred' => 'Grading deferred',
        'grade_recovered' => 'Grade recovered',
        'recovery_deferred' => 'Recovery deferred',
        'essay_graded' => 'Essay graded',
        'status_changed' => 'Exam status changed',
    );

    public static function record($event, $attempt, $question_id = 0, $old = null, $new = null)
    {
        global $wpdb;
        if (!isset(self::EVENTS[$event]) || !empty($attempt->is_preview)) {
            return false;
        }
        try {
            $saved = $wpdb->insert($wpdb->prefix . 'olama_exam_audit', array(
                'occurred_at' => current_time('mysql'),
                'actor_id' => get_current_user_id(),
                'event_name' => $event,
                'exam_type' => $attempt->exam_type,
                'exam_id' => (int) $attempt->exam_id,
                'attempt_id' => (int) ($attempt->id ?? 0),
                'question_id' => (int) $question_id,
                'old_value' => $old,
                'new_value' => $new,
            ));
        } catch (Throwable $error) {
            $saved = false;
        }
        if (!$saved) {
            error_log('Olama Exam: could not record audit event ' . $event);
        }
        return (bool) $saved;
    }

    public static function render()
    {
        global $wpdb;
        if (!current_user_can('manage_options') && !current_user_can('olama_page_exam_audit')) {
            wp_die(olama_exam_translate('Access Denied'));
        }
        $attempt = absint($_GET['attempt_id'] ?? 0);
        $page = max(1, absint($_GET['paged'] ?? 1));
        $where = $attempt ? $wpdb->prepare(' WHERE attempt_id = %d', $attempt) : '';
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}olama_exam_audit{$where} ORDER BY id DESC LIMIT 51 OFFSET %d",
            ($page - 1) * 50
        ));
        if (!is_array($rows) || !empty($wpdb->last_error)) {
            wp_die(olama_exam_translate('Could not read exam history.'));
        }
        ?>
        <div class="wrap">
            <h1><?php echo esc_html(olama_exam_translate('Exam audit log')); ?></h1>
            <form method="get">
                <input type="hidden" name="page" value="olama-exam-audit">
                <label><?php echo esc_html(olama_exam_translate('Attempt ID')); ?>
                    <input type="number" min="1" name="attempt_id" value="<?php echo esc_attr($attempt ?: ''); ?>">
                </label>
                <?php submit_button(olama_exam_translate('Filter'), 'secondary', 'filter', false); ?>
            </form>
            <table class="widefat striped">
                <thead><tr>
                <?php foreach (array('Time', 'Event', 'User ID', 'Exam', 'Attempt ID', 'Question ID', 'Previous value', 'New value') as $label): ?>
                    <th><?php echo esc_html(olama_exam_translate($label)); ?></th>
                <?php endforeach; ?>
                </tr></thead>
                <tbody>
                <?php foreach (array_slice($rows, 0, 50) as $row): ?>
                    <tr>
                    <?php foreach (array($row->occurred_at, olama_exam_translate(self::EVENTS[$row->event_name] ?? $row->event_name),
                        $row->actor_id ?: '—', $row->exam_type . ' #' . $row->exam_id, $row->attempt_id ?: '—',
                        $row->question_id ?: '—', $row->old_value ?? '—', $row->new_value ?? '—') as $value): ?>
                        <td><?php echo esc_html($value); ?></td>
                    <?php endforeach; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php
            $base = admin_url('admin.php?page=olama-exam-audit&attempt_id=' . $attempt . '&paged=');
            if ($page > 1) {
                echo '<a class="button" href="' . esc_url($base . ($page - 1)) . '">' . esc_html(olama_exam_translate('Previous')) . '</a>';
            }
            if (count($rows) > 50) {
                echo '<a class="button" href="' . esc_url($base . ($page + 1)) . '">' . esc_html(olama_exam_translate('Next')) . '</a>';
            }
            ?>
        </div>
        <?php
    }
}
