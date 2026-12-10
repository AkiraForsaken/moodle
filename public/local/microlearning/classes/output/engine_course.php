<?php
// This file is part of Moodle - http://moodle.org/

namespace local_microlearning\output;

use local_microlearning\local\engine_client;
use local_microlearning\local\repository;
use renderable;
use renderer_base;
use templatable;

/**
 * Course ML & Pipeline Inspector (site admins): unified top Population Switcher
 * (Real vs. Simulated learners) controlling pipeline stage, readiness, and training/gate
 * inspector, with inline Train action and secondary Maintenance panel.
 *
 * @package    local_microlearning
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class engine_course implements renderable, templatable {
    protected $courseid;
    protected $course;
    protected $client;
    protected $population;

    public function __construct(int $courseid, ?\stdClass $course, ?engine_client $client, ?string $population = null) {
        $this->courseid = $courseid;
        $this->course = $course;
        $this->client = $client;
        $this->population = $population;
    }

    public function export_for_template(renderer_base $output): array {
        $status = null;
        $jobs = [];
        $error = '';
        if ($this->client) {
            try {
                $status = $this->client->course_status($this->courseid);
                $jobs = $this->client->jobs($this->courseid, 10)['jobs'] ?? [];
            } catch (\moodle_exception $e) {
                $error = $e->a ?? $e->getMessage();
            }
        }

        $model = $status['active_model'] ?? [];
        $bypop = $status['readiness_by_population'] ?? [];
        $popkeys = array_keys($bypop);

        // Pick selected population: explicit query param -> active training population -> first available.
        $selectedpop = $this->population && isset($bypop[$this->population])
            ? $this->population
            : (($status['training_population'] ?? null) && isset($bypop[$status['training_population']])
                ? $status['training_population']
                : ($popkeys[0] ?? null));

        $popinfo = $selectedpop ? ($bypop[$selectedpop] ?? []) : [];
        $isselectedtrained = $selectedpop !== null && (($model['population'] ?? null) === $selectedpop);
        $phase = $isselectedtrained ? (int) ($model['phase'] ?? 1) : 1;
        $estimator = $isselectedtrained
            ? engine_overview::estimator_label($phase, $model['estimator'] ?? null, $model['deep_model'] ?? null)
            : 'Default BKT';
        $isready = !empty($popinfo['ready']);
        $unmet = $popinfo['unmet'] ?? [];

        $running = array_filter($jobs, fn($job) => in_array($job['state'] ?? '', ['queued', 'running']));
        $active = repository::active_snapshot($this->courseid);
        $pending = engine_format::pending(repository::pending_refresh_summary($this->courseid));
        $pendingengine = count($status['pending_refresh'] ?? []);

        $popswitcher = [];
        foreach ($bypop as $key => $info) {
            $trainedhere = ($model['population'] ?? null) === $key;
            $pphase = $trainedhere ? (int) ($model['phase'] ?? 1) : 1;
            $popswitcher[] = [
                'key' => $key,
                'label' => \core_text::strtotitle(self::population($key)) . ' learners',
                'count' => (int) ($info['counts']['learners_with_answers'] ?? 0),
                'active' => $key === $selectedpop,
                'ready' => !empty($info['ready']),
                'stage' => "Stage {$pphase}",
                'url' => (new \moodle_url('/local/microlearning/enginecourse.php', [
                    'id' => $this->courseid,
                    'population' => $key,
                ]))->out(false),
            ];
        }

        $counts = $popinfo['counts'] ?? [];
        $limits = $popinfo['thresholds'] ?? [];
        $meters = $selectedpop ? [
            $this->meter('engine:meter:learners', $counts['learners_with_answers'] ?? 0,
                $limits['min_learners_with_answers'] ?? 0),
            $this->meter('engine:meter:answers', $counts['answer_events'] ?? 0,
                $limits['min_answer_events'] ?? 0),
            $this->meter('engine:meter:coverage', round(100 * ($counts['kc_coverage'] ?? 0)),
                round(100 * ($limits['min_kc_coverage'] ?? 0)), '%'),
        ] : [];

        return [
            'error' => $error,
            'hasstatus' => (bool) $status,
            'courseexists' => (bool) $this->course,
            'profilesurl' => (new \moodle_url('/local/microlearning/index.php', ['id' => $this->courseid]))->out(false),
            'backurl' => (new \moodle_url('/local/microlearning/engine.php'))->out(false),
            'popswitcher' => $popswitcher,
            'haspopswitcher' => count($popswitcher) > 1,
            'selectedpop' => $selectedpop ?? '',
            'selectedpoplabel' => $selectedpop ? \core_text::strtotitle(self::population($selectedpop)) . ' learners' : '',
            'selectedpopshort' => $selectedpop ? self::population($selectedpop) : '',
            'selectedready' => $isready,
            'selectedphasetext' => get_string('engine:phase' . $phase, 'local_microlearning'),
            'meters' => $meters,
            'stepper' => $this->stepper($phase, $estimator, $selectedpop),
            'meta' => [
                'estimator' => $estimator,
                'phase' => $phase,
                'stagetone' => $phase === 3 ? 'success' : ($phase === 2 ? 'info' : 'neutral'),
                'mapping' => (string) ($model['mapping_version'] ?? '–'),
                'lastrun' => engine_format::date($status['last_full_run'] ?? null),
                'snapshot' => $active ? '#' . (int) $active->id . ' (v' . $active->recommenderversion . ')' : 'None imported',
                'pendingcount' => array_sum(array_column($pending, 'requests')) + $pendingengine,
            ],
            'decision' => ($status && $isselectedtrained) ? $this->decision($output, $model) : null,
            'snapshots' => $this->snapshots(),
            'hassnapshots' => !empty($this->snapshots()),
            'jobs' => engine_format::jobs($jobs, false),
            'hasjobs' => !empty($jobs),
            'pending' => $pending,
            'haspending' => !empty($pending),
            'actionurl' => (new \moodle_url('/local/microlearning/enginecourse.php', [
                'id' => $this->courseid,
                'population' => $selectedpop ?? '',
            ]))->out(false),
            'sesskey' => sesskey(),
            'canrebuild' => (bool) $this->client && (bool) $this->course && !$running,
            'cantrain' => (bool) $this->client && (bool) $this->course && $isready && !$running,
            'trainblocked' => array_map(fn($reason) => ['reason' => (string) $reason], $unmet),
            'hasblocked' => !empty($unmet),
            'busy' => !empty($running),
        ];
    }

    protected function stepper(int $phase, string $estimator, ?string $selectedpop): array {
        $pop = $selectedpop ? self::population($selectedpop) . ' learners' : 'this cohort';
        return [
            [
                'num' => 1,
                'title' => 'Cold start · Default BKT',
                'desc' => 'Fixed parameters from day one; automatically protects populations without enough data.',
                'state' => $phase === 1 ? 'current' : 'done',
                'badge' => $phase === 1 ? 'Active' : 'Passed',
            ],
            [
                'num' => 2,
                'title' => 'Course fitted · Fitted BKT',
                'desc' => "Per-KC BKT fitted on {$pop}; deep model trained & evaluated against both opponents.",
                'state' => $phase === 2 ? 'current' : ($phase > 2 ? 'done' : 'upcoming'),
                'badge' => $phase === 2 ? "Active ({$estimator})" : ($phase > 2 ? 'Passed' : 'Waiting'),
            ],
            [
                'num' => 3,
                'title' => 'Deep promoted · AKT',
                'desc' => 'Promoted only when 95% bootstrap CI beats both Fitted BKT and Logistic Regression.',
                'state' => $phase === 3 ? 'current' : 'upcoming',
                'badge' => $phase === 3 ? 'Promoted' : 'Gated',
            ],
        ];
    }

    protected static function population(string $population): string {
        $manager = get_string_manager();
        return $manager->string_exists('population:' . $population, 'local_microlearning')
            ? get_string('population:' . $population, 'local_microlearning') : $population;
    }

    protected function meter(string $label, $value, $threshold, string $unit = ''): array {
        $percent = $threshold > 0 ? (int) min(100, round(100 * $value / $threshold)) : 100;
        return [
            'label' => get_string($label, 'local_microlearning'),
            'value' => format_float($value, 0) . $unit,
            'threshold' => format_float($threshold, 0) . $unit,
            'percent' => $percent,
            'met' => $value >= $threshold,
        ];
    }

    protected static function format_ci(?array $ci): string {
        if (!$ci || count($ci) < 2) {
            return '–';
        }
        return sprintf('[%.4f, %.4f]', (float) $ci[0], (float) $ci[1]);
    }

    protected static function format_diff(?array $entry): ?array {
        if (!$entry || !isset($entry['difference'])) {
            return null;
        }
        $diff = (float) $entry['difference'];
        $ci = $entry['ci_95'] ?? null;
        $lo = ($ci && isset($ci[0])) ? (float) $ci[0] : null;
        $hi = ($ci && isset($ci[1])) ? (float) $ci[1] : null;
        $passed = $lo !== null && $lo > 0.0;
        return [
            'value' => sprintf('%+.4f', $diff),
            'ci' => ($lo !== null && $hi !== null) ? sprintf('[%+.4f, %+.4f]', $lo, $hi) : '–',
            'passed' => $passed,
            'verdict' => $passed ? 'Above 0 (Pass)' : 'Includes 0 (Hold)',
        ];
    }

    protected function decision(renderer_base $output, array $model): ?array {
        $gate = $model['gate'] ?? null;
        if (!$gate || ($gate['deep_auc'] ?? null) === null || ($gate['bkt_auc'] ?? null) === null) {
            return null;
        }
        $deep = round((float) $gate['deep_auc'], 4);
        $bkt = round((float) $gate['bkt_auc'], 4);
        $fitted = isset($gate['bkt_fitted_auc']) ? round((float) $gate['bkt_fitted_auc'], 4) : null;
        $logistic = isset($gate['logistic_auc']) ? round((float) $gate['logistic_auc'], 4) : null;
        $deepname = strtoupper((string) ($model['deep_model'] ?? 'AKT'));
        $phase = (int) ($model['phase'] ?? 1);
        $estimator = engine_overview::estimator_label($phase, $model['estimator'] ?? null, $model['deep_model'] ?? null);

        $cis = $gate['auc_ci_95'] ?? [];
        $ece = $gate['ece'] ?? [];
        $diffs = $gate['differences'] ?? [];
        $cal = $model['calibration'] ?? [];

        $modelrows = [
            [
                'name' => 'Default BKT',
                'role' => 'Cold-start baseline',
                'auc' => sprintf('%.4f', $bkt),
                'ci' => self::format_ci($cis['bkt_default'] ?? null),
                'ece' => isset($ece['bkt_default']) ? sprintf('%.4f', (float) $ece['bkt_default']) : '–',
                'active' => $phase === 1 || ($phase === 2 && ($model['estimator'] ?? '') !== 'bkt_fitted'),
            ],
        ];
        if ($fitted !== null) {
            $modelrows[] = [
                'name' => 'Fitted BKT',
                'role' => 'Per-KC MLE (Gate opponent 1)',
                'auc' => sprintf('%.4f', $fitted),
                'ci' => self::format_ci($cis['bkt_fitted'] ?? null),
                'ece' => isset($ece['bkt_fitted']) ? sprintf('%.4f', (float) $ece['bkt_fitted']) : '–',
                'active' => $phase === 2 && ($model['estimator'] ?? '') === 'bkt_fitted',
            ];
        }
        if ($logistic !== null) {
            $modelrows[] = [
                'name' => 'Logistic Regression',
                'role' => 'Cross-fitted (Gate opponent 2)',
                'auc' => sprintf('%.4f', $logistic),
                'ci' => self::format_ci($cis['logistic'] ?? null),
                'ece' => isset($ece['logistic']) ? sprintf('%.4f', (float) $ece['logistic']) : '–',
                'active' => false,
            ];
        }
        $deepEce = '–';
        if (isset($ece['deep_calibrated'])) {
            $deepEce = sprintf('%.4f', (float) $ece['deep_calibrated'])
                . (isset($ece['deep']) ? sprintf(' (raw %.4f)', (float) $ece['deep']) : '');
        } else if (isset($ece['deep'])) {
            $deepEce = sprintf('%.4f', (float) $ece['deep']);
        }
        $modelrows[] = [
            'name' => $deepname,
            'role' => 'Deep KT candidate',
            'auc' => sprintf('%.4f', $deep),
            'ci' => self::format_ci($cis['deep'] ?? null),
            'ece' => $deepEce,
            'active' => $phase === 3,
        ];

        $checks = [];
        if ($c1 = self::format_diff($diffs['deep - bkt_fitted'] ?? null)) {
            $checks[] = ['label' => "{$deepname} − Fitted BKT"] + $c1;
        }
        if ($c2 = self::format_diff($diffs['deep - logistic'] ?? null)) {
            $checks[] = ['label' => "{$deepname} − Logistic"] + $c2;
        }

        $values = [$bkt];
        $labels = ['Default BKT'];
        $colors = ['#94a3b8'];
        if ($fitted !== null) {
            $values[] = $fitted;
            $labels[] = 'Fitted BKT';
            $colors[] = $phase === 2 ? '#1c5cab' : '#64748b';
        }
        if ($logistic !== null) {
            $values[] = $logistic;
            $labels[] = 'Logistic';
            $colors[] = '#64748b';
        }
        $values[] = $deep;
        $labels[] = $deepname;
        $colors[] = $phase === 3 ? '#0e7044' : '#5598e7';

        $chart = new \core\chart_bar();
        $chart->set_horizontal(true);
        $series = new \core\chart_series(get_string('engine:auc', 'local_microlearning'), $values);
        $series->set_colors($colors);
        $chart->add_series($series);
        $chart->set_labels($labels);
        $chart->set_legend_options(['display' => false]);
        $axis = $chart->get_xaxis(0, true);
        $axis->set_min(0.5);
        $axis->set_max(1);
        $axis->set_label(get_string('engine:auc', 'local_microlearning'));

        return [
            'decided' => engine_format::date($model['decided_at'] ?? null),
            'population' => \core_text::strtotitle(self::population((string) ($model['population'] ?? ''))),
            'deepname' => $deepname,
            'estimator' => $estimator,
            'promoted' => $phase === 3,
            'targets' => number_format((int) ($gate['n_targets'] ?? 0)),
            'testlearners' => (int) ($gate['n_test_learners'] ?? 0),
            'bootstrapreps' => (int) ($gate['bootstrap']['reps'] ?? 1000),
            'temperature' => isset($cal['temperature']) ? sprintf('%.4f', (float) $cal['temperature']) : null,
            'oracleauc' => isset($model['oracle_auc']) ? sprintf('%.4f', (float) $model['oracle_auc']) : null,
            'modelrows' => $modelrows,
            'checks' => $checks,
            'haschecks' => !empty($checks),
            'reason' => (string) ($model['reason'] ?? ''),
            'chart' => $output->render($chart),
        ];
    }

    protected function snapshots(): array {
        $format = get_string('strftimedatetimeshort', 'langconfig');
        return array_map(fn($snap) => [
            'id' => (int) $snap->id,
            'active' => (bool) $snap->active,
            'generated' => userdate($snap->timegenerated, $format),
            'imported' => userdate($snap->timeimported, $format),
            'cohort' => (string) $snap->cohort,
            'version' => (string) $snap->recommenderversion,
        ], repository::snapshot_history($this->courseid));
    }
}
