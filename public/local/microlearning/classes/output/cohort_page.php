<?php
// This file is part of Moodle - http://moodle.org/

namespace local_microlearning\output;

use local_microlearning\local\repository;
use renderable;
use renderer_base;
use templatable;

/**
 * Course-level teacher & admin overview powered by KT Knowledge State:
 * (1) Class Knowledge State Doughnut, (2) Unit x Knowledge Level Stacked Bar,
 * (3) Unit x Skill Estimated Understanding Heatmap, (4) Skill Estimated Understanding bar chart,
 * (5) Learner Distribution by Estimated Understanding %, and (6) Paginated Topic (KC)
 * Explorer + Learner Roster foregrounding estimated mastery.
 *
 * @package    local_microlearning
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class cohort_page implements renderable, templatable {
    const MIN_COHORT = 5;
    const SORTS = ['weak', 'correct', 'answered', 'name', 'refreshed'];

    protected $course;
    protected $snapshot;
    protected $population;
    protected $groupid;
    protected $list;
    protected $baseurl;

    public function __construct(
        \stdClass $course,
        \stdClass $snapshot,
        ?string $population,
        ?int $groupid,
        array $list,
        \moodle_url $baseurl
    ) {
        $this->course = $course;
        $this->snapshot = $snapshot;
        $this->population = $population;
        $this->groupid = $groupid ?: null;
        $this->list = $list + ['page' => 0, 'perpage' => 25, 'search' => '', 'sort' => 'weak'];
        $this->baseurl = $baseurl;
    }

    public function export_for_template(renderer_base $output): array {
        $learners = repository::cohort($this->snapshot->id, $this->population, $this->groupid);
        $answers = array_sum(array_column($learners, 'answers'));
        $correct = array_sum(array_column($learners, 'correct'));
        $withanswers = count(array_filter($learners, fn($l) => $l->answers > 0));
        $withweak = count(array_filter($learners, fn($l) => $l->weaktopics > 0));
        $progress = array_filter(array_map(fn($l) => $l->courseprogress, $learners), fn($v) => $v !== null);

        $kcstats = repository::cohort_kc_stats($this->snapshot->id, $this->population, $this->groupid);
        $weaklearners = repository::weak_learners_by_kc($this->snapshot->id, $this->population, $this->groupid, 8);
        [$units, $dimensions] = $this->structure_from_stats($kcstats);
        $kcexplorer = $this->kc_explorer($kcstats, $weaklearners, $units, $dimensions);
        $levelcounts = repository::cohort_level_counts($this->snapshot->id, $this->population, $this->groupid);

        $learnerpreds = array_filter(
            array_map(fn($l) => $l->meanpredicted !== null ? (float) $l->meanpredicted : null, $learners),
            fn($v) => $v !== null
        );
        $meanest = !empty($learnerpreds) ? array_sum($learnerpreds) / count($learnerpreds) : null;

        $unitlabels = array_combine(
            array_keys($units),
            array_map(fn($n) => get_string('unitn', 'local_microlearning', $n), array_keys($units))
        );
        $unitchart = knowledge_display::unit_level_chart(
            $output,
            $unitlabels,
            repository::cohort_unit_level_counts($this->snapshot->id, $this->population, $this->groupid),
            get_string('learnertopics', 'local_microlearning')
        );

        return [
            'tiles' => [
                [
                    'label' => 'Mean estimated understanding',
                    'value' => $meanest !== null ? round(100 * $meanest) . '%' : '–',
                    'sub' => 'Across learners with assessed topics',
                    'accent' => true,
                ],
                [
                    'label' => get_string('tile:withweak', 'local_microlearning'),
                    'value' => (string) $withweak,
                    'sub' => count($learners) ? round(100 * $withweak / count($learners)) . '% of learners need practice' : '',
                    'warn' => $withweak > 0,
                ],
                [
                    'label' => get_string('learners', 'local_microlearning'),
                    'value' => (string) count($learners),
                    'sub' => "{$withanswers} active · avg progress "
                        . ($progress ? knowledge_display::percent(array_sum($progress) / count($progress)) : '–'),
                ],
                [
                    'label' => 'Observed accuracy (history)',
                    'value' => $answers ? knowledge_display::percent($correct / $answers) : '–',
                    'sub' => $answers ? number_format($correct) . ' / ' . number_format($answers) . ' answers' : 'No answers yet',
                ],
            ],
            'levels' => knowledge_display::segmented_levels($levelcounts),
            'leveldoughnut' => knowledge_display::level_doughnut($output, $levelcounts,
                get_string('triedlevels', 'local_microlearning')),
            'unitchart' => $unitchart,
            'untried' => (int) ($levelcounts['not_assessed'] ?? 0) + (int) ($levelcounts[''] ?? 0),
            'heatmap' => $this->heatmap($units, $dimensions),
            'ramplegend' => knowledge_display::ramp_legend(),
            'hardest' => $this->hardest($dimensions),
            'dimensionchart' => $this->dimension_chart($output, $dimensions),
            'histogram' => $this->histogram($output, $learners),
            'kcexplorer' => $kcexplorer,
        ] + $this->learner_list($output, $learners);
    }

    protected function structure_from_stats(array $kcstats): array {
        $units = [];
        $dimensions = [];
        foreach ($kcstats as $row) {
            if ($row->unitnumber !== null && !isset($units[(int) $row->unitnumber])) {
                $units[(int) $row->unitnumber] = $row->topic ?: get_string('unitn', 'local_microlearning', $row->unitnumber);
            }
            if ($row->kcdimension) {
                $dimensions[$row->kcdimension] = true;
            }
        }
        ksort($units);
        return [$units, array_keys($dimensions)];
    }

    protected function kc_explorer(array $kcstats, array $weaklearners, array $units, array $dimensions): array {
        $initialunit = array_key_first($units) ?? 0;
        $unitweak = [];
        $rows = [];
        $totalwithweak = 0;

        foreach ($kcstats as $kc) {
            $unitnum = (int) ($kc->unitnumber ?? 0);
            $learners = (int) $kc->learners;
            $strong = (int) $kc->strongcount;
            $dev = (int) $kc->developingcount;
            $weak = (int) $kc->weakcount;
            $started = (int) $kc->startedcount;
            if ($weak > 0) {
                $totalwithweak++;
                $unitweak[$unitnum] = ($unitweak[$unitnum] ?? 0) + 1;
            }
            $acc = $kc->meanaccuracy !== null ? (float) $kc->meanaccuracy : null;
            $accpct = $acc !== null ? (int) round(100 * $acc) : -1;
            $pred = $kc->meanpredicted !== null ? (int) round(100 * (float) $kc->meanpredicted) : -1;
            $denom = max(1, $learners);

            $segments = [];
            foreach (['strong' => $strong, 'developing' => $dev, 'weak' => $weak, 'started' => $started] as $lvl => $cnt) {
                if ($cnt > 0) {
                    $segments[] = [
                        'level' => $lvl,
                        'width' => round(100 * $cnt / $denom, 1),
                        'label' => knowledge_display::level_name($lvl) . ': ' . $cnt,
                    ];
                }
            }

            $struggling = [];
            foreach ($weaklearners[$kc->kcid] ?? [] as $wl) {
                $struggling[] = [
                    'name' => fullname($wl),
                    'url' => (new \moodle_url('/local/microlearning/profile.php', [
                        'id' => $this->course->id,
                        'userid' => (int) $wl->userid,
                    ]))->out(false),
                    'score' => "{$wl->correctcount}/{$wl->attemptcount}",
                    'pct' => round(100 * (float) ($wl->predictedcorrectness ?? $wl->observedaccuracy)) . '%',
                ];
            }

            $rows[] = [
                'kcid' => $kc->kcid,
                'name' => $kc->kcname,
                'searchtext' => \core_text::strtolower($kc->kcname . ' ' . $kc->kcid . ' ' . $kc->kcdimension . ' ' . ($kc->topic ?? '')),
                'unitnumber' => $unitnum,
                'unitshort' => get_string('unitn', 'local_microlearning', $unitnum),
                'dimensionslug' => $kc->kcdimension,
                'dimension' => knowledge_display::dimension_name($kc->kcdimension),
                'dimensioncolor' => knowledge_display::dimension_color((string) $kc->kcdimension, $dimensions),
                'learners' => $learners,
                'totalanswers' => (int) $kc->totalanswers,
                'accnum' => $accpct,
                'acclabel' => $acc !== null ? "{$accpct}%" : '–',
                'prednum' => $pred,
                'predlabel' => $pred >= 0 ? "{$pred}%" : '–',
                'strong' => $strong,
                'developing' => $dev,
                'weak' => $weak,
                'hasweak' => $weak > 0,
                'started' => $started,
                'segments' => $segments,
                'struggling' => $struggling,
                'hasstruggling' => !empty($struggling),
                'moreweak' => max(0, $weak - count($struggling)),
                'kcorder' => (int) ($kc->kcorder ?? 999),
            ];
        }

        $unitfilters = array_map(fn($n) => [
            'number' => $n,
            'short' => get_string('unitn', 'local_microlearning', $n),
            'name' => $units[$n],
            'active' => $n === $initialunit,
            'weak' => $unitweak[$n] ?? 0,
        ], array_keys($units));

        $skillfilters = array_map(fn($d) => [
            'slug' => $d,
            'name' => knowledge_display::dimension_name($d),
            'color' => knowledge_display::dimension_color($d, $dimensions),
        ], $dimensions);

        return [
            'initialunit' => $initialunit,
            'unitfilters' => $unitfilters,
            'hasmultipleunits' => count($unitfilters) > 1,
            'skillfilters' => $skillfilters,
            'totalwithweak' => $totalwithweak,
            'totalcount' => count($rows),
            'rows' => $rows,
        ];
    }

    /**
     * Class mean KT estimated understanding per skill (min MIN_COHORT learners).
     */
    protected function dimension_chart(renderer_base $output, array $dimensions): ?string {
        $means = repository::cohort_dimension_means($this->snapshot->id, $this->population, self::MIN_COHORT,
            $this->groupid);
        $values = array_map(fn($row) => (float) ($row->meanpredicted ?? $row->mean), $means);
        if (!array_filter($values, fn($v) => $v !== null)) {
            return null;
        }
        $series = new \core\chart_series('Mean estimated understanding (%)',
            array_map(fn($d) => isset($values[$d]) ? round(100 * $values[$d]) : null, $dimensions));
        $series->set_colors(array_map(fn($d) => knowledge_display::dimension_color($d, $dimensions), $dimensions));
        $chart = new \core\chart_bar();
        $chart->set_horizontal(true);
        $chart->add_series($series);
        $chart->set_legend_options(['display' => false]);
        $chart->set_labels(array_map([knowledge_display::class, 'dimension_name'], $dimensions));
        $axis = $chart->get_xaxis(0, true);
        $axis->set_min(0);
        $axis->set_max(100);
        $axis->set_stepsize(20);
        $axis->set_label('Estimated understanding (%)');
        return $output->render($chart);
    }

    /**
     * Distribution of active learners by mean KT estimated understanding band.
     */
    protected function histogram(renderer_base $output, array $learners): ?string {
        $bins = array_fill(0, 5, 0);
        $any = false;
        foreach ($learners as $learner) {
            if ($learner->answers > 0) {
                $val = $learner->meanpredicted !== null
                    ? (float) $learner->meanpredicted
                    : ($learner->correct / $learner->answers);
                $bins[min(4, max(0, (int) floor(5 * $val)))]++;
                $any = true;
            }
        }
        if (!$any) {
            return null;
        }
        $series = new \core\chart_series(get_string('learners', 'local_microlearning'), $bins);
        $series->set_colors(knowledge_display::RAMP);
        $chart = new \core\chart_bar();
        $chart->add_series($series);
        $chart->set_labels(array_map(fn($i) => (20 * $i) . '–' . (20 * ($i + 1)) . ' %', range(0, 4)));
        $chart->set_legend_options(['display' => false]);
        $chart->get_xaxis(0, true)->set_label('Mean estimated understanding');
        $axis = $chart->get_yaxis(0, true);
        $axis->set_label(get_string('learners', 'local_microlearning'));
        $axis->set_min(0);
        return $output->render($chart);
    }

    /**
     * Unit x Skill heatmap powered by class mean KT estimated understanding (accuracy in tooltip).
     */
    protected function heatmap(array $units, array $dimensions): array {
        $means = [];
        foreach (repository::cohort_skill_means($this->snapshot->id, $this->population, self::MIN_COHORT,
                $this->groupid) as $row) {
            $means[(int) $row->unitnumber][$row->kcdimension] = $row;
        }
        $rows = [];
        foreach ($units as $number => $name) {
            $row = ['number' => $number, 'name' => $name, 'cells' => []];
            foreach ($dimensions as $dimension) {
                $cell = $means[$number][$dimension] ?? null;
                $est = $cell ? (float) ($cell->meanpredicted ?? $cell->mean) : null;
                $detail = $cell ? get_string('heat:learners', 'local_microlearning', (int) $cell->learners) : '';
                $tooltip = knowledge_display::dimension_name($dimension) . ' · ' . $name . ': ' . ($cell
                    ? knowledge_display::percent($est) . ' estimated understanding (observed accuracy '
                        . knowledge_display::percent($cell->mean) . '), ' . $detail
                    : get_string('heat:toofew', 'local_microlearning', self::MIN_COHORT));
                $row['cells'][] = knowledge_display::heat_cell($est, $detail, $tooltip) + [
                    'unitnumber' => $number,
                    'dimensionslug' => $dimension,
                ];
            }
            $rows[] = $row;
        }
        return [
            'columns' => array_map(fn($d) => [
                'slug' => $d,
                'name' => knowledge_display::dimension_name($d),
                'color' => knowledge_display::dimension_color($d, $dimensions),
            ], $dimensions),
            'rows' => $rows,
        ];
    }

    protected function hardest(array $dimensions): array {
        $topics = repository::weak_kcs($this->snapshot->id, 6, $this->population, $this->groupid);
        return array_map(fn($kc) => [
            'kcid' => $kc->kcid,
            'name' => $kc->kcname,
            'unitnumber' => (int) ($kc->unitnumber ?? 0),
            'dimensionslug' => $kc->kcdimension,
            'dimensioncolor' => knowledge_display::dimension_color((string) $kc->kcdimension, $dimensions),
            'detail' => knowledge_display::dimension_name($kc->kcdimension) . ' · '
                . get_string('unitn', 'local_microlearning', (int) ($kc->unitnumber ?? 0)),
            'width' => $kc->learners ? round(100 * $kc->concerns / $kc->learners) : 0,
            'weak' => (int) $kc->concerns,
            'learners' => (int) $kc->learners,
            'meanest' => knowledge_display::percent($kc->meanpredicted ?? $kc->meanaccuracy),
        ], $topics);
    }

    protected function learner_list(renderer_base $output, array $learners): array {
        $search = trim(\core_text::strtolower($this->list['search']));
        if ($search !== '') {
            $learners = array_values(array_filter($learners,
                fn($l) => str_contains(\core_text::strtolower(fullname($l)), $search)));
        }
        $sort = in_array($this->list['sort'], self::SORTS) ? $this->list['sort'] : 'weak';
        $estscore = fn($l) => $l->meanpredicted !== null
            ? (float) $l->meanpredicted
            : ($l->answers ? $l->correct / $l->answers : -1);
        usort($learners, match ($sort) {
            'correct' => fn($a, $b) => [$estscore($a), fullname($a)] <=> [$estscore($b), fullname($b)],
            'answered' => fn($a, $b) => [-(int) $a->topicsanswered, fullname($a)] <=> [-(int) $b->topicsanswered, fullname($b)],
            'name' => fn($a, $b) => strnatcasecmp(fullname($a), fullname($b)),
            'refreshed' => fn($a, $b) => [-(int) $a->timerefreshed, fullname($a)] <=> [-(int) $b->timerefreshed, fullname($b)],
            default => fn($a, $b) => [-(int) $a->weaktopics, $estscore($a), fullname($a)] <=> [-(int) $b->weaktopics, $estscore($b), fullname($b)],
        });

        $total = count($learners);
        $perpage = max(1, (int) $this->list['perpage']);
        $page = min(max(0, (int) $this->list['page']), max(0, (int) ceil($total / $perpage) - 1));
        $weakest = repository::weakest_dimensions($this->snapshot->id);
        $pendingusers = repository::pending_refresh_users($this->course->id);

        $rows = [];
        foreach (array_slice($learners, $page * $perpage, $perpage) as $learner) {
            $dimension = $weakest[$learner->userid] ?? null;
            $topics = max(1, (int) $learner->topics);
            $levels = [
                'strong' => (int) $learner->strongtopics,
                'developing' => (int) $learner->developingtopics,
                'weak' => (int) $learner->weaktopics,
                'started' => (int) $learner->startedtopics,
            ];
            $levels['not_assessed'] = max(0, (int) $learner->topics - array_sum($levels));
            $segments = [];
            foreach ($levels as $level => $count) {
                if ($count) {
                    $segments[] = knowledge_display::level_badge($level) + [
                        'count' => $count,
                        'width' => round(100 * $count / $topics, 2),
                    ];
                }
            }
            $est = $learner->meanpredicted !== null ? (float) $learner->meanpredicted : null;
            $weakdimscore = $dimension ? ($dimension->meanpredicted ?? $dimension->meanobserved) : null;
            $rows[] = [
                'name' => fullname($learner),
                'picture' => $output->user_picture((object) (['id' => (int) $learner->userid] + (array) $learner),
                    ['size' => 32, 'link' => false]),
                'url' => (new \moodle_url('/local/microlearning/profile.php',
                    ['id' => $this->course->id, 'userid' => $learner->userid]))->out(false),
                'simulated' => $learner->population === repository::POPULATION_SIMULATED,
                'answered' => "{$learner->topicsanswered} / {$learner->topics}",
                'estlabel' => $est !== null ? knowledge_display::percent($est) : '–',
                'estwidth' => $est !== null ? round(100 * $est) : 0,
                'hasest' => $est !== null,
                'segments' => $segments,
                'levelsummary' => implode(', ', array_map(fn($s) => "{$s['name']}: {$s['count']}", $segments)),
                'weak' => (int) $learner->weaktopics,
                'strong' => (int) $learner->strongtopics,
                'progress' => knowledge_display::percent($learner->courseprogress),
                'weakestskill' => $dimension ? knowledge_display::dimension_name($dimension->dimension) . ' ('
                    . knowledge_display::percent($weakdimscore) . ')' : '–',
                'refreshed' => $learner->timerefreshed ? userdate($learner->timerefreshed,
                    get_string('strftimedatetimeshort', 'langconfig')) : '–',
                'pending' => isset($pendingusers[(int) $learner->userid]),
            ];
        }

        $listurl = new \moodle_url($this->baseurl, [
            'search' => $this->list['search'],
            'sort' => $sort,
            'perpage' => $perpage,
        ]);
        return [
            'learners' => $rows,
            'learnercount' => $total,
            'pagingbar' => $output->render(new \paging_bar($total, $page, $perpage, $listurl)),
            'search' => $this->list['search'],
            'sorts' => array_map(fn($key) => [
                'value' => $key,
                'name' => $key === 'correct' ? 'Lowest estimated understanding' : get_string('sort:' . $key, 'local_microlearning'),
                'selected' => $key === $sort,
            ], self::SORTS),
            'perpages' => array_map(fn($n) => ['value' => $n, 'selected' => $n === $perpage], [10, 25, 50, 100]),
            'formaction' => $this->baseurl->out_omit_querystring(),
            'hidden' => array_map(fn($k, $v) => ['name' => $k, 'value' => $v],
                array_keys($this->baseurl->params()), array_values($this->baseurl->params())),
            'rangetext' => $total ? get_string('showingrange', 'local_microlearning', (object) [
                'from' => $page * $perpage + 1,
                'to' => min($total, ($page + 1) * $perpage),
                'total' => $total,
            ]) : '',
        ];
    }
}
