<?php
// This file is part of Moodle - http://moodle.org/

/**
 * Engine dashboard, overview (site administrators): service status, course management,
 * jobs, and pending refresh requests.
 *
 * @package    local_microlearning
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require('../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use local_microlearning\local\engine_client;
use local_microlearning\local\importer;

admin_externalpage_setup('local_microlearning_engine');

$action = optional_param('action', '', PARAM_ALPHA);
$courseid = optional_param('courseid', 0, PARAM_INT);
$client = engine_client::configured() ? new engine_client(null, null, 15) : null;
$returnurl = new moodle_url('/local/microlearning/engine.php');

if ($action !== '' && $courseid > 1) {
    require_sesskey();
    if ($action === 'removecourse') {
        // Remove Moodle snapshots & refresh rows for this course.
        foreach ($DB->get_fieldset_select('local_microlearning_snapshot', 'id', 'courseid = ?', [$courseid]) as $sid) {
            importer::delete_snapshot((int) $sid);
        }
        $DB->delete_records('local_microlearning_refresh', ['courseid' => $courseid]);
        $note = "Removed course #{$courseid} data from Moodle.";
        if ($client) {
            try {
                $client->delete_workspace($courseid);
                $note = "Removed course #{$courseid} workspace and Moodle data.";
            } catch (\moodle_exception $e) {
                if (!str_contains((string) ($e->a ?? $e->getMessage()), 'HTTP 404')) {
                    redirect($returnurl, get_string('errorengine', 'local_microlearning', s($e->a ?? $e->getMessage())),
                        null, \core\output\notification::NOTIFY_ERROR);
                }
            }
        }
        redirect($returnurl, $note, null, \core\output\notification::NOTIFY_SUCCESS);
    } else if ($action === 'addcourse' && $client) {
        if ($DB->record_exists('course', ['id' => $courseid])) {
            $task = new \local_microlearning\task\rebuild_course();
            $task->set_custom_data(['courseid' => $courseid]);
            \core\task\manager::queue_adhoc_task($task, true);
            redirect($returnurl, "Initial build queued for course #{$courseid}; it will appear once the background task completes.",
                null, \core\output\notification::NOTIFY_SUCCESS);
        }
    }
    redirect($returnurl);
}

$page = new \local_microlearning\output\engine_overview($client);

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('enginedashboard', 'local_microlearning'));
echo $OUTPUT->render_from_template('local_microlearning/engine_overview', $page->export_for_template($OUTPUT));
echo $OUTPUT->footer();
