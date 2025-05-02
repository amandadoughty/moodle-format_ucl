<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace format_ucl;


use completion_info;
use context_course;
use local_assess_type\assess_type;
use moodle_url;
use stdClass;


require_once($CFG->libdir.'/gradelib.php');
require_once($CFG->dirroot.'/grade/querylib.php');

/**
 * Assessment data for a course.
 *
 * @package    format_ucl
 * @copyright  2024 onwards University College London {@link https://www.ucl.ac.uk/}
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @author     Stuart Lamour <s.lamour@ucl.ac.uk>
 */
class assessments {

    /**
     * Return summative assessments data for a course.
     *
     *
     */
    public static function get_assessments(): string {
        global $COURSE, $USER, $OUTPUT;

        // Check we have summative assessments.
        if ($summative = assess_type::get_assess_type_records_by_courseid($COURSE->id, "1")) {
            $modinfo = get_fast_modinfo($COURSE->id, $USER->id);
            $mods = $modinfo->get_cms();
            // Mod ids array to check cmid exists.
            $cmids = [];
            foreach ($mods as $mod) {
                $cmids[] = $mod->id;
            }

            $context = context_course::instance($COURSE->id);
            $canedit = has_capability('moodle/course:update', $context);

            $template = new stdClass();
            $template->assessments = [];

            // Staff of learner display for template.
            $template->staff = $canedit;
            if (!$template->staff) {
                $template->learner = true;
                $completioninfo = new completion_info($COURSE);
            }

            foreach ($summative as $assess) {

                // Check this is a course mod.
                if ($assess->cmid != 0) {
                    // Skip mods where cmid is not in the course.
                    if (!in_array($assess->cmid, $cmids)) {
                        continue;
                    }

                    $cmid = $assess->cmid;
                    $mod = $modinfo->get_cm($cmid);

                    // Check mod is visible.
                    if ($mod->uservisible) {

                        // Due date field.
                        $duedatefield = self::get_due_date_field($mod->modname);

                        // Check mod has a due date.
                        if (isset($mod->customdata[$duedatefield])) {
                            $assess = new stdClass;
                            // Duedate.
                            $assess->duedate = $mod->customdata[$duedatefield];
                            $assess->feedbackduedate = strtotime("+ 2 weeks", $assess->duedate); // TODO - use feedback due function.
                            $assess->url = new moodle_url('/mod/'. $mod->modname. '/view.php', [ 'id' => $cmid]);
                            $assess->name = $mod->name;
                            $assess->hiddenfromstudents = !$mod->visible;
                            $assess->icon = $mod->get_icon_url()->out(false);

                            // Staff data.
                            if ($canedit) {
                                // Are there submitted assessments?.
                                $assess->submittedcount = self::get_submitted_number($mod);
                                if ($assess->submittedcount) {
                                    $assess->markedcount = self::get_marked_number($mod);
                                    // Number that require marking.
                                    $assess->requiremarking = $assess->submittedcount - $assess->markedcount;
                                    // Overdue flag.
                                    if ($assess->requiremarking) {
                                        if (time() > $assess->feedbackduedate) {
                                            $assess->markoverdue = true;
                                        }
                                        // TODO - marking url?
                                        // For assignment /mod/assign/view.php?id=145&action=grader will show first ungraded.

                                    }
                                }
                            }

                            // Student data.
                            if (!$canedit) {
                                // Get student completion data.
                                $assess->done = self::get_cm_completion($mod, $completioninfo);
                                $assess->feedbackreleased = self::get_cm_feedback($mod);
                            }

                            // Format dates.
                            $assess->duedate = date('jS M y · g:ia', $assess->duedate);
                            $assess->feedbackduedate = date('jS M y · g:ia', $assess->feedbackduedate);

                            $template->assessments[] = $assess;
                        }
                    }
                }
            }

            // Return html.
            // TODO - return data.
            return $OUTPUT->render_from_template('format_ucl/assessment/assessments', $template);

        }
        // No summative assessments.
        return '';
    }

    /**
     * Return duedate field for a modname.
     *
     * @param string $modname
     *
     */
    public static function get_due_date_field(string $modname): string {
        switch ($modname) {
            case 'assign':
                return 'duedate';
            case 'quiz':
                return 'timeclose';
            case 'workshop':
                return 'assessmentend';
            default:
                return 'notset'; // This will never exist.
        }

    }

    /**
     * Return count of finalgrades from grade_grades for a mod.
     *
     * @param \cm_info $mod
     *
     */
    public static function get_marked_number(\cm_info $mod): int {
        global $DB;
        // Use gradelib to get itemid for $mod.
        $gradeitems = grade_get_grade_items_for_activity($mod, true);
        foreach ($gradeitems as $gi) {
            $itemid = $gi->id;
        }

        $params = ['itemid' => $itemid];
        $sql = "SELECT id
                FROM {grade_grades}
                WHERE itemid = :itemid
                AND finalgrade IS NOT NULL";
        $result = $DB->get_records_sql($sql, $params);
        return count($result);
    }

    /**
     * Return count of submissions for a mod.
     *
     * @param \cm_info $mod
     *
     */
    public static function get_submitted_number(\cm_info $mod): int {
        global $DB;
        // TODO - Currently db call per mod.
        // Should be optimised so:
        // We get all the mods to output in main function.
        // We make a single call per mod type.
        // Then this fuction would be returning the data from those arrays.
        switch ($mod->modname) {
            case 'assign':
                $params = ['assignment' => $mod->instance];
                $sql = "SELECT id
                    FROM {assign_submission}
                    WHERE assignment = :assignment
                    AND status = 'submitted'";
                break;

            case 'quiz':
                $params = ['quiz' => $mod->instance];
                $sql = "SELECT id
                        FROM {quiz_attempts}
                        WHERE quiz = :quiz
                        AND state = 'finished'";
                break;

            default:
                return 0; // Will this ever happen?
        }

        $result = $DB->get_records_sql($sql, $params);
        return count($result);
    }

    /**
     * Return user completed status for a mod.
     *
     * @param \cm_info $cmid
     * @param $completioninfo
     *
     */
    public static function get_cm_completion(\cm_info $mod, \completion_info $completioninfo): int {
        if ($completioninfo->is_enabled($mod) != COMPLETION_TRACKING_NONE) {
            $completiondata = $completioninfo->get_data($mod, true);
            if ($completiondata->completionstate == COMPLETION_COMPLETE ||
                $completiondata->completionstate == COMPLETION_COMPLETE_PASS) {
                return 1;
            }
        }
        return 0;
    }


    /**
     * Return user feedback status for a mod.
     *
     * /@param \cm_info $mod
     *
     */
    public static function get_cm_feedback(\cm_info $mod) {
        global $USER, $DB;

        $gradeitems = grade_get_grade_items_for_activity($mod, true);
        foreach ($gradeitems as $gi) {
            $itemid = $gi->id;
        }

        $params = [
            'itemid' => $itemid,
            'userid' => $USER->id,
            ];
        $sql = "SELECT id
                FROM {grade_grades}
                WHERE itemid = :itemid
                AND userid = :userid
                AND finalgrade IS NOT NULL";
        $result = $DB->get_records_sql($sql, $params);
        return count($result);

    }
}