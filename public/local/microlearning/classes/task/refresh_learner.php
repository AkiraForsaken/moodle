<?php
// This file is part of Moodle - http://moodle.org/

namespace local_microlearning\task;

use local_microlearning\local\engine_client;
use local_microlearning\observer;

/**
 * Ask the engine to refresh one learner and import the result (queued by the observer).
 *
 * Runs in cron, never in the learner's page request. If the engine is down the
 * task fails and Moodle retries it later; the learner's refresh request stays
 * pending, and the block keeps working from the stored queue meanwhile.
 *
 * Custom data: {courseid, userid, tag?}. Callers pass a bounded tag (such as
 * a time-bucketed renewal tag or 'after<started>') when queuing a follow-up
 * while another refresh task may already be running.
 *
 * @package    local_microlearning
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class refresh_learner extends \core\task\adhoc_task {
    /**
     * Queue a refresh of one learner (once: an identical queued task is reused).
     *
     * Moodle's duplicate check also matches a task that is running, so a
     * follow-up (new evidence while a refresh runs) is tagged to differ from it.
     *
     * @param int $courseid
     * @param int $userid
     * @param string $tag Empty for a plain request.
     */
    public static function queue(int $courseid, int $userid, string $tag = ''): void {
        $task = new self();
        $data = ['courseid' => $courseid, 'userid' => $userid];
        if ($tag !== '') {
            $data['tag'] = $tag;
        }
        $task->set_custom_data($data);
        \core\task\manager::queue_adhoc_task($task, true);
    }

    public function execute() {
        $data = $this->get_custom_data();
        $courseid = (int) $data->courseid;
        $userid = (int) $data->userid;
        if (!observer::pending($courseid, $userid)) {
            return; // Answered meanwhile (a full run, or an earlier task).
        }
        if (!engine_client::configured()) {
            return;
        }
        if (!observer::is_learner($courseid, $userid)) {
            // Unenrolled, or not a student: the engine would return nobody, and
            // the request would stay open forever.
            $closed = observer::close_pending($courseid, $userid);
            mtrace("local_microlearning: user {$userid} is not a learner of course {$courseid}; "
                . "{$closed} request(s) closed without a refresh.");
            return;
        }
        $started = time();
        $result = (new engine_client())->refresh_and_import($courseid, $userid);
        mtrace("local_microlearning: learner {$userid} of course {$courseid} refreshed ("
            . ($result['kind'] ?? '?') . ', ' . (int) ($result['requestsprocessed'] ?? 0) . ' request(s) answered)');
        global $DB;
        $renewed = $DB->get_field_select('local_microlearning_refresh', 'MAX(timecreated)',
            'courseid = :courseid AND userid = :userid AND timeprocessed IS NULL',
            ['courseid' => $courseid, 'userid' => $userid]);
        if ($renewed && (int) $renewed >= $started) {
            // A quiz was submitted while this refresh was collecting: once more.
            self::queue($courseid, $userid, 'after' . $started);
        }
    }
}
