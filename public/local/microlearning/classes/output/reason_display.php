<?php
// This file is part of Moodle - http://moodle.org/

namespace local_microlearning\output;

use local_microlearning\local\recommendation_window;

/**
 * Formats recommendation records into crisp, 2-line adaptive coaching copy for
 * students (no raw numbers, no repeated full topic/quiz titles) while keeping
 * short clickable links to referenced checks/placements when helpful.
 *
 * Teacher view ($self = false) retains technical figures for inspection.
 *
 * @package    local_microlearning
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class reason_display {
    public static function format(
        ?\stdClass $rec,
        \cm_info $cm,
        \course_modinfo $modinfo,
        bool $self = true,
        array $attemptbycm = [],
        array $kcquizbyid = []
    ): array {
        $code = $rec ? (string) ($rec->reasoncode ?? '') : 'continue_course';
        $basis = $rec ? (string) ($rec->basis ?? 'course_order') : 'course_order';
        $evidence = $rec && !empty($rec->evidence) ? (array) json_decode($rec->evidence, true) : [];
        $remediation = $rec && $rec->recgroup === recommendation_window::GROUP_REMEDIATION;
        $isquiz = $cm->modname === 'quiz';
        $kindclass = $isquiz ? 'check' : 'learn';
        $kind = get_string('kind:' . ($isquiz ? 'quiz' : 'learn'), 'block_microlearning');

        $kcid = $rec && !empty($rec->kcid) ? (string) $rec->kcid : '';
        $refcmid = (int) (
            $evidence['check_quiz_module_id']
            ?? $evidence['quiz_module_id']
            ?? $evidence['upcoming_quiz_module_id']
            ?? ($kcid && isset($kcquizbyid[$kcid]) ? $kcquizbyid[$kcid] : 0)
        );
        $refcm = ($refcmid && $refcmid !== (int) $cm->id && isset($modinfo->cms[$refcmid]))
            ? $modinfo->cms[$refcmid]
            : null;
        $placementcm = self::find_placement_cm($modinfo, (int) $cm->sectionnum);

        $checklink = self::short_link($refcm, 'the last check');
        $upcominglink = self::short_link($refcm, 'the upcoming check');
        $placelink = self::short_link($placementcm, 'placement');

        $pred = isset($evidence['predicted_correctness'])
            ? (int) round(100 * (float) $evidence['predicted_correctness'])
            : null;
        $best = isset($evidence['quiz_best_score']) ? (int) round(100 * (float) $evidence['quiz_best_score']) : null;
        $needed = isset($evidence['quiz_pass_fraction']) ? (int) round(100 * (float) $evidence['quiz_pass_fraction']) : null;

        [$actiontag, $tone, $why, $act, $cta] = self::describe(
            $code,
            $evidence,
            $cm,
            $modinfo,
            $checklink,
            $upcominglink,
            $placelink,
            $pred,
            $best,
            $needed,
            $rec ? (string) ($rec->reasontext ?? '') : '',
            $isquiz,
            $self
        );

        $stuckcmid = (int) ($evidence['stuck_quiz_module_id'] ?? 0);
        if ($stuckcmid && empty($evidence['contingent']) && isset($modinfo->cms[$stuckcmid])) {
            $stucklink = self::short_link($modinfo->cms[$stuckcmid], 'the previous check');
            $why = 'Moving past ' . $stucklink . ' for now.' . ($why ? ' ' . $why : '');
        }

        $lines = [];
        if ($why !== '') {
            $lines[] = '<span class="ml-reason-why">' . $why . '</span>';
        }
        if ($act !== '') {
            $lines[] = '<span class="ml-reason-act">' . $act . '</span>';
        }
        $reasonhtml = implode('', $lines);

        if ($self) {
            $basislabel = match ($basis) {
                'evidence' => 'From your knowledge profile',
                'prediction' => 'Suggested for you',
                default => 'Course path',
            };
        } else {
            $basislabel = get_string('basis:' . $basis, 'local_microlearning');
        }

        return [
            'actiontag' => $actiontag,
            'tone' => $tone,
            'reasonhtml' => $reasonhtml,
            'basis' => $basislabel,
            'isestimate' => $basis === 'prediction',
            'remediation' => $remediation,
            'kindclass' => $kindclass,
            'kind' => $kind,
            'cta' => $cta,
        ];
    }

    /**
     * Short human link (e.g. "the last check" or "placement") without dumping long titles.
     */
    protected static function short_link(?\cm_info $cm, string $label): string {
        $safe = s($label);
        if ($cm && $cm->uservisible && $cm->url) {
            $title = s($cm->get_formatted_name());
            return '<a href="' . s($cm->url->out(false)) . '" class="ml-inline-ref" title="' . $title . '">' . $safe . '</a>';
        }
        return $safe;
    }

    protected static function find_placement_cm(\course_modinfo $modinfo, int $sectionnum): ?\cm_info {
        foreach ($modinfo->cms as $candidate) {
            if ((int) $candidate->sectionnum === $sectionnum
                    && $candidate->modname === 'quiz'
                    && str_starts_with((string) $candidate->idnumber, 'PLACEMENT-')) {
                return $candidate;
            }
        }
        return null;
    }

    /**
     * Build [actiontag, tone, why_line, action_line, cta] per reason code.
     *
     * @return array{0: string, 1: string, 2: string, 3: string, 4: string}
     */
    protected static function describe(
        string $code,
        array $evidence,
        \cm_info $cm,
        \course_modinfo $modinfo,
        string $checklink,
        string $upcominglink,
        string $placelink,
        ?int $pred,
        ?int $best,
        ?int $needed,
        string $fallbacktext,
        bool $isquiz,
        bool $self
    ): array {
        $contingent = !empty($evidence['contingent']);
        $capnext = !empty($evidence['retry_cap_next']);

        switch ($code) {
            case 'revise_before_retry':
                $why = "You didn't pass {$checklink}.";
                $act = $capnext
                    ? 'Review this lesson, then move forward and revisit later.'
                    : 'Review this lesson before retrying.';
                return ['Revise', 'revise', $why, $act, 'Review lesson'];

            case 'practice_before_retry':
                $why = $contingent
                    ? "You didn't pass {$checklink}."
                    : "Build confidence after {$checklink}.";
                $act = $capnext
                    ? 'Try this quick drill, then move forward for now.'
                    : 'Try this quick drill before retrying.';
                return ['Quick practice', 'revise', $why, $act, 'Start practice'];

            case 'retry_quiz':
                $lessons = (int) ($evidence['lessons_pending'] ?? 0);
                $practice = (int) ($evidence['practice_pending'] ?? 0);
                if ($contingent || $lessons > 0 || $practice > 0) {
                    $why = 'Revision steps are lined up above.';
                    $act = 'Finish them first, then retry this check.';
                } else if (!$self && $best !== null && $needed !== null) {
                    $why = "Revision complete (best <strong>{$best}%</strong>, pass <strong>{$needed}%</strong>).";
                    $act = 'Ready to retry this check quiz.';
                } else {
                    $why = 'Revision steps are complete.';
                    $act = 'Try this check quiz again.';
                }
                return ['Retry check', 'revise', $why, $act, 'Retry quiz'];

            case 'revisit_prerequisite':
                $why = "This builds an earlier foundation for {$checklink}.";
                $act = 'Refresh this earlier lesson first.';
                return ['Earlier topic', 'revise', $why, $act, 'Review foundation'];

            case 'review_weak_kc':
                $why = (!$self && $pred !== null)
                    ? "Estimated understanding is low (<strong>{$pred}%</strong>)."
                    : 'This topic still needs reinforcement.';
                $act = 'Revisit this short lesson to strengthen it.';
                return ['Needs review', 'revise', $why, $act, 'Review lesson'];

            case 'practice_weak_kc':
                $why = (!$self && $pred !== null)
                    ? "Lesson reviewed (estimated understanding: <strong>{$pred}%</strong>)."
                    : 'You reviewed this lesson recently.';
                $act = 'Check your progress with a quick practice.';
                return ['Practice', 'revise', $why, $act, 'Start practice'];

            case 'refresh_after_absence':
                $why = 'Welcome back after a break.';
                $act = 'Warm up here before continuing.';
                return ['Warm-up', 'prep', $why, $act, 'Quick warm-up'];

            case 'challenge_strong_kc':
                $why = (!$self && $pred !== null)
                    ? "Strong estimated understanding (<strong>{$pred}%</strong>) and passed {$checklink}."
                    : "Strong grasp after passing {$checklink}.";
                $act = 'Push further with harder questions.';
                return ['Challenge', 'challenge', $why, $act, 'Try challenge'];

            case 'prepare_predicted_difficulty':
                if ($self) {
                    $why = "This topic may be tricky ahead of {$upcominglink}.";
                    $act = 'Read this short lesson first to get ready.';
                    return ['Suggested prep', 'prep', $why, $act, 'Start prep'];
                }
                $why = $pred !== null
                    ? "Model estimates <strong>{$pred}%</strong> understanding ahead of {$upcominglink}."
                    : "Predicted difficulty ahead of {$upcominglink}.";
                $act = 'Preparation lesson recommended prior to check.';
                return ['Model prep', 'prep', $why, $act, 'Open lesson'];

            case 'take_placement':
                $why = 'Quick unit check before you begin.';
                $act = 'Unlock this unit and skip topics you already know.';
                return ['Placement', 'placement', $why, $act, 'Take placement'];

            case 'skip_to_check':
                $why = "Strong result on {$placelink}.";
                $act = 'Skip the lesson and go straight to this check.';
                return ['Skip ahead', 'challenge', $why, $act, 'Go to check'];

            case 'start_course':
                return ['Start here', 'forward', 'Ready to begin this course.', 'Open the first activity to start building your profile.', 'Start course'];

            case 'continue_course':
                $pasked = (int) ($evidence['placement_answers'] ?? 0);
                if ($pasked > 0) {
                    $why = "Recommended next based on your {$placelink}.";
                    $act = $isquiz ? 'Take this quiz to build your profile.' : 'Work through this lesson next.';
                } else {
                    $why = 'Next activity in your learning path.';
                    $act = $isquiz ? 'Continue with this quiz.' : 'Continue with this lesson.';
                }
                return ['Next step', 'forward', $why, $act, $isquiz ? 'Start quiz' : 'Start lesson'];

            default:
                $text = $fallbacktext !== '' ? s($fallbacktext) : s(get_string('fallbackreason', 'block_microlearning'));
                return ['Up next', 'forward', $text, '', $isquiz ? 'Start quiz' : 'Start lesson'];
        }
    }
}
