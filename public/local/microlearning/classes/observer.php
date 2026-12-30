<?php
// This file is part of Moodle - http://moodle.org/

namespace local_microlearning;

use local_microlearning\local\recommendation_window;
use local_microlearning\local\repository;

/**
 * Asks the engine to refresh one learner when their recommendations go out of date.
 *
 * Moodle computes no analytics: it writes a request row
 * (local_microlearning_refresh) and, when an engine URL is configured, queues
 * an ad hoc task that asks the engine to recompute this learner and imports
 * the answer (task\refresh_learner). Without an engine URL, an engine worker
 * polls the table instead. Importing the learner's update marks the request
 * processed. Requests are made when
 *
 *  - list_done:   the learner has dealt with a full list (top N items) since
 *                 their last refresh (recommendation_window::needs_refresh);
 *  - quiz_failed: the learner submitted a quiz attempt below its pass mark
 *                 (setting refreshonfail);
 *  - quiz_submitted: any other submitted quiz attempt (a passed check, a
 *                 practice or placement quiz): its answers change the
 *                 learner's knowledge estimates, so the profile and the list
 *                 are brought up to date at once;
 *  - new_learner: a learner (student role) was added who has no profile in
 *                 the snapshot.
 *
 * At most one request per learner and course is pending. A quiz submitted
 * while a request is pending renews it (new time, so a refresh already
 * collecting does not answer it, and the refresh task is queued again): the
 * submitted answers are never left out of the learner's next profile. An observer must
 * never break the page the learner is on, so every failure is swallowed and
 * reported through debugging() only.
 *
 * @package    local_microlearning
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class observer {
    /** @var string Reason: the learner worked through a full list. */
    const REASON_LIST_DONE = 'list_done';

    /** @var string Reason: a quiz attempt below the pass mark. */
    const REASON_QUIZ_FAILED = 'quiz_failed';

    /** @var string Reason: any other submitted quiz attempt. */
    const REASON_QUIZ_SUBMITTED = 'quiz_submitted';

    /** @var string Reason: enrolled after the snapshot was made. */
    const REASON_NEW_LEARNER = 'new_learner';

    /**
     * A view or a completion change: has the learner finished their list?
     *
     * @param \core\event\base $event
     */
    public static function activity_changed(\core\event\base $event): void {
        self::guarded(function () use ($event) {
            // Completion events name the learner as the related user.
            $userid = (int) ($event->relateduserid ?: $event->userid);
            $found = self::course_with_snapshot((int) $event->courseid);
            if (!$found || !$userid || self::pending($found[0]->id, $userid)) {
                return;
            }
            $course = $found[0];
            $window = new recommendation_window($course, $userid);
            if ($window->has_profile() && $window->needs_refresh()) {
                self::request($course->id, $userid, self::REASON_LIST_DONE);
            }
        });
    }

    /**
     * A submitted quiz attempt: a refresh, unless it failed and refreshonfail is off.
     *
     * @param \mod_quiz\event\attempt_submitted $event
     */
    public static function quiz_submitted(\core\event\base $event): void {
        self::guarded(function () use ($event) {
            global $CFG, $DB;
            require_once($CFG->libdir . '/gradelib.php');
            $userid = (int) ($event->relateduserid ?: $event->userid);
            $found = self::course_with_snapshot((int) $event->courseid);
            if (!$found || !$userid || !repository::profile($found[1]->id, $userid)) {
                return;
            }
            $course = $found[0];
            $attempt = $DB->get_record('quiz_attempts', ['id' => $event->objectid], 'id, quiz, sumgrades, preview');
            if ($attempt && !empty($attempt->preview)) {
                return; // A teacher's preview is not learner evidence.
            }
            $quiz = $attempt ? $DB->get_record('quiz', ['id' => $attempt->quiz], 'id, sumgrades') : null;
            $item = $quiz ? \grade_item::fetch(['itemtype' => 'mod', 'itemmodule' => 'quiz',
                'iteminstance' => $quiz->id, 'courseid' => $course->id, 'itemnumber' => 0]) : null;
            $failed = false;
            // grademax > 0: a division error here would also lose the refresh below.
            if ($item && (float) $item->gradepass > 0 && (float) $item->grademax > 0
                    && (float) $quiz->sumgrades > 0 && $attempt->sumgrades !== null) {
                $score = (float) $attempt->sumgrades / (float) $quiz->sumgrades;
                $failed = $score + 1e-9 < (float) $item->gradepass / (float) $item->grademax;
            }
            if ($failed && get_config('local_microlearning', 'refreshonfail') === '0') {
                return; // Failed attempts wait for the next list refresh or the nightly run.
            }
            self::request($course->id, $userid, $failed ? self::REASON_QUIZ_FAILED : self::REASON_QUIZ_SUBMITTED,
                true);
        });
    }

    /**
     * A role assigned in a course: a new learner without a profile gets one at
     * the next refresh. Only learners (the student role, actively enrolled)
     * count: the engine collects students only, so a teacher's request could
     * never be answered.
     *
     * @param \core\event\role_assigned $event
     */
    public static function learner_enrolled(\core\event\base $event): void {
        self::guarded(function () use ($event) {
            $userid = (int) $event->relateduserid;
            $found = self::course_with_snapshot((int) $event->courseid);
            if (!$found || !$userid || self::pending($found[0]->id, $userid)
                    || !self::is_learner($found[0]->id, $userid)) {
                return;
            }
            [$course, $snapshot] = $found;
            if (!repository::profile($snapshot->id, $userid)) {
                self::request($course->id, $userid, self::REASON_NEW_LEARNER);
            }
        });
    }

    /**
     * A deleted course: remove its snapshots and refresh requests (personal
     * data that the privacy API could no longer reach without the course context).
     *
     * @param \core\event\course_deleted $event
     */
    public static function course_deleted(\core\event\base $event): void {
        self::guarded(function () use ($event) {
            global $DB;
            $courseid = (int) $event->objectid;
            foreach ($DB->get_fieldset_select('local_microlearning_snapshot', 'id', 'courseid = ?', [$courseid]) as $id) {
                local\importer::delete_snapshot((int) $id);
            }
            $DB->delete_records('local_microlearning_refresh', ['courseid' => $courseid]);
        });
    }

    /**
     * Write a request row (one pending request per learner and course).
     *
     * @param int $courseid
     * @param int $userid
     * @param string $reason
     * @param bool $renew New evidence (a quiz): a pending request gets this
     *     time and reason and the task is queued again, so a refresh that is
     *     already collecting does not answer it. Not for list_done: a view
     *     renewing it on every page would keep the request open forever.
     * @return bool True if a request was written or renewed.
     */
    public static function request(int $courseid, int $userid, string $reason, bool $renew = false): bool {
        global $DB;
        if (self::pending($courseid, $userid)) {
            if (!$renew) {
                return false;
            }
            $now = time();
            $DB->execute(
                'UPDATE {local_microlearning_refresh}
                    SET timecreated = :timecreated, reason = :reason
                  WHERE courseid = :courseid AND userid = :userid AND timeprocessed IS NULL',
                [
                    'timecreated' => $now,
                    'reason' => $reason,
                    'courseid' => $courseid,
                    'userid' => $userid,
                ]
            );
            if (local\engine_client::configured()) {
                // Bucket renewals per minute so distinct renewals do not collapse onto a
                // constant tag while rapid submissions stay bounded in task_adhoc.
                task\refresh_learner::queue($courseid, $userid, 'renewed-' . intdiv($now, 60));
            }
            return true;
        }
        $DB->insert_record('local_microlearning_refresh', (object) [
            'courseid' => $courseid,
            'userid' => $userid,
            'reason' => $reason,
            'timecreated' => time(),
            'timeprocessed' => null,
        ]);
        if (local\engine_client::configured()) {
            task\refresh_learner::queue($courseid, $userid);
        }
        return true;
    }

    /**
     * Is a request for this learner still waiting for the engine?
     *
     * @param int $courseid
     * @param int $userid
     * @return bool
     */
    public static function pending(int $courseid, int $userid): bool {
        global $DB;
        return $DB->record_exists_select('local_microlearning_refresh',
            'courseid = :courseid AND userid = :userid AND timeprocessed IS NULL',
            ['courseid' => $courseid, 'userid' => $userid]);
    }

    /**
     * Is the user a learner of the course: the student role there and an active enrolment?
     *
     * @param int $courseid
     * @param int $userid
     * @return bool
     */
    public static function is_learner(int $courseid, int $userid): bool {
        global $DB;
        $context = \context_course::instance($courseid);
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'student']);
        return $roleid && user_has_role_assignment($userid, (int) $roleid, $context->id)
            && is_enrolled($context, $userid, '', true);
    }

    /**
     * Mark a learner's pending requests answered without a refresh (no longer a learner).
     *
     * @param int $courseid
     * @param int $userid
     * @return int Requests closed.
     */
    public static function close_pending(int $courseid, int $userid): int {
        global $DB;
        $where = 'courseid = :courseid AND userid = :userid AND timeprocessed IS NULL';
        $params = ['courseid' => $courseid, 'userid' => $userid];
        $count = $DB->count_records_select('local_microlearning_refresh', $where, $params);
        $DB->set_field_select('local_microlearning_refresh', 'timeprocessed', time(), $where, $params);
        return $count;
    }

    /**
     * The course record and its active snapshot if refreshing is on.
     *
     * @param int $courseid
     * @return array|null [course, snapshot] or null
     */
    protected static function course_with_snapshot(int $courseid): ?array {
        if ($courseid <= SITEID || get_config('local_microlearning', 'refreshenabled') === '0') {
            return null;
        }
        $snapshot = repository::active_snapshot($courseid);
        if (!$snapshot) {
            return null;
        }
        return [get_course($courseid), $snapshot];
    }

    /**
     * Run an observer body without ever letting it fail the learner's request.
     *
     * @param callable $body
     */
    protected static function guarded(callable $body): void {
        try {
            $body();
        } catch (\Throwable $error) {
            debugging('local_microlearning observer: ' . $error->getMessage(), DEBUG_DEVELOPER);
        }
    }
}
