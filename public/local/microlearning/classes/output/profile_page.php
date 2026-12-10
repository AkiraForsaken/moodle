<?php
// This file is part of Moodle - http://moodle.org/

namespace local_microlearning\output;

use local_microlearning\local\recommendation_window;
use local_microlearning\local\repository;
use renderable;
use renderer_base;
use templatable;

/**
 * One learner's knowledge profile: single-column stacked sections with sticky jump-nav,
 * unified KT "Estimated understanding" strictly over assessed topics (never diluted by
 * untried 44.5% cold-start priors), confirmed weak topics + early watch (< 3 answers),
 * paginated topic explorer, and properly constrained full-width charts.
 *
 * @package    local_microlearning
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class profile_page implements renderable, templatable {
    const MIN_COHORT = 5;

    protected $course;
    protected $user;
    protected $snapshot;
    protected $profile;
    protected $unit;
    protected $self;

    public function __construct(
        \stdClass $course,
        \stdClass $user,
        \stdClass $snapshot,
        \stdClass $profile,
        ?int $unit,
        bool $self = false
    ) {
        $this->course = $course;
        $this->user = $user;
        $this->snapshot = $snapshot;
        $this->profile = $profile;
        $this->unit = $unit;
        $this->self = $self;
    }

    public function export_for_template(renderer_base $output): array {
        $states = repository::kc_states($this->snapshot->id, $this->user->id);
        usort($states, fn($a, $b) => [(int) $a->unitnumber, (int) $a->kcorder, $a->kcid]
            <=> [(int) $b->unitnumber, (int) $b->kcorder, $b->kcid]);
        $dimensions = $this->dimension_order($states);
        $units = $this->units($states);
        $unit = $this->unit !== null && isset($units[$this->unit]) ? $this->unit : $this->current_unit($states, $units);

        $counts = array_fill_keys(knowledge_display::LEVELS, 0);
        $answers = 0;
        $correct = 0;
        $predassessed = [];
        $kcquizbyid = [];
        foreach ($states as $state) {
            $counts[$state->knowledgelevel ?: 'not_assessed']++;
            $answers += (int) $state->attemptcount;
            $correct += (int) $state->correctcount;
            if (!empty($state->quizcmid)) {
                $kcquizbyid[(string) $state->kcid] = (int) $state->quizcmid;
            }
            if ((int) $state->attemptcount > 0 && $state->predictedcorrectness !== null) {
                $predassessed[] = (float) $state->predictedcorrectness;
            }
        }
        $assessed = count($states) - $counts['not_assessed'];
        $meanest = !empty($predassessed) ? array_sum($predassessed) / count($predassessed) : null;

        $modinfo = get_fast_modinfo($this->course);
        $link = function (?int $cmid) use ($modinfo): ?array {
            $cm = $cmid ? ($modinfo->cms[$cmid] ?? null) : null;
            return $cm && $cm->uservisible && $cm->url
                ? ['name' => $cm->get_formatted_name(), 'url' => $cm->url->out(false)] : null;
        };

        $attempts = repository::attempts($this->snapshot->id, $this->user->id);
        $attemptbycm = [];
        foreach ($attempts as $att) {
            $attemptbycm[(int) $att->cmid] = $att;
        }

        $unitcounts = [];
        foreach ($states as $state) {
            $u = (int) $state->unitnumber;
            $lvl = $state->knowledgelevel ?: 'not_assessed';
            $unitcounts[$u][$lvl] = ($unitcounts[$u][$lvl] ?? 0) + 1;
        }

        $weakall = $this->weak_topics($states, $link, $dimensions);
        $weak = array_slice($weakall, 0, 3);
        $earlywatchall = $this->early_watch($states, $link, $dimensions);
        $earlywatchcompact = count($weakall) >= 3 && !empty($earlywatchall);
        $earlywatch = $earlywatchcompact ? [] : array_slice($earlywatchall, 0, 3);
        $strengthsall = $this->strengths($states);
        $strengths = array_slice($strengthsall, 0, 4);
        $estimates = $this->self ? [] : $this->estimated_concerns($states, $link, $dimensions);
        $alltopics = array_values(array_map(fn($state) => $this->topic_row($state, $link, $dimensions), $states));
        $quizchart = $this->quiz_chart($output, $attempts);

        $skillfilters = array_map(fn($d) => [
            'slug' => $d,
            'name' => knowledge_display::dimension_name($d),
            'color' => knowledge_display::dimension_color($d, $dimensions),
        ], $dimensions);

        $unitfilters = array_map(fn($number) => [
            'number' => $number,
            'short' => get_string('unitn', 'local_microlearning', $number),
            'name' => $units[$number],
            'active' => $number === $unit,
            'weak' => (int) ($unitcounts[$number]['weak'] ?? 0),
        ], array_keys($units));

        return [
            'self' => $this->self,
            'teacher' => !$this->self,
            'hero' => $this->hero($output, $assessed, count($states), $answers, $correct, $meanest),
            'levels' => knowledge_display::segmented_levels($counts),
            'leveldoughnut' => knowledge_display::level_doughnut($output, $counts,
                get_string('triedlevels', 'local_microlearning')),
            'untried' => (int) $counts['not_assessed'],
            'journey' => knowledge_display::journey($units, $unitcounts),
            'hasjourney' => !empty($units),
            'skillcards' => $this->skill_cards($states, $dimensions),
            'dimensionchart' => $this->self ? null : $this->dimension_chart($output, $states, $dimensions),
            'heatmap' => $this->heatmap($states, $dimensions, $units),
            'ramplegend' => knowledge_display::ramp_legend(),
            'initialunit' => $unit ?? 0,
            'unitfilters' => $unitfilters,
            'hasmultipleunits' => count($unitfilters) > 1,
            'skillfilters' => $skillfilters,
            'weakcount' => (int) $counts['weak'],
            'weakmore' => max(0, count($weakall) - count($weak)),
            'hasweakmore' => count($weakall) > count($weak),
            'earlywatchcount' => count($earlywatchall),
            'earlywatchmore' => max(0, count($earlywatchall) - count($earlywatch)),
            'hasearlywatchmore' => count($earlywatchall) > count($earlywatch),
            'strongcount' => count($strengthsall),
            'strongmore' => max(0, count($strengthsall) - count($strengths)),
            'hasstrongmore' => count($strengthsall) > count($strengths),
            'totaltopics' => count($alltopics),
            'alltopics' => $alltopics,
            'weak' => $weak,
            'hasweak' => !empty($weak),
            'earlywatch' => $earlywatch,
            'hasearlywatch' => !empty($earlywatch),
            'earlywatchcompact' => $earlywatchcompact,
            'hasanyconcern' => !empty($weak) || !empty($earlywatchall),
            'estimates' => $estimates,
            'hasestimates' => !empty($estimates),
            'strengths' => $strengths,
            'hasstrengths' => !empty($strengths),
            'quizchart' => $quizchart,
            'hasquizchart' => $quizchart !== null,
            'now' => $this->now($modinfo, $attemptbycm, $kcquizbyid),
            'engagement' => $this->engagement(),
            'estimatorbadge' => $this->self ? null : $this->estimator_badge(),
        ];
    }

    protected function estimator_badge(): array {
        $phase = (int) ($this->profile->knowledgephase ?? 1);
        $model = (string) ($this->profile->knowledgemodel ?? 'bkt');
        $label = match (true) {
            $phase === 3 => strtoupper($model) . ' (Promoted)',
            $phase === 2 && str_contains($model, 'fitted') => 'Fitted BKT (Stage 2)',
            $phase === 2 => 'BKT (Stage 2)',
            default => 'Default BKT (Cold start)',
        };
        return [
            'label' => $label,
            'phase' => $phase,
            'tone' => $phase === 3 ? 'success' : ($phase === 2 ? 'info' : 'neutral'),
        ];
    }

    protected function hero(
        renderer_base $output,
        int $assessed,
        int $topics,
        int $answers,
        int $correct,
        ?float $meanest
    ): array {
        $progress = $this->profile->courseprogress === null ? 0.0 : (float) $this->profile->courseprogress;
        $progresspct = (int) round(100 * $progress);
        $p = $this->profile;
        return [
            'picture' => $output->user_picture($this->user, [
                'size' => 64,
                'link' => !$this->self,
                'courseid' => $this->course->id,
                'class' => 'ml-avatar',
            ]),
            'name' => fullname($this->user),
            'course' => format_string($this->course->fullname),
            'progress' => $progresspct,
            'refreshed' => userdate(
                $p->timerefreshed ?: $this->snapshot->timegenerated,
                get_string('strftimedatetimeshort', 'langconfig')
            ),
            'stats' => [
                [
                    'label' => 'Avg. estimated understanding',
                    'value' => $meanest !== null ? round(100 * $meanest) . '%' : '–',
                    'sub' => $assessed > 0 ? "Across {$assessed} assessed " . ($assessed === 1 ? 'topic' : 'topics') : 'No assessed topics yet',
                    'accent' => true,
                ],
                [
                    'label' => get_string('tile:assessed', 'local_microlearning'),
                    'value' => "{$assessed} / {$topics}",
                    'sub' => $topics ? round(100 * $assessed / $topics) . '% of course topics tried' : '',
                ],
                [
                    'label' => 'Observed accuracy (history)',
                    'value' => $answers ? knowledge_display::percent($correct / $answers) : '–',
                    'sub' => $answers ? "{$correct} of {$answers} answers" : 'No answers yet',
                ],
                [
                    'label' => get_string('quizattempts', 'local_microlearning'),
                    'value' => $p->quizattempts !== null ? (string) $p->quizattempts : '0',
                    'sub' => ($p->learningdays ?? 0) . ' study ' . ((int) ($p->learningdays ?? 0) === 1 ? 'day' : 'days')
                        . ($p->learningseconds ? ' · ' . format_time((int) $p->learningseconds) : ''),
                ],
            ],
        ];
    }

    /**
     * Skill Knowledge Profile computed strictly over assessed topics (attemptcount > 0)
     * so untried cold-start priors never dilute a learner's skill score.
     */
    protected function skill_cards(array $states, array $order): array {
        $bydim = [];
        foreach ($states as $s) {
            $d = (string) $s->kcdimension;
            if ($d === '') {
                continue;
            }
            if (!isset($bydim[$d])) {
                $bydim[$d] = ['total' => 0, 'tried' => 0, 'weak' => 0, 'strong' => 0, 'preds' => [], 'obs' => []];
            }
            $bydim[$d]['total']++;
            if ((int) $s->attemptcount > 0) {
                $bydim[$d]['tried']++;
                if ($s->predictedcorrectness !== null) {
                    $bydim[$d]['preds'][] = (float) $s->predictedcorrectness;
                }
                if ($s->observedaccuracy !== null) {
                    $bydim[$d]['obs'][] = (float) $s->observedaccuracy;
                }
            }
            if ($s->knowledgelevel === 'weak') {
                $bydim[$d]['weak']++;
            } else if ($s->knowledgelevel === 'strong') {
                $bydim[$d]['strong']++;
            }
        }

        $cohortmeans = [];
        if (!$this->self) {
            $cohortmeans = repository::cohort_dimension_means(
                $this->snapshot->id,
                $this->profile->population,
                self::MIN_COHORT
            );
        }

        $cards = [];
        foreach ($order as $dim) {
            $g = $bydim[$dim] ?? ['total' => 0, 'tried' => 0, 'weak' => 0, 'strong' => 0, 'preds' => [], 'obs' => []];
            $predpct = !empty($g['preds']) ? (int) round(100 * array_sum($g['preds']) / count($g['preds'])) : null;
            $accpct = !empty($g['obs']) ? (int) round(100 * array_sum($g['obs']) / count($g['obs'])) : null;
            $cohort = isset($cohortmeans[$dim])
                ? (int) round(100 * (float) ($cohortmeans[$dim]->meanpredicted ?? $cohortmeans[$dim]->mean))
                : null;
            $cards[] = [
                'slug' => $dim,
                'name' => knowledge_display::dimension_name($dim),
                'color' => knowledge_display::dimension_color($dim, $order),
                'haspred' => $predpct !== null,
                'predpct' => $predpct ?? 0,
                'predlabel' => $predpct !== null ? "{$predpct}%" : '–',
                'hasacc' => $accpct !== null,
                'accpct' => $accpct ?? 0,
                'acclabel' => $accpct !== null ? "{$accpct}%" : '–',
                'tried' => $g['tried'],
                'total' => $g['total'],
                'weak' => $g['weak'],
                'hasweak' => $g['weak'] > 0,
                'strong' => $g['strong'],
                'cohortpct' => $cohort,
                'hascohort' => $cohort !== null,
            ];
        }
        return $cards;
    }

    protected function dimension_order(array $states): array {
        $order = [];
        foreach ($states as $state) {
            if ($state->kcdimension) {
                $order[$state->kcdimension] = true;
            }
        }
        return array_keys($order);
    }

    protected function units(array $states): array {
        $units = [];
        foreach ($states as $state) {
            if ($state->unitnumber !== null && !isset($units[(int) $state->unitnumber])) {
                $units[(int) $state->unitnumber] = $state->topic ?: get_string('unitn', 'local_microlearning',
                    $state->unitnumber);
            }
        }
        ksort($units);
        return $units;
    }

    protected function current_unit(array $states, array $units): ?int {
        $latest = null;
        foreach ($states as $state) {
            if ($state->lastattempt && (!$latest || $state->lastattempt > $latest->lastattempt)) {
                $latest = $state;
            }
        }
        return $latest ? (int) $latest->unitnumber : (array_key_first($units) ?? null);
    }

    protected function dimension_chart(renderer_base $output, array $states, array $order): ?string {
        $preds = [];
        foreach ($states as $s) {
            if ((int) $s->attemptcount > 0 && $s->kcdimension && $s->predictedcorrectness !== null) {
                $preds[$s->kcdimension][] = (float) $s->predictedcorrectness;
            }
        }
        $mine = [];
        foreach ($order as $d) {
            $mine[$d] = !empty($preds[$d]) ? array_sum($preds[$d]) / count($preds[$d]) : null;
        }
        $cohort = null;
        if (!$this->self) {
            $means = repository::cohort_dimension_means($this->snapshot->id, $this->profile->population, self::MIN_COHORT);
            $cohort = $means ? array_map(fn($row) => (float) ($row->meanpredicted ?? $row->mean), $means) : null;
        }
        return knowledge_display::dimension_chart(
            $output,
            $order,
            $mine,
            get_string('chart:learner', 'local_microlearning'),
            $cohort,
            get_string('chart:cohort', 'local_microlearning')
        );
    }

    /**
     * Unit x Skill heatmap computed strictly over assessed KCs (attemptcount > 0).
     */
    protected function heatmap(array $states, array $dimensions, array $units): array {
        $cells = [];
        foreach ($states as $s) {
            $u = (int) $s->unitnumber;
            $d = (string) $s->kcdimension;
            if (!isset($cells[$u][$d])) {
                $cells[$u][$d] = ['total' => 0, 'answered' => 0, 'preds' => [], 'obs' => []];
            }
            $cells[$u][$d]['total']++;
            if ((int) $s->attemptcount > 0) {
                $cells[$u][$d]['answered']++;
                if ($s->predictedcorrectness !== null) {
                    $cells[$u][$d]['preds'][] = (float) $s->predictedcorrectness;
                }
                if ($s->observedaccuracy !== null) {
                    $cells[$u][$d]['obs'][] = (float) $s->observedaccuracy;
                }
            }
        }
        $rows = [];
        foreach ($units as $number => $name) {
            $row = ['number' => $number, 'name' => $name, 'cells' => []];
            foreach ($dimensions as $dimension) {
                $c = $cells[$number][$dimension] ?? ['total' => 0, 'answered' => 0, 'preds' => [], 'obs' => []];
                $detail = $c['total'] > 0 ? get_string('heat:answered', 'local_microlearning',
                    (object) ['answered' => $c['answered'], 'topics' => $c['total']]) : '';
                $share = !empty($c['preds']) ? array_sum($c['preds']) / count($c['preds']) : null;
                $obsmean = !empty($c['obs']) ? array_sum($c['obs']) / count($c['obs']) : null;
                $obsnote = $obsmean !== null ? ', observed accuracy ' . knowledge_display::percent($obsmean) : '';
                $tooltip = knowledge_display::dimension_name($dimension) . ' · ' . $name . ': '
                    . ($share === null ? get_string('heat:none', 'local_microlearning')
                        : knowledge_display::percent($share) . ' estimated understanding' . $obsnote
                        . ' (' . $detail . ')');
                $row['cells'][] = knowledge_display::heat_cell($share, $detail, $tooltip) + [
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

    protected function topic_row(\stdClass $state, callable $link, array $dimensions): array {
        $answered = (int) $state->attemptcount > 0;
        $level = $state->knowledgelevel ?: 'not_assessed';
        $unitnum = (int) $state->unitnumber;
        $pct = $answered ? (int) round(100 * (float) $state->observedaccuracy) : 0;
        // Untried topics (0 answers) hold only the shared cold-start prior; display '–', never '45%'.
        $pred = ($answered && $state->predictedcorrectness !== null)
            ? (int) round(100 * (float) $state->predictedcorrectness)
            : null;
        return [
            'kcid' => $state->kcid,
            'name' => $state->kcname,
            'searchtext' => \core_text::strtolower($state->kcname . ' ' . $state->kcdimension . ' ' . ($state->topic ?? '')),
            'unitnumber' => $unitnum,
            'unitshort' => get_string('unitn', 'local_microlearning', $unitnum),
            'unitname' => $state->topic ?: get_string('unitn', 'local_microlearning', $unitnum),
            'dimensionslug' => $state->kcdimension,
            'dimension' => knowledge_display::dimension_name($state->kcdimension),
            'dimensioncolor' => knowledge_display::dimension_color((string) $state->kcdimension, $dimensions),
            'level' => $level,
            'badge' => knowledge_display::level_badge($level),
            'answered' => $answered,
            'isearlywatch' => $answered && $state->concernstatus === repository::CONCERN_PREDICTION,
            'width' => $pred !== null ? $pred : $pct,
            'pctlabel' => $answered ? "{$pct}%" : '–',
            'figure' => $answered ? "{$state->correctcount}/{$state->attemptcount}" : '',
            'haspred' => $pred !== null,
            'predpct' => $pred ?? 0,
            'predlabel' => $pred !== null ? "{$pred}%" : '–',
            'last' => $state->lastattempt
                ? userdate($state->lastattempt, get_string('strftimedateshort', 'langconfig')) : '',
            'lesson' => $link($state->lessoncmid ? (int) $state->lessoncmid : null),
            'quiz' => $link($state->quizcmid ? (int) $state->quizcmid : null),
        ];
    }

    protected function weak_topics(array $states, callable $link, array $dimensions): array {
        $weak = array_filter($states, fn($s) => $s->concernstatus === repository::CONCERN_EVIDENCE);
        usort($weak, fn($a, $b) => [(float) ($a->predictedcorrectness ?? $a->observedaccuracy ?? 1), -(int) $a->attemptcount]
            <=> [(float) ($b->predictedcorrectness ?? $b->observedaccuracy ?? 1), -(int) $b->attemptcount]);
        return array_values(array_map(fn($state) => $this->topic_row($state, $link, $dimensions), $weak));
    }

    /**
     * Answered topics with < 3 answers whose estimated understanding is already below 60%
     * (shown as "Early watch" inside Weak topics so the page never contradicts itself).
     */
    protected function early_watch(array $states, callable $link, array $dimensions): array {
        $watch = array_filter($states, fn($s) =>
            (int) $s->attemptcount > 0
            && $s->concernstatus === repository::CONCERN_PREDICTION
        );
        usort($watch, fn($a, $b) => (float) ($a->predictedcorrectness ?? 1) <=> (float) ($b->predictedcorrectness ?? 1));
        return array_values(array_map(fn($state) => $this->topic_row($state, $link, $dimensions), $watch));
    }

    protected function estimated_concerns(array $states, callable $link, array $dimensions): array {
        if ((int) ($this->snapshot->modelphase ?? 1) < 2) {
            return [];
        }
        $estimated = array_filter($states, fn($s) =>
            (int) $s->attemptcount === 0
            && $s->concernstatus === repository::CONCERN_PREDICTION
            && $s->predictedcorrectness !== null
        );
        usort($estimated, fn($a, $b) => (float) $a->predictedcorrectness <=> (float) $b->predictedcorrectness);
        return array_map(function ($state) use ($link, $dimensions) {
            $row = $this->topic_row($state, $link, $dimensions);
            $row['predlabel'] = round(100 * (float) $state->predictedcorrectness) . '%';
            return $row;
        }, array_slice($estimated, 0, 4));
    }

    protected function strengths(array $states): array {
        $strong = array_filter($states, fn($s) => $s->knowledgelevel === 'strong');
        usort($strong, fn($a, $b) => [-(float) ($a->predictedcorrectness ?? $a->observedaccuracy ?? 0), -(int) $a->attemptcount]
            <=> [-(float) ($b->predictedcorrectness ?? $b->observedaccuracy ?? 0), -(int) $b->attemptcount]);
        return array_values(array_map(fn($s) => [
            'name' => $s->kcname,
            'unitshort' => get_string('unitn', 'local_microlearning', (int) $s->unitnumber),
            'figure' => round(100 * (float) ($s->predictedcorrectness ?? $s->observedaccuracy)) . '%',
        ], $strong));
    }

    protected function quiz_chart(renderer_base $output, array $attempts): ?string {
        if (!$attempts) {
            return null;
        }
        $modinfo = get_fast_modinfo($this->course);
        $labels = array_map(function ($attempt) use ($modinfo) {
            $cm = $modinfo->cms[$attempt->cmid] ?? null;
            $name = $cm ? $cm->get_formatted_name() : get_string('missingactivity', 'local_microlearning', $attempt->cmid);
            return userdate($attempt->timefinish, get_string('strftimedateshort', 'langconfig')) . ' · ' . $name
                . ($attempt->attempt > 1 ? ' (' . get_string('attemptn', 'local_microlearning', $attempt->attempt) . ')' : '');
        }, $attempts);
        $score = new \core\chart_series(get_string('chart:score', 'local_microlearning'),
            array_map(fn($a) => $a->score === null ? null : round(100 * $a->score), $attempts));
        $score->set_color(knowledge_display::LEARNER_COLOR);
        $chart = new \core\chart_line();
        $chart->add_series($score);
        $pass = array_map(fn($a) => $a->passfraction === null ? null : round(100 * $a->passfraction), $attempts);
        if (array_filter($pass, fn($v) => $v !== null)) {
            $mark = new \core\chart_series(get_string('chart:passmark', 'local_microlearning'), $pass);
            $mark->set_color(knowledge_display::REFERENCE_COLOR);
            $chart->add_series($mark);
        }
        $chart->set_labels($labels);
        $axis = $chart->get_yaxis(0, true);
        $axis->set_min(0);
        $axis->set_max(100);
        $axis->set_stepsize(20);
        $axis->set_label(get_string('chart:percentmarks', 'local_microlearning'));
        return $output->render($chart);
    }

    protected function now(\course_modinfo $modinfo, array $attemptbycm, array $kcquizbyid): array {
        $window = new recommendation_window($this->course, (int) $this->user->id, $this->snapshot);
        $items = [];
        foreach ($window->items() as $item) {
            $rec = $item['rec'];
            $cm = $item['cm'];
            $formatted = reason_display::format($rec, $cm, $modinfo, $this->self, $attemptbycm, $kcquizbyid);
            $evidence = [];
            if (!$this->self && $rec && !empty($rec->evidence)) {
                foreach ((array) json_decode($rec->evidence, true) as $key => $value) {
                    if ($value !== null && !is_array($value)) {
                        $evidence[] = "{$key}: {$value}";
                    }
                }
            }
            $items[] = $formatted + [
                'name' => $cm->get_formatted_name(),
                'url' => $cm->url->out(false),
                'evidence' => implode(' · ', $evidence),
                'hasevidence' => !empty($evidence),
                'main' => !$items,
            ];
        }
        $pending = repository::pending_refresh($this->course->id, $this->user->id);
        $done = count($window->done());
        return [
            'items' => $items,
            'hasitems' => (bool) $items,
            'status' => get_string('nowstatus', 'local_microlearning', (object) [
                'refreshed' => userdate($window->refreshed_at(), get_string('strftimedatetimeshort', 'langconfig')),
                'done' => $done,
                'left' => max(0, count($window->queue()) - $done),
            ]),
            'pending' => $pending && !$this->self ? get_string('refreshpending', 'local_microlearning', (object) [
                'reason' => get_string('reason:' . $pending->reason, 'local_microlearning'),
                'time' => userdate($pending->timecreated, get_string('strftimedatetimeshort', 'langconfig')),
            ]) : null,
        ];
    }

    protected function engagement(): array {
        $p = $this->profile;
        $rows = [
            ['courseprogress', knowledge_display::percent($p->courseprogress)],
            ['completedactivities', $p->completedactivities ?? '–'],
            ['quizattempts', $p->quizattempts ?? '–'],
            ['sessions', $p->sessioncount ?? '–'],
            ['learningdays', $p->learningdays ?? '–'],
            ['learningtime', $p->learningseconds === null ? '–' : format_time((int) $p->learningseconds)],
            ['lastactive', $p->lastactive ? userdate($p->lastactive) : '–'],
        ];
        return array_map(fn($row) => [
            'label' => get_string($row[0], 'local_microlearning'),
            'value' => (string) $row[1],
        ], $rows);
    }
}
