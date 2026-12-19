<?php
/** Standalone implementation of the School subject API for the SQLite test data. */
if (!defined('ABSPATH')) exit;

class Olama_School_Subject {
    public static function get_by_grade($grade_id, $active_only = false) {
        global $wpdb;
        $active = $active_only ? ' AND c.is_active = 1 AND s.is_active = 1' : '';
        return $wpdb->get_results($wpdb->prepare(
            "SELECT s.id, c.subject_name, s.appear_in_student_gateway
             FROM wp_olama_subjects s JOIN wp_core_academic_grade_subjects c
               ON c.grade_id = s.core_grade_id AND c.subject_id = s.core_subject_id
              AND c.study_year = s.core_study_year
             WHERE s.grade_id = %d AND c.study_year = %s{$active}
             ORDER BY c.subject_name",
            $grade_id, Olama_School_Academic_Bridge::get_study_year()
        ));
    }

    public static function get_for_student_gateway($grade_id) {
        return array_filter(self::get_by_grade($grade_id, true), static function ($subject) {
            return !empty($subject->appear_in_student_gateway);
        });
    }
}
