<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace adaptivequizcatmodel_catquiz;

use adaptivequizcatmodel_catquiz\local\monitoring\request_simulator;
use advanced_testcase;
use completion_info;
use local_catquiz\catscale;
use local_catquiz\local\attempt\attempt_finalizer;
use local_catquiz\local\result\attempt_result_validator;
use local_catquiz\teststrategy\progress;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/adaptivequiz/catmodel/catquiz/tests/fixtures/trace_scenario.php');
require_once($CFG->dirroot . '/local/catquiz/lib.php');
require_once($CFG->libdir . '/gradelib.php');
require_once($CFG->libdir . '/completionlib.php');

/**
 * Engine #174 AK9 / DoD7 (re-audit of 20.11.2026): the global scale is estimated with every answer - while the attempt
 * runs, not only reconstructed at its end.
 *
 * The items of the simulation pool sit on the leaf scales (grandchildren of the global scale); the global scale has no
 * item of its own. Through host, adapter, engine and question usage, as attempt.php does it (request_simulator), the
 * two production lengths of #174 are played: lowest skill gap with 13 and relevant subscales with 17 questions. After
 * every answer, before the finalisation, the running state of the engine is read:
 *  - the answered question belongs to a descendant of the global scale, never to the global scale itself;
 *  - the progress counts it for the global scale: N of the global scale is the number of productive answers;
 *  - the progress has an estimate of the global scale, a finite number, and it moved with the answer;
 *  - the snapshot of the selection holds its standard error, a finite positive number.
 * At the end the result row of the global scale is the last running state: the same ability, N and standard error -
 * never the null fallback of the result validator, which stays a diagnosis of a defect
 * (global_scale_invariant_test in the engine).
 *
 * Engine #174 DoD3 (re-audit of 01.12.2026, evening): the end of the same chain, root and primary scale apart - the
 * global scale measured and in its own row, the primary scale of the strategy (a subscale for lowest skill gap and
 * relevant subscales) measured, primary and in its own row; the CAT attempt closed, the progress kept, the host attempt
 * complete, grade and completion following the result. Finalising again changes nothing: no row, no value, no grade,
 * no step of the question usage.
 *
 * @package    adaptivequizcatmodel_catquiz
 * @copyright  2026 onwards Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversNothing]
final class global_scale_running_estimate_test extends advanced_testcase {
    /**
     * The six strategies (re-audit of 22.11.2026) on two scale structures: the two production lengths of engine #174
     * (lowest skill gap with 13, relevant subscales with 17 questions), all subscales with 24 (it covers every one of the
     * 21 scales), every other strategy with 15, all on items of the leaf scales only; and on a mixed structure, in which
     * the leaf scales of the first subscale give every second item to the subscale itself - items on two levels below
     * the global scale, no scale left without items.
     *
     * @return array
     */
    public static function lengths(): array {
        return [
            'lowest skill gap, 13 questions' => [LOCAL_CATQUIZ_STRATEGY_LOWESTSUB, 13, '1101101101101101', 'leaves'],
            'relevant subscales, 17 questions' => [LOCAL_CATQUIZ_STRATEGY_RELSUBS, 17, '10011010101111110111', 'leaves'],
            'fastest, 15 questions' => [LOCAL_CATQUIZ_STRATEGY_FASTEST, 15, '101101001101101', 'leaves'],
            'all subscales, 24 questions' => [LOCAL_CATQUIZ_STRATEGY_ALLSUBS, 24, '110100110101101101100110', 'leaves'],
            'highest skill gap, 15 questions' => [LOCAL_CATQUIZ_STRATEGY_HIGHESTSUB, 15, '011011010110110', 'leaves'],
            'classic, 15 questions' => [LOCAL_CATQUIZ_STRATEGY_CLASSIC, 15, '100110110100111', 'leaves'],
            'lowest skill gap, 13 questions, mixed levels' => [LOCAL_CATQUIZ_STRATEGY_LOWESTSUB, 13, '1101101101101101', 'mixed'],
            'relevant subscales, 17 questions, mixed levels' =>
                [LOCAL_CATQUIZ_STRATEGY_RELSUBS, 17, '10011010101111110111', 'mixed'],
            'fastest, 15 questions, mixed levels' => [LOCAL_CATQUIZ_STRATEGY_FASTEST, 15, '101101001101101', 'mixed'],
            'all subscales, 24 questions, mixed levels' =>
                [LOCAL_CATQUIZ_STRATEGY_ALLSUBS, 24, '110100110101101101100110', 'mixed'],
            'highest skill gap, 15 questions, mixed levels' =>
                [LOCAL_CATQUIZ_STRATEGY_HIGHESTSUB, 15, '011011010110110', 'mixed'],
            'classic, 15 questions, mixed levels' => [LOCAL_CATQUIZ_STRATEGY_CLASSIC, 15, '100110110100111', 'mixed'],
        ];
    }

    /**
     * The mixed structure: every second item of the leaf scales below the first subscale moves to the subscale itself.
     *
     * @param int $rootid
     * @return int The subscale that now has items of its own.
     */
    private function lift_items_of_the_first_subscale(int $rootid): int {
        global $DB;
        $subscales = $DB->get_records('local_catquiz_catscales', ['parentid' => $rootid], 'name ASC', 'id', 0, 1);
        $subscale = (int) reset($subscales)->id;
        $leaves = array_keys($DB->get_records('local_catquiz_catscales', ['parentid' => $subscale], '', 'id'));
        $this->assertNotEmpty($leaves, 'The first subscale has leaf scales.');
        [$insql, $params] = $DB->get_in_or_equal($leaves);
        $items = $DB->get_records_select('local_catquiz_items', "catscaleid $insql", $params, 'catscaleid, id', 'id, catscaleid');
        $moved = 0;
        $index = [];
        foreach ($items as $item) {
            $index[$item->catscaleid] = ($index[$item->catscaleid] ?? 0) + 1;
            if ($index[$item->catscaleid] % 2 === 0) {
                $DB->set_field('local_catquiz_items', 'catscaleid', $subscale, ['id' => $item->id]);
                $moved++;
            }
        }
        $this->assertGreaterThan(0, $moved, 'Items lifted.');
        foreach ($leaves as $leaf) {
            $this->assertTrue($DB->record_exists('local_catquiz_items', ['catscaleid' => $leaf]), 'No leaf left without items.');
        }
        purge_all_caches();
        return $subscale;
    }

    /**
     * Plays the attempt and reads the running state of the global scale after every answer.
     *
     * @param int $strategy
     * @param int $length
     * @param string $answers One character per question: 1 right, 0 wrong.
     * @param string $structure 'leaves' or 'mixed' (lengths()).
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('lengths')]
    public function test_the_global_scale_is_estimated_with_every_answer(
        int $strategy,
        int $length,
        string $answers,
        string $structure
    ): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $scenario = trace_scenario::create($this->getDataGenerator(), true, [
            'cateststrategyid' => $strategy,
            'catquiz_minquestions' => $length,
            'catquiz_maxquestions' => $length,
            'catquiz_standarderror_min' => 0.0001,
            'catquiz_standarderror_max' => 1.0,
            'catquiz_includetimelimit' => 0,
        ], 25);
        $DB->set_field('adaptivequiz', 'minimumquestions', 0, ['id' => $scenario->adaptivequiz->id]);
        $scenario->adaptivequiz->minimumquestions = 0;
        $rootid = (int) $DB->get_field('local_catquiz_catscales', 'id', ['parentid' => 0], MUST_EXIST);
        if ($structure === 'mixed') {
            $this->lift_items_of_the_first_subscale($rootid);
        }
        $descendants = array_map('intval', catscale::get_subscale_ids($rootid));
        $this->assertNotEmpty($descendants);
        // Engine #174 DoD3: the subscales reported and the global scale not, as on the LTI site - then the strategy
        // decides the primary scale, and the global scale is not in the projection (the form of the LTI attempts).
        // Without any, nothing is reported and no scale is primary (reporting_disabled).
        $test = $DB->get_record('local_catquiz_tests', [
            'componentid' => $scenario->adaptivequiz->id, 'component' => 'mod_adaptivequiz',
        ], '*', MUST_EXIST);
        $json = json_decode($test->json);
        foreach ($descendants as $scaleid) {
            $json->{'catquiz_scalereportcheckbox_' . $scaleid} = 1;
        }
        $DB->set_field('local_catquiz_tests', 'json', json_encode($json), ['id' => $test->id]);
        \cache_helper::purge_all();
        $this->setUser($scenario->userid);

        $shown = request_simulator::request($scenario->adaptivequiz, $scenario->context, $scenario->userid, null);
        $previous = null;
        $states = [];
        $answered = 0;
        while (!$shown['stopped'] && $answered < strlen($answers)) {
            $questionid = (int) $shown['questionid'];
            $answered++;
            $shown = request_simulator::request(
                $scenario->adaptivequiz,
                $scenario->context,
                $scenario->userid,
                $answers[$answered - 1] === '1'
            );
            if ($shown['stopped']) {
                break;
            }
            // The running state, before the finalisation.
            $catattemptid = (int) $DB->get_field('local_catquiz_attempts', 'id', ['attemptid' => $shown['attemptid']]);
            $progress = progress::load_for_reading($catattemptid);
            $this->assertNotNull($progress, "Answer $answered: the progress of the running attempt.");
            $played = $progress->get_playedquestions();
            $this->assertArrayHasKey($questionid, $played, "Answer $answered: the answered question was played.");
            $scale = (int) $played[$questionid]->catscaleid;
            $this->assertNotSame($rootid, $scale, "Answer $answered: the global scale has no item of its own.");
            $this->assertContains($scale, $descendants, "Answer $answered: an item of a sub- or grandchild scale.");

            $abilities = $progress->get_abilities();
            $this->assertArrayHasKey($rootid, $abilities, "Answer $answered: the global scale has an estimate.");
            $theta = (float) $abilities[$rootid];
            $this->assertTrue(is_finite($theta), "Answer $answered: a finite estimate of the global scale.");
            $n = $progress->get_num_answered_productive_questions($rootid);
            $this->assertSame($answered, $n, "Answer $answered: the answer counts for the global scale.");
            $this->assertSame($progress->get_num_answered_productive_questions(), $n);
            if ($previous !== null) {
                $this->assertNotEquals($previous, $theta, "Answer $answered: the estimate of the global scale moved.");
            }
            $snapshot = json_decode((string) $DB->get_field('local_catquiz_attempts', 'json', ['id' => $catattemptid]), true);
            $se = $snapshot['se'][$rootid] ?? null;
            $this->assertIsNumeric($se, "Answer $answered: the standard error of the global scale.");
            $this->assertTrue(is_finite((float) $se) && (float) $se > 0.0, "Answer $answered: a finite positive SE.");
            $states[$answered] = ['theta' => $theta, 'n' => $n, 'se' => (float) $se];
            $previous = $theta;
        }
        $this->assertTrue($shown['stopped'], 'The attempt ends.');
        $attempt = $DB->get_record('adaptivequiz_attempt', ['id' => $shown['attemptid']], '*', MUST_EXIST);
        $this->assertSame($length, (int) $attempt->questionsattempted, "The attempt ends after $length questions.");
        $this->assertCount($length - 1, $states, 'The running state after every answer but the last.');

        // The end: the result row of the global scale is the last state of the engine, valid.
        $catattemptid = (int) $DB->get_field('local_catquiz_attempts', 'id', ['attemptid' => $attempt->id]);
        $progress = progress::load_for_reading($catattemptid);
        $row = $DB->get_record('local_catquiz_personparams', [
            'userid' => $scenario->userid, 'catscaleid' => $rootid, 'attemptid' => $catattemptid,
        ], '*', MUST_EXIST);
        $this->assertNotNull($row->ability, 'A number, not the null fallback of the validator.');
        $this->assertEqualsWithDelta($progress->get_abilities()[$rootid], (float) $row->ability, 0.005 + 1e-9);
        $this->assertSame($length, (int) $row->n, 'Every productive answer of the attempt counted once.');
        $snapshot = json_decode((string) $DB->get_field('local_catquiz_attempts', 'json', ['id' => $catattemptid]), true);
        $this->assertNotNull($row->standarderror);
        $this->assertEqualsWithDelta((float) $snapshot['se'][$rootid], (float) $row->standarderror, 0.005 + 1e-9);
        $this->assertStringNotContainsString(
            \local_catquiz\local\result\scale_result::REASON_GLOBAL_NOT_ESTIMATED,
            (string) $row->validationstatus,
            'No diagnosis of a missing estimate.'
        );
        // The SE of the global scale shrinks over the attempt: more answers, more information.
        $this->assertLessThan(reset($states)['se'], (float) $row->standarderror);
        // The colour bar of the comparison is left out for the scale limits of the fixture (as in the replays).
        $this->resetDebugging();
        $this->assert_root_and_primary_apart($scenario, $attempt, $catattemptid, $rootid, $descendants, $strategy);
    }

    /**
     * Engine #174 DoD3: root and primary scale apart at the end of the real chain, the persistence, grade and
     * completion, and the idempotency of the finalisation.
     *
     * @param trace_scenario $scenario
     * @param \stdClass $attempt The host attempt, ended.
     * @param int $catattemptid
     * @param int $rootid
     * @param int[] $descendants
     * @param int $strategy
     */
    private function assert_root_and_primary_apart(
        trace_scenario $scenario,
        \stdClass $attempt,
        int $catattemptid,
        int $rootid,
        array $descendants,
        int $strategy
    ): void {
        global $DB;
        $this->setAdminUser();
        // The result, read again from the stored state: root and primary each with their own flags.
        $result = attempt_result_validator::validate((int) $attempt->id);
        $root = $result->get_scale_result($rootid);
        $this->assertNotNull($root, 'The global scale is part of the result.');
        $this->assertTrue($root->measuredincurrentattempt, 'The global scale is measured.');
        $primaries = [];
        foreach ($result->get_scale_results() as $scaleresult) {
            if ($scaleresult->primary) {
                $primaries[(int) $scaleresult->scaleid] = $scaleresult;
            }
        }
        $this->assertNotEmpty($primaries, 'The strategy names a primary scale.');
        $this->assertSame(isset($primaries[$rootid]), $root->primary, 'The global scale is primary only when named so.');
        if (in_array($strategy, [LOCAL_CATQUIZ_STRATEGY_LOWESTSUB, LOCAL_CATQUIZ_STRATEGY_RELSUBS], true)) {
            $this->assertNotEmpty(
                array_intersect(array_keys($primaries), $descendants),
                'A subscale is primary - the form of the LTI attempts.'
            );
        }
        foreach ($primaries as $primaryid => $primary) {
            $this->assertTrue($primary->measuredincurrentattempt, "The primary scale $primaryid is measured.");
        }

        // Persistence: one row per measured scale, root and primary among them, each from this attempt.
        $rows = [];
        foreach ($DB->get_records('local_catquiz_personparams', ['attemptid' => $catattemptid]) as $row) {
            $this->assertArrayNotHasKey((int) $row->catscaleid, $rows, 'One row per scale.');
            $rows[(int) $row->catscaleid] = $row;
        }
        foreach (array_unique([$rootid, ...array_keys($primaries)]) as $scaleid) {
            $this->assertArrayHasKey($scaleid, $rows, "Scale $scaleid has its row.");
            $this->assertSame('current', $rows[$scaleid]->resultsource, "Scale $scaleid: measured in this attempt.");
            $this->assertNotNull($rows[$scaleid]->ability);
        }
        foreach ([$rootid => $root] + $primaries as $scaleid => $scaleresult) {
            $this->assertSame((int) $scaleresult->valid, (int) $rows[$scaleid]->isvalid, "Scale $scaleid: the verdict kept.");
            $this->assertSame((int) $scaleresult->primary, (int) $rows[$scaleid]->isprimary, "Scale $scaleid: primary kept.");
        }
        if (!isset($primaries[$rootid])) {
            $this->assertSame(0, (int) $rows[$rootid]->isprimary, 'The global scale is not primary beside a subscale.');
        }
        $catattempt = $DB->get_record('local_catquiz_attempts', ['id' => $catattemptid], '*', MUST_EXIST);
        $this->assertNotEmpty($catattempt->endtime, 'The CAT attempt is closed.');
        $this->assertSame('complete', $attempt->attemptstate);

        // Grade and completion follow the result of the attempt.
        $course = get_course((int) $scenario->adaptivequiz->course);
        $grades = grade_get_grades($course->id, 'mod', 'adaptivequiz', $scenario->adaptivequiz->id, $scenario->userid);
        $grade = $grades->items[0]->grades[$scenario->userid]->grade ?? null;
        $attempt = $DB->get_record('adaptivequiz_attempt', ['id' => $attempt->id], '*', MUST_EXIST);
        if ((int) $attempt->resultvalid === 1) {
            $this->assertNotNull($grade, 'A valid result is graded.');
        }
        $cm = get_fast_modinfo($course)->get_cm($scenario->adaptivequiz->cm->id);
        $completion = (int) (new completion_info($course))->get_data($cm, false, $scenario->userid)->completionstate;

        // Finalising again changes nothing - no row, no value, no grade, no completion, no step of the usage.
        $before = $this->state($catattemptid, (int) $attempt->id, (int) $attempt->uniqueid);
        $this->assertFalse(attempt_finalizer::finalize((int) $attempt->id, time() + 60, 'again'));
        $this->assertSame($before, $this->state($catattemptid, (int) $attempt->id, (int) $attempt->uniqueid));
        $grades = grade_get_grades($course->id, 'mod', 'adaptivequiz', $scenario->adaptivequiz->id, $scenario->userid);
        $this->assertSame($grade, $grades->items[0]->grades[$scenario->userid]->grade ?? null, 'The grade.');
        $this->assertSame(
            $completion,
            (int) (new completion_info($course))->get_data($cm, false, $scenario->userid)->completionstate
        );
    }

    /**
     * What the end of an attempt left in the database: CAT attempt, result rows, host attempt, steps of the usage.
     *
     * @param int $catattemptid
     * @param int $attemptid
     * @param int $usageid
     * @return array
     */
    private function state(int $catattemptid, int $attemptid, int $usageid): array {
        global $DB;
        $steps = $DB->count_records_sql(
            'SELECT COUNT(1) FROM {question_attempt_steps} s JOIN {question_attempts} qa ON qa.id = s.questionattemptid
              WHERE qa.questionusageid = :usage',
            ['usage' => $usageid]
        );
        return [
            'catattempt' => (array) $DB->get_record('local_catquiz_attempts', ['id' => $catattemptid]),
            'rows' => array_map(
                fn($row) => (array) $row,
                $DB->get_records('local_catquiz_personparams', ['attemptid' => $catattemptid], 'id')
            ),
            'attempt' => (array) $DB->get_record('adaptivequiz_attempt', ['id' => $attemptid]),
            'steps' => $steps,
        ];
    }
}
