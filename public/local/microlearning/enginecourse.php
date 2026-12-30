<?php
// This file is part of Moodle - http://moodle.org/

/**
 * Engine dashboard, one course (site administrators): unified population switcher
 * (Real / Simulated learners), pipeline stage stepper, readiness, promotion gate with
 * inline Train button, snapshots & maintenance, and recent jobs.
 *
 * @package    local_microlearning
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require('../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use local_microlearning\local\engine_client;

$courseid = required_param('id', PARAM_INT);
$action = optional_param('action', '', PARAM_ALPHA);
$population = optional_param('population', '', PARAM_ALPHAEXT);

admin_externalpage_setup('local_microlearning_engine', '', ['id' => $courseid],
    new moodle_url('/local/microlearning/enginecourse.php', ['id' => $courseid]));

$course = $DB->get_record('course', ['id' => $courseid], 'id, fullname, shortname');
$client = engine_client::configured() ? new engine_client(null, null, 15) : null;
$returnparams = array_filter(['id' => $courseid, 'population' => $population]);
$returnurl = new moodle_url('/local/microlearning/enginecourse.php', $returnparams);

if ($action !== '' && $client) {
    require_sesskey();
    if ($action === 'rebuild' && $course) {
        $task = new \local_microlearning\task\rebuild_course();
        $task->set_custom_data(['courseid' => $courseid]);
        \core\task\manager::queue_adhoc_task($task, true);
        redirect($returnurl, get_string('engine:rebuildqueued', 'local_microlearning'), null,
            \core\output\notification::NOTIFY_SUCCESS);
    } else if ($action === 'train') {
        try {
            $client->start_training($courseid, $population !== '' ? $population : null);
            redirect($returnurl, get_string('engine:trainingstarted', 'local_microlearning'), null,
                \core\output\notification::NOTIFY_SUCCESS);
        } catch (\moodle_exception $e) {
            redirect($returnurl, get_string('errorengine', 'local_microlearning', s($e->a ?? $e->getMessage())), null,
                \core\output\notification::NOTIFY_ERROR);
        }
    }
    redirect($returnurl);
}

$PAGE->navbar->add($course ? format_string($course->shortname) : (string) $courseid);
$title = get_string('enginecourse', 'local_microlearning',
    $course ? format_string($course->fullname) : get_string('engine:coursedeleted', 'local_microlearning'));
$PAGE->set_title($title);

$page = new \local_microlearning\output\engine_course($courseid, $course ?: null, $client, $population !== '' ? $population : null);

echo $OUTPUT->header();
echo $OUTPUT->heading($title);
echo $OUTPUT->render_from_template('local_microlearning/engine_course', $page->export_for_template($OUTPUT));
echo $OUTPUT->footer();
