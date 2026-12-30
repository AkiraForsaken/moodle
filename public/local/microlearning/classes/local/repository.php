<?php
// This file is part of Moodle - http://moodle.org/

namespace local_microlearning\local;

/**
 * The only read access to the imported data.
 *
 * The student block and the teacher pages go through this class, so the table
 * layout stays private to the plugin. Every method reads the course's active
 * snapshot; none computes analytics beyond counting rows.
 *
 * @package    local_microlearning
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class repository {
    /** @var string Population label of simulated learners. */
    const POPULATION_SIMULATED = 'simulated';

    /** @var string Concern status backed by the learner's own answers. */
    const CONCERN_EVIDENCE = 'evidence_based_concern';

    /** @var string Concern status backed by a model prediction only. */
    const CONCERN_PREDICTION = 'prediction_based_concern';

    /**
     * The snapshot shown for a course, or null if nothing was imported yet.
     *
     * @param int $courseid
     * @return \stdClass|null
     */
    public static function active_snapshot(int $courseid): ?\stdClass {
        global $DB;
        $records = $DB->get_records('local_microlearning_snapshot',
            ['courseid' => $courseid, 'active' => 1], 'id DESC', '*', 0, 1);
        return $records ? reset($records) : null;
    }

    /**
     * One learner's recommendations, best first.
     *
     * @param int $snapshotid
     * @param int $userid
     * @return \stdClass[]
     */
    public static function recommendations(int $snapshotid, int $userid): array {
        global $DB;
        return array_values($DB->get_records('local_microlearning_rec',
            ['snapshotid' => $snapshotid, 'userid' => $userid], 'recrank ASC'));
    }

    /**
     * One learner's profile row, or null.
     *
     * @param int $snapshotid
     * @param int $userid
     * @return \stdClass|null
     */
    public static function profile(int $snapshotid, int $userid): ?\stdClass {
        global $DB;
        return $DB->get_record('local_microlearning_profile',
            ['snapshotid' => $snapshotid, 'userid' => $userid]) ?: null;
    }

    /**
     * One learner's knowledge-component states.
     *
     * @param int $snapshotid
     * @param int $userid
     * @param string[] $concerns Limit to these concern statuses (empty = all).
     * @return \stdClass[]
     */
    public static function kc_states(int $snapshotid, int $userid, array $concerns = []): array {
        global $DB;
        $where = 'snapshotid = :snapshotid AND userid = :userid';
        $params = ['snapshotid' => $snapshotid, 'userid' => $userid];
        if ($concerns) {
            [$insql, $inparams] = $DB->get_in_or_equal($concerns, SQL_PARAMS_NAMED, 'concern');
            $where .= " AND concernstatus $insql";
            $params += $inparams;
        }
        return array_values($DB->get_records_select('local_microlearning_kcstate', $where, $params,
            'concernstatus ASC, observedaccuracy ASC, predictedcorrectness ASC, kcid ASC'));
    }

    /**
     * One learner's skill summaries (dimension x unit).
     *
     * @param int $snapshotid
     * @param int $userid
     * @return \stdClass[]
     */
    public static function skills(int $snapshotid, int $userid): array {
        global $DB;
        return array_values($DB->get_records('local_microlearning_skill',
            ['snapshotid' => $snapshotid, 'userid' => $userid], 'kcdimension ASC, skillname ASC'));
    }

    /**
     * All learners of a snapshot with their knowledge figures, for the overview.
     *
     * @param int $snapshotid
     * @param string|null $population Limit to one population (null = all).
     * @return \stdClass[] Profile rows with user name fields, idnumber and
     *     topicsanswered, answers, correct, weaktopics, strongtopics,
     *     evidenceconcerns, predictionconcerns.
     */
    public static function cohort(int $snapshotid, ?string $population = null, ?int $groupid = null): array {
        global $DB;
        $namefields = \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects;
        $params = [
            'snapshotid' => $snapshotid,
            'evidence' => self::CONCERN_EVIDENCE,
            'prediction' => self::CONCERN_PREDICTION,
            'snapshotid2' => $snapshotid,
        ];
        $wherepopulation = self::learner_filter('p', $population, $groupid, $params);
        $sql = "SELECT p.*, $namefields, u.idnumber, u.picture, u.imagealt, u.email,
                       COALESCE(c.topicsanswered, 0) AS topicsanswered,
                       COALESCE(c.answers, 0) AS answers,
                       COALESCE(c.correct, 0) AS correct,
                       COALESCE(c.weaktopics, 0) AS weaktopics,
                       COALESCE(c.strongtopics, 0) AS strongtopics,
                       COALESCE(c.developingtopics, 0) AS developingtopics,
                       COALESCE(c.startedtopics, 0) AS startedtopics,
                       COALESCE(c.topics, 0) AS topics,
                       c.meanpredicted AS meanpredicted,
                       COALESCE(c.evidenceconcerns, 0) AS evidenceconcerns,
                       COALESCE(c.predictionconcerns, 0) AS predictionconcerns
                  FROM {local_microlearning_profile} p
                  JOIN {user} u ON u.id = p.userid
             LEFT JOIN (SELECT userid,
                               COUNT(1) AS topics,
                               SUM(CASE WHEN attemptcount > 0 THEN 1 ELSE 0 END) AS topicsanswered,
                               SUM(attemptcount) AS answers,
                               SUM(COALESCE(correctcount, 0)) AS correct,
                               AVG(CASE WHEN attemptcount > 0 THEN predictedcorrectness ELSE NULL END) AS meanpredicted,
                               SUM(CASE WHEN knowledgelevel = 'weak' THEN 1 ELSE 0 END) AS weaktopics,
                               SUM(CASE WHEN knowledgelevel = 'strong' THEN 1 ELSE 0 END) AS strongtopics,
                               SUM(CASE WHEN knowledgelevel = 'developing' THEN 1 ELSE 0 END) AS developingtopics,
                               SUM(CASE WHEN knowledgelevel = 'started' THEN 1 ELSE 0 END) AS startedtopics,
                               SUM(CASE WHEN concernstatus = :evidence THEN 1 ELSE 0 END) AS evidenceconcerns,
                               SUM(CASE WHEN concernstatus = :prediction THEN 1 ELSE 0 END) AS predictionconcerns
                          FROM {local_microlearning_kcstate}
                         WHERE snapshotid = :snapshotid2
                      GROUP BY userid) c ON c.userid = p.userid
                 WHERE p.snapshotid = :snapshotid $wherepopulation
              ORDER BY weaktopics DESC, u.lastname ASC, u.firstname ASC";
        return array_values($DB->get_records_sql($sql, $params));
    }

    /**
     * Each learner's weakest dimension (lowest share of correct answers), for the overview.
     *
     * @param int $snapshotid
     * @return array userid => \stdClass (dimension, meanobserved)
     */
    public static function weakest_dimensions(int $snapshotid): array {
        global $DB;
        // Average KT estimated understanding strictly over assessed KCs (attemptcount > 0)
        // so untried cold-start priors (44.5%) never skew a learner's weakest skill.
        $sql = "SELECT " . $DB->sql_concat('k.userid', "':'", 'k.kcdimension') . " AS uniq,
                       k.userid,
                       k.kcdimension AS dimension,
                       AVG(k.observedaccuracy) AS meanobserved,
                       AVG(k.predictedcorrectness) AS meanpredicted
                  FROM {local_microlearning_kcstate} k
                 WHERE k.snapshotid = :snapshotid AND k.attemptcount > 0 AND k.kcdimension IS NOT NULL
              GROUP BY k.userid, k.kcdimension
              ORDER BY k.userid ASC, meanpredicted ASC, meanobserved ASC, k.kcdimension ASC";
        $weakest = [];
        $rows = $DB->get_recordset_sql($sql, ['snapshotid' => $snapshotid]);
        foreach ($rows as $row) {
            $weakest[(int) $row->userid] = $weakest[(int) $row->userid] ?? $row;
        }
        $rows->close();
        return $weakest;
    }

    /**
     * Knowledge components with the most evidence-based concerns in the cohort.
     *
     * @param int $snapshotid
     * @param int $limit
     * @param string|null $population Limit to one population (null = all).
     * @return \stdClass[] kcid, kcname, kcdimension, topic, unitnumber, learners (with answers),
     *                     concerns (evidence-based), meanaccuracy.
     */
    public static function weak_kcs(int $snapshotid, int $limit = 15, ?string $population = null,
            ?int $groupid = null): array {
        global $DB;
        $params = [
            'snapshotid' => $snapshotid,
            'evidence' => self::CONCERN_EVIDENCE,
            'evidence2' => self::CONCERN_EVIDENCE,
        ];
        $join = 'JOIN {local_microlearning_profile} p ON p.snapshotid = k.snapshotid AND p.userid = k.userid '
            . self::learner_filter('p', $population, $groupid, $params);
        $sql = "SELECT k.kcid, MAX(k.kcname) AS kcname, MAX(k.kcdimension) AS kcdimension, MAX(k.topic) AS topic,
                       MAX(k.unitnumber) AS unitnumber,
                       SUM(CASE WHEN k.attemptcount > 0 THEN 1 ELSE 0 END) AS learners,
                       SUM(CASE WHEN k.concernstatus = :evidence THEN 1 ELSE 0 END) AS concerns,
                       AVG(k.observedaccuracy) AS meanaccuracy,
                       AVG(CASE WHEN k.attemptcount > 0 THEN k.predictedcorrectness ELSE NULL END) AS meanpredicted
                  FROM {local_microlearning_kcstate} k
                  $join
                 WHERE k.snapshotid = :snapshotid
              GROUP BY k.kcid
                HAVING SUM(CASE WHEN k.concernstatus = :evidence2 THEN 1 ELSE 0 END) > 0
              ORDER BY concerns DESC, k.kcid ASC";
        return array_values($DB->get_records_sql($sql, $params, 0, $limit));
    }

    /**
     * Per-KC statistics across the selected cohort, ordered by unit and kcorder.
     *
     * @param int $snapshotid
     * @param string|null $population
     * @param int|null $groupid
     * @return \stdClass[]
     */
    public static function cohort_kc_stats(int $snapshotid, ?string $population = null, ?int $groupid = null): array {
        global $DB;
        $params = [
            'snapshotid' => $snapshotid,
            'evidence' => self::CONCERN_EVIDENCE,
        ];
        $join = 'JOIN {local_microlearning_profile} p ON p.snapshotid = k.snapshotid AND p.userid = k.userid '
            . self::learner_filter('p', $population, $groupid, $params);
        $sql = "SELECT k.kcid,
                       MAX(k.kcname) AS kcname,
                       MAX(k.kcdimension) AS kcdimension,
                       MAX(k.topic) AS topic,
                       MIN(k.unitnumber) AS unitnumber,
                       MIN(k.kcorder) AS kcorder,
                       COUNT(1) AS totallearners,
                       SUM(CASE WHEN k.attemptcount > 0 THEN 1 ELSE 0 END) AS learners,
                       SUM(COALESCE(k.attemptcount, 0)) AS totalanswers,
                       AVG(CASE WHEN k.attemptcount > 0 THEN k.observedaccuracy ELSE NULL END) AS meanaccuracy,
                       AVG(CASE WHEN k.attemptcount > 0 THEN k.predictedcorrectness ELSE NULL END) AS meanpredicted,
                       SUM(CASE WHEN k.knowledgelevel = 'strong' THEN 1 ELSE 0 END) AS strongcount,
                       SUM(CASE WHEN k.knowledgelevel = 'developing' THEN 1 ELSE 0 END) AS developingcount,
                       SUM(CASE WHEN k.knowledgelevel = 'weak' THEN 1 ELSE 0 END) AS weakcount,
                       SUM(CASE WHEN k.knowledgelevel = 'started' THEN 1 ELSE 0 END) AS startedcount,
                       SUM(CASE WHEN k.concernstatus = :evidence THEN 1 ELSE 0 END) AS concerns
                  FROM {local_microlearning_kcstate} k
                  $join
                 WHERE k.snapshotid = :snapshotid
              GROUP BY k.kcid
              ORDER BY unitnumber ASC, kcorder ASC, k.kcid ASC";
        return array_values($DB->get_records_sql($sql, $params));
    }

    /**
     * Struggling learners per KC (knowledgelevel = 'weak'), lowest accuracy first,
     * capped at $perkc learners per KC for fast teacher drilldown.
     *
     * @param int $snapshotid
     * @param string|null $population
     * @param int|null $groupid
     * @param int $perkc
     * @return array kcid => \stdClass[]
     */
    public static function weak_learners_by_kc(
        int $snapshotid,
        ?string $population = null,
        ?int $groupid = null,
        int $perkc = 8
    ): array {
        global $DB;
        $namefields = \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects;
        $params = ['snapshotid' => $snapshotid];
        $where = self::learner_filter('p', $population, $groupid, $params);
        $sql = "SELECT k.id, k.kcid, k.userid, k.attemptcount, k.correctcount,
                       k.observedaccuracy, k.predictedcorrectness,
                       p.population, $namefields
                  FROM {local_microlearning_kcstate} k
                  JOIN {local_microlearning_profile} p ON p.snapshotid = k.snapshotid AND p.userid = k.userid
                  JOIN {user} u ON u.id = k.userid
                 WHERE k.snapshotid = :snapshotid
                   AND k.knowledgelevel = 'weak'
                   $where
              ORDER BY k.kcid ASC, k.predictedcorrectness ASC, k.observedaccuracy ASC, k.attemptcount DESC, u.lastname ASC";
        $grouped = [];
        $rs = $DB->get_recordset_sql($sql, $params);
        foreach ($rs as $row) {
            if (!isset($grouped[$row->kcid])) {
                $grouped[$row->kcid] = [];
            }
            if (count($grouped[$row->kcid]) < $perkc) {
                $grouped[$row->kcid][] = $row;
            }
        }
        $rs->close();
        return $grouped;
    }

    /**
     * Number of learners per population in a snapshot.
     *
     * @param int $snapshotid
     * @return array population => count
     */
    public static function population_counts(int $snapshotid): array {
        global $DB;
        return $DB->get_records_sql_menu(
            "SELECT population, COUNT(*) FROM {local_microlearning_profile}
              WHERE snapshotid = ? GROUP BY population ORDER BY population", [$snapshotid]);
    }

    /**
     * One learner's dimension summaries (grammar, vocabulary, ...).
     *
     * @param int $snapshotid
     * @param int $userid
     * @return \stdClass[]
     */
    public static function dimensions(int $snapshotid, int $userid): array {
        global $DB;
        return array_values($DB->get_records('local_microlearning_dim',
            ['snapshotid' => $snapshotid, 'userid' => $userid], 'dimension ASC'));
    }

    /**
     * One learner's finished quiz attempts, oldest first.
     *
     * @param int $snapshotid
     * @param int $userid
     * @return \stdClass[]
     */
    public static function attempts(int $snapshotid, int $userid): array {
        global $DB;
        return array_values($DB->get_records('local_microlearning_attempt',
            ['snapshotid' => $snapshotid, 'userid' => $userid], 'timefinish ASC, id ASC'));
    }

    /**
     * Cohort mean of the share of correct answers per dimension, within one population.
     *
     * Only learners with answers in a dimension count, and a dimension is left
     * out below $minlearners of them, so a mean never stands for one or two people.
     *
     * @param int $snapshotid
     * @param string $population
     * @param int $minlearners
     * @return array dimension => (object) [mean, learners]
     */
    public static function cohort_dimension_means(int $snapshotid, ?string $population, int $minlearners = 5,
            ?int $groupid = null): array {
        global $DB;
        $params = ['snapshotid' => $snapshotid, 'minlearners' => $minlearners];
        $where = self::learner_filter('p', $population, $groupid, $params);
        // Aggregate per learner over assessed KCs (attemptcount > 0) first, then across learners,
        // so cold-start priors on untried KCs never dilute class skill averages.
        $sql = "SELECT sub.dimension,
                       AVG(sub.obs) AS mean,
                       AVG(sub.pred) AS meanpredicted,
                       COUNT(1) AS learners
                  FROM (SELECT k.userid, k.kcdimension AS dimension,
                               AVG(k.observedaccuracy) AS obs,
                               AVG(k.predictedcorrectness) AS pred
                          FROM {local_microlearning_kcstate} k
                          JOIN {local_microlearning_profile} p ON p.snapshotid = k.snapshotid AND p.userid = k.userid
                         WHERE k.snapshotid = :snapshotid AND k.attemptcount > 0 AND k.kcdimension IS NOT NULL $where
                      GROUP BY k.userid, k.kcdimension) sub
              GROUP BY sub.dimension
                HAVING COUNT(1) >= :minlearners";
        return $DB->get_records_sql($sql, $params);
    }

    /**
     * Cohort heatmap: mean KT estimated understanding & accuracy per unit and dimension
     * strictly over assessed KCs (attemptcount > 0).
     *
     * @param int $snapshotid
     * @param string|null $population Null = everyone.
     * @param int $minlearners
     * @return \stdClass[] unitnumber, kcdimension, mean, meanpredicted, learners
     */
    public static function cohort_skill_means(int $snapshotid, ?string $population, int $minlearners = 5,
            ?int $groupid = null): array {
        global $DB;
        $params = ['snapshotid' => $snapshotid, 'minlearners' => $minlearners];
        $where = self::learner_filter('p', $population, $groupid, $params);
        $uniq = $DB->sql_concat('sub.unitnumber', "':'", 'sub.kcdimension');
        $sql = "SELECT $uniq AS uniq,
                       sub.unitnumber,
                       sub.kcdimension,
                       AVG(sub.obs) AS mean,
                       AVG(sub.pred) AS meanpredicted,
                       COUNT(1) AS learners
                  FROM (SELECT k.userid, k.unitnumber, k.kcdimension,
                               AVG(k.observedaccuracy) AS obs,
                               AVG(k.predictedcorrectness) AS pred
                          FROM {local_microlearning_kcstate} k
                          JOIN {local_microlearning_profile} p ON p.snapshotid = k.snapshotid AND p.userid = k.userid
                         WHERE k.snapshotid = :snapshotid AND k.attemptcount > 0
                           AND k.unitnumber IS NOT NULL AND k.kcdimension IS NOT NULL $where
                      GROUP BY k.userid, k.unitnumber, k.kcdimension) sub
              GROUP BY sub.unitnumber, sub.kcdimension
                HAVING COUNT(1) >= :minlearners";
        return array_values($DB->get_records_sql($sql, $params));
    }

    /**
     * Topics per knowledge level, summed over the learners of one population (or all).
     *
     * @param int $snapshotid
     * @param string|null $population
     * @return array level => count
     */
    public static function cohort_level_counts(int $snapshotid, ?string $population, ?int $groupid = null): array {
        global $DB;
        $params = ['snapshotid' => $snapshotid];
        $where = self::learner_filter('p', $population, $groupid, $params);
        return $DB->get_records_sql_menu("SELECT k.knowledgelevel, COUNT(1)
                  FROM {local_microlearning_kcstate} k
                  JOIN {local_microlearning_profile} p ON p.snapshotid = k.snapshotid AND p.userid = k.userid
                 WHERE k.snapshotid = :snapshotid $where
              GROUP BY k.knowledgelevel", $params);
    }

    /**
     * Learner x topic counts per unit and knowledge level (population and group filters as elsewhere).
     *
     * @param int $snapshotid
     * @param string|null $population
     * @param int|null $groupid Moodle group (null = everyone).
     * @return array unitnumber => [level => count]
     */
    public static function cohort_unit_level_counts(int $snapshotid, ?string $population, ?int $groupid = null): array {
        global $DB;
        $params = ['snapshotid' => $snapshotid];
        $where = self::learner_filter('p', $population, $groupid, $params);
        $rows = $DB->get_recordset_sql("SELECT k.unitnumber, k.knowledgelevel, COUNT(1) AS n
                  FROM {local_microlearning_kcstate} k
                  JOIN {local_microlearning_profile} p ON p.snapshotid = k.snapshotid AND p.userid = k.userid
                 WHERE k.snapshotid = :snapshotid $where
              GROUP BY k.unitnumber, k.knowledgelevel", $params);
        $counts = [];
        foreach ($rows as $row) {
            $counts[(int) $row->unitnumber][$row->knowledgelevel ?: 'not_assessed'] = (int) $row->n;
        }
        $rows->close();
        ksort($counts);
        return $counts;
    }

    /**
     * SQL condition limiting profile rows (alias $alias) to a population and a Moodle group.
     *
     * @param string $alias Alias of local_microlearning_profile in the query.
     * @param string|null $population
     * @param int|null $groupid
     * @param array $params Query parameters, extended in place.
     * @return string " AND ..." or ''
     */
    protected static function learner_filter(string $alias, ?string $population, ?int $groupid, array &$params): string {
        $sql = '';
        if ($population !== null) {
            $sql .= " AND $alias.population = :fpopulation";
            $params['fpopulation'] = $population;
        }
        if ($groupid) {
            $sql .= " AND $alias.userid IN (SELECT gm.userid FROM {groups_members} gm WHERE gm.groupid = :fgroupid)";
            $params['fgroupid'] = $groupid;
        }
        return $sql;
    }

    /**
     * The learner's pending refresh request, if the engine has not answered it yet.
     *
     * @param int $courseid
     * @param int $userid
     * @return \stdClass|null
     */
    public static function pending_refresh(int $courseid, int $userid): ?\stdClass {
        global $DB;
        $records = $DB->get_records_select('local_microlearning_refresh',
            'courseid = :courseid AND userid = :userid AND timeprocessed IS NULL',
            ['courseid' => $courseid, 'userid' => $userid], 'timecreated ASC', '*', 0, 1);
        return $records ? reset($records) : null;
    }

    /**
     * Learners of a course with a refresh request the engine has not answered yet.
     *
     * @param int $courseid
     * @return array userid => true
     */
    public static function pending_refresh_users(int $courseid): array {
        global $DB;
        $ids = $DB->get_fieldset_select('local_microlearning_refresh', 'DISTINCT userid',
            'courseid = :courseid AND timeprocessed IS NULL', ['courseid' => $courseid]);
        return array_fill_keys(array_map('intval', $ids), true);
    }

    /**
     * Imported snapshots of a course, newest first (engine dashboard).
     *
     * @param int $courseid
     * @param int $limit
     * @return \stdClass[]
     */
    public static function snapshot_history(int $courseid, int $limit = 10): array {
        global $DB;
        return array_values($DB->get_records('local_microlearning_snapshot', ['courseid' => $courseid],
            'timeimported DESC, id DESC',
            'id, active, timegenerated, collectedat, cohort, recommenderversion, timeimported', 0, $limit));
    }

    /**
     * Courses that have snapshot rows, with whether the course still exists.
     *
     * @return array courseid => \stdClass (courseid, fullname or null, snapshots, lastimport)
     */
    public static function snapshot_courses(): array {
        global $DB;
        $sql = "SELECT s.courseid, c.fullname, COUNT(s.id) AS snapshots, MAX(s.timeimported) AS lastimport
                  FROM {local_microlearning_snapshot} s
             LEFT JOIN {course} c ON c.id = s.courseid
              GROUP BY s.courseid, c.fullname";
        return $DB->get_records_sql($sql);
    }

    /**
     * Refresh requests the engine has not answered, counted by reason, with the oldest one's time.
     *
     * @param int|null $courseid null for every course
     * @return array reason => \stdClass (reason, requests, oldest)
     */
    public static function pending_refresh_summary(?int $courseid = null): array {
        global $DB;
        $where = 'timeprocessed IS NULL';
        $params = [];
        if ($courseid !== null) {
            $where .= ' AND courseid = :courseid';
            $params['courseid'] = $courseid;
        }
        return $DB->get_records_sql("SELECT reason, COUNT(id) AS requests, MIN(timecreated) AS oldest
                                       FROM {local_microlearning_refresh}
                                      WHERE {$where}
                                   GROUP BY reason", $params);
    }

    /**
     * Refresh tasks that have failed at least once and are waiting to be retried.
     *
     * @return int
     */
    public static function failing_refresh_tasks(): int {
        global $DB;
        return $DB->count_records_select('task_adhoc', 'classname = :classname AND faildelay > 0',
            ['classname' => '\\local_microlearning\\task\\refresh_learner']);
    }
}
