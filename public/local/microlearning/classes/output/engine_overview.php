<?php
// This file is part of Moodle - http://moodle.org/

namespace local_microlearning\output;

use local_microlearning\local\engine_client;
use local_microlearning\local\repository;
use renderable;
use renderer_base;
use templatable;

/**
 * Engine Mission Control (site admins): live service status, course management
 * (remove deleted/orphaned workspaces, onboard Moodle courses), recent jobs, and queue health.
 *
 * @package    local_microlearning
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class engine_overview implements renderable, templatable {
    /** @var engine_client|null */
    protected $client;

    public function __construct(?engine_client $client) {
        $this->client = $client;
    }

    public function export_for_template(renderer_base $output): array {
        $health = null;
        $jobs = [];
        $error = '';
        $latencyms = null;
        if ($this->client) {
            try {
                $t0 = microtime(true);
                $health = $this->client->health();
                $latencyms = (int) round((microtime(true) - $t0) * 1000);
                $jobs = $this->client->jobs(null, 20)['jobs'] ?? [];
            } catch (\moodle_exception $e) {
                $error = $e->a ?? $e->getMessage();
            }
        }
        $served = array_map('intval', $health['courses'] ?? []);
        $pending = repository::pending_refresh_summary();
        $pendingtotal = array_sum(array_map(fn($row) => (int) $row->requests, $pending));
        $failing = repository::failing_refresh_tasks();

        $started = engine_format::time($health['started_at'] ?? null);
        $uptime = $started ? format_time(max(1, time() - $started)) : null;
        $endpoint = trim((string) get_config('local_microlearning', 'engineurl'));

        $courses = $this->courses($served, (bool) $health);
        $trackedids = array_map(fn($c) => (int) $c['courseid'], $courses);
        $addable = $this->addable_courses($trackedids);

        return [
            'configured' => (bool) $this->client,
            'online' => (bool) $health,
            'endpoint' => $endpoint,
            'version' => (string) ($health['version'] ?? '–'),
            'latency' => $latencyms !== null ? "{$latencyms} ms" : '–',
            'uptime' => $uptime ?? '–',
            'settingsurl' => (new \moodle_url('/admin/settings.php', ['section' => 'local_microlearning']))->out(false),
            'actionurl' => (new \moodle_url('/local/microlearning/engine.php'))->out(false),
            'sesskey' => sesskey(),
            'error' => $error,
            'tiles' => [
                [
                    'label' => get_string('engine:courses', 'local_microlearning'),
                    'value' => (string) count(array_filter($courses, fn($c) => $c['exists'])),
                    'sub' => count($served) . ' workspace(s) on engine',
                ],
                [
                    'label' => get_string('engine:activejobs', 'local_microlearning'),
                    'value' => (string) (int) ($health['active_jobs'] ?? 0),
                    'sub' => count($jobs) . ' recent logged',
                ],
                [
                    'label' => get_string('engine:pendingrequests', 'local_microlearning'),
                    'value' => (string) $pendingtotal,
                    'sub' => $pendingtotal ? 'Waiting for cron/engine' : 'Queue clear',
                    'warn' => $pendingtotal > 0,
                ],
                [
                    'label' => get_string('engine:failingtasks', 'local_microlearning'),
                    'value' => (string) $failing,
                    'sub' => $failing ? 'Retrying in Moodle' : 'All tasks healthy',
                    'danger' => $failing > 0,
                ],
            ],
            'courses' => $courses,
            'hascourses' => !empty($courses),
            'addablecourses' => $addable,
            'hasaddable' => !empty($addable) && (bool) $health,
            'jobs' => engine_format::jobs($jobs, true),
            'hasjobs' => !empty($jobs),
            'pending' => engine_format::pending($pending),
            'haspending' => !empty($pending),
        ];
    }

    /**
     * Existing Moodle courses (excluding front page) not yet tracked by the engine.
     */
    protected function addable_courses(array $trackedids): array {
        global $DB;
        $records = $DB->get_records_select('course', 'id > 1', [], 'fullname ASC', 'id, fullname, shortname');
        $out = [];
        foreach ($records as $c) {
            if (!in_array((int) $c->id, $trackedids, true)) {
                $out[] = [
                    'id' => (int) $c->id,
                    'label' => format_string($c->fullname) . ' (#' . (int) $c->id . ')',
                ];
            }
        }
        return $out;
    }

    protected function courses(array $served, bool $online): array {
        global $DB;
        $snapshots = repository::snapshot_courses();
        $ids = array_unique(array_merge($served, array_map('intval', array_keys($snapshots))));
        sort($ids);
        $rows = [];
        foreach ($ids as $courseid) {
            $snap = $snapshots[$courseid] ?? null;
            $active = repository::active_snapshot($courseid);
            $course = $DB->get_record('course', ['id' => $courseid], 'id, fullname, shortname');
            $isserved = in_array($courseid, $served, true);

            $status = null;
            if ($online && $isserved && $this->client) {
                try {
                    $status = $this->client->course_status($courseid);
                } catch (\moodle_exception $e) {
                    $status = null;
                }
            }

            $model = $status['active_model'] ?? [];
            $phase = (int) ($model['phase'] ?? 1);
            $estimator = self::estimator_label($phase, $model['estimator'] ?? null, $model['deep_model'] ?? null);
            $stagenum = in_array($phase, [1, 2, 3]) ? $phase : 1;
            $stagetone = $stagenum === 3 ? 'success' : ($stagenum === 2 ? 'info' : 'neutral');

            $trainpop = $status['training_population'] ?? null;
            $readyinfo = $trainpop ? ($status['readiness_by_population'][$trainpop] ?? null) : ($status['readiness'] ?? null);
            $counts = $readyinfo['counts'] ?? [];
            $isready = !empty($readyinfo['ready']);

            $rows[] = [
                'courseid' => $courseid,
                'name' => $course ? format_string($course->fullname) : get_string('engine:coursedeleted', 'local_microlearning'),
                'exists' => (bool) $course,
                'deleted' => !$course,
                'url' => (new \moodle_url('/local/microlearning/enginecourse.php', ['id' => $courseid]))->out(false),
                'profilesurl' => (new \moodle_url('/local/microlearning/index.php', ['id' => $courseid]))->out(false),
                'served' => $isserved,
                'stage' => "Stage {$stagenum} · {$estimator}",
                'stagetone' => $stagetone,
                'isready' => $isready,
                'readylabel' => $status ? ($isready ? 'Ready for training' : 'Collecting data') : 'Offline',
                'learners' => isset($counts['learners_with_answers']) ? number_format((int) $counts['learners_with_answers']) : '–',
                'answers' => isset($counts['answer_events']) ? number_format((int) $counts['answer_events']) : '–',
                'coverage' => isset($counts['kc_coverage']) ? round(100 * (float) $counts['kc_coverage']) . '%' : '–',
                'mapping' => (string) ($model['mapping_version'] ?? '–'),
                'lastrun' => engine_format::date($status['last_full_run'] ?? null),
                'snapshots' => $snap ? (int) $snap->snapshots : 0,
                'activeid' => $active ? '#' . (int) $active->id : '–',
                'recversion' => $active ? 'v' . $active->recommenderversion : '–',
                'lastimport' => $active ? userdate($active->timeimported, get_string('strftimedatetimeshort', 'langconfig')) : '–',
            ];
        }
        // Show existing courses first, deleted/orphaned workspaces at the bottom.
        usort($rows, fn($a, $b) => [(int) $a['deleted'], $a['courseid']] <=> [(int) $b['deleted'], $b['courseid']]);
        return $rows;
    }

    public static function estimator_label(int $phase, ?string $estimator, ?string $deepmodel): string {
        if ($phase === 3) {
            return strtoupper((string) ($deepmodel ?: 'AKT')) . ' (Promoted)';
        }
        if ($phase === 2) {
            return $estimator === 'bkt_fitted' ? 'Fitted BKT' : 'Default BKT';
        }
        return 'Default BKT';
    }
}
