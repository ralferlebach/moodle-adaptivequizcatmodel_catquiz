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

namespace adaptivequizcatmodel_catquiz\local;

use adaptivequizcatmodel_catquiz\local\catmodel\itemadministration\catquiz_item_administration;
use advanced_testcase;
use context_module;
use local_catquiz\catscale;
use local_catquiz\local\attempt_cache;
use local_catquiz\local\question\question_answer_evaluation;
use mod_adaptivequiz\local\attempt;
use mod_adaptivequiz\local\attempt\attempt_state;
use mod_adaptivequiz\local\attempt\lifecycle;
use question_engine;
use stdClass;

/**
 * The adapter's part of the attempt lifecycle of the host (adapter #13, mod_adaptivequiz #27): a rolled-back start
 * takes back exactly what it set outside the database, a missing host binding is a technical error, the CAT rows
 * of gone attempts reach the host's inventory.
 *
 * @package    adaptivequizcatmodel_catquiz
 * @copyright  2026 onwards Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(start_compensation::class)]
final class start_lifecycle_test extends advanced_testcase {
    /**
     * A fresh session cache, no records of earlier starts.
     */
    protected function setUp(): void {
        global $CFG;
        parent::setUp();
        $this->resetAfterTest();
        require_once($CFG->dirroot . '/mod/adaptivequiz/catmodel/catquiz/lib.php');
        attempt_cache::cache()->purge();
        start_compensation::reset();
        $this->setUser($this->getDataGenerator()->create_user());
    }

    /**
     * The start time of an attempt as the session cache holds it under the attempt's own key.
     *
     * @param int $attemptid
     * @return mixed false when none
     */
    private function starttime(int $attemptid) {
        return attempt_cache::cache()->get(attempt_cache::key('starttime', $attemptid));
    }

    /**
     * A setup that fails after a write is recorded all the same, and only what the start itself changed counts as its
     * own (adapter #13, re-audit 02.12.2026). RED before: prepare() recorded the start only after the setup returned -
     * a failure after the start time and the renewal were written left both behind; and a start time the setup did
     * not write was taken back as the start's.
     */
    public function test_a_failed_setup_is_taken_back_and_nothing_of_others(): void {
        $before = catscale::user_question_stats_generation();
        try {
            start_compensation::prepare(21, function (int $id): void {
                attempt_cache::set('starttime', $id, 4321);
                catscale::renew_user_question_stats(1);
                throw new \RuntimeException('the setup failed after its writes');
            });
            $this->fail('The failure of the setup was swallowed.');
        } catch (\RuntimeException $e) {
            $this->assertSame('the setup failed after its writes', $e->getMessage());
        }
        $this->assertSame(['known' => true, 'starttime' => true, 'generation' => true], start_compensation::abort(21));
        $this->assertFalse($this->starttime(21));
        $this->assertSame($before, catscale::user_question_stats_generation());

        // A failure before any write: recorded, nothing of it to take back.
        try {
            start_compensation::prepare(22, fn() => throw new \RuntimeException('before any write'));
        } catch (\RuntimeException $e) {
            $this->assertSame('before any write', $e->getMessage());
        }
        $this->assertSame(
            ['known' => true, 'starttime' => false, 'generation' => null],
            start_compensation::abort(22)
        );

        // A start time there before the start, not written by it, stays.
        attempt_cache::set('starttime', 23, 555);
        start_compensation::prepare(23, fn() => null);
        $this->assertSame(
            ['known' => true, 'starttime' => false, 'generation' => null],
            start_compensation::abort(23)
        );
        $this->assertSame(555, $this->starttime(23));
    }

    /**
     * The start is identified by its activity and person, not only by the id of its row (adapter #13, re-audit
     * 02.12.2026): an abort for a row of another activity or person with the same id takes nothing back and leaves the
     * record of the start; the abort of the start itself takes back what it set, once.
     */
    public function test_an_abort_takes_back_only_the_start_of_its_activity_and_person(): void {
        $row = (object) ['id' => 31, 'instance' => 4, 'userid' => 7];
        start_compensation::prepare(31, null, $row);
        $this->assertNotFalse($this->starttime(31));

        $other = (object) ['id' => 31, 'instance' => 4, 'userid' => 8];
        $this->assertSame(
            ['known' => false, 'starttime' => false, 'generation' => null],
            start_compensation::abort(31, $other)
        );
        $this->assertNotFalse($this->starttime(31), 'The start time of another start was taken back.');

        $this->assertSame(
            ['known' => true, 'starttime' => true, 'generation' => true],
            start_compensation::abort(31, $row)
        );
        $this->assertFalse($this->starttime(31));
        $this->assertSame(
            ['known' => false, 'starttime' => false, 'generation' => null],
            start_compensation::abort(31, $row)
        );
    }

    /**
     * Each compensation takes back only what is still the start's own; a second call changes nothing.
     */
    public function test_an_abort_takes_back_exactly_its_own_start(): void {
        $before = catscale::user_question_stats_generation();
        start_compensation::prepare(5);
        $this->assertNotFalse($this->starttime(5));
        $this->assertSame($before + 1, catscale::user_question_stats_generation());

        $this->assertSame(['known' => true, 'starttime' => true, 'generation' => true], start_compensation::abort(5));
        $this->assertFalse($this->starttime(5));
        $this->assertSame($before, catscale::user_question_stats_generation());
        // Idempotent: nothing recorded any more, nothing changed.
        $this->assertSame(['known' => false, 'starttime' => false, 'generation' => null], start_compensation::abort(5));
        $this->assertSame($before, catscale::user_question_stats_generation());

        // A later renewal and a start time written again belong to others: both stay.
        start_compensation::prepare(6);
        catscale::renew_user_question_stats(1);
        $renewed = catscale::user_question_stats_generation();
        attempt_cache::set('starttime', 6, 1234);
        start_compensation::prepare(7);
        $this->assertSame(['known' => true, 'starttime' => false, 'generation' => false], start_compensation::abort(6));
        $this->assertSame(1234, $this->starttime(6));
        $this->assertSame($renewed + 1, catscale::user_question_stats_generation());
        // The start time of another attempt is not touched.
        $this->assertNotFalse($this->starttime(7));

        // A start that renewed nothing (an engine without the renewal) takes back no renewal of anyone else.
        catscale::renew_user_question_stats(1);
        $earlier = catscale::user_question_stats_generation();
        start_compensation::prepare(8, fn(int $id) => attempt_cache::set('starttime', $id, 99));
        $this->assertSame(['known' => true, 'starttime' => true, 'generation' => null], start_compensation::abort(8));
        $this->assertSame($earlier, catscale::user_question_stats_generation(), 'A renewal of another was taken back.');
    }

    /**
     * The host rolls back a start whose next step fails; the real callbacks of this sub-plugin leave neither the
     * params row nor the start time, and the generation of the statistics is as before.
     */
    public function test_a_start_rolled_back_by_the_host_leaves_nothing_of_the_adapter(): void {
        global $DB;
        // The host's transaction is the outermost one, as in a request.
        $this->preventResetByRollback();
        $course = $this->getDataGenerator()->create_course();
        $adaptivequiz = $this->getDataGenerator()->create_module('adaptivequiz', ['course' => $course->id,
            'catmodel' => 'catquiz', 'attemptfeedbackeditor' => ['text' => '', 'format' => FORMAT_MOODLE]]);
        $before = catscale::user_question_stats_generation();
        $row = (object) ['instance' => $adaptivequiz->id, 'userid' => 2, 'attemptstate' => attempt_state::IN_PROGRESS,
            'attemptstopcriteria' => '', 'questionsattempted' => 0, 'difficultysum' => 0, 'standarderror' => 999,
            'measure' => 0, 'timecreated' => time(), 'timemodified' => time()];
        $aborted = null;
        try {
            lifecycle::initialize(
                $row,
                function (stdClass $inserted) use ($adaptivequiz): void {
                    $host = $this->createMock(attempt::class);
                    $host->method('get_attempt')->willReturn($inserted);
                    adaptivequizcatmodel_catquiz_post_create_attempt_callback($adaptivequiz, $host);
                    $params = $GLOBALS['DB']->record_exists('adaptivequiz_cat_params', ['attempt' => $inserted->id]);
                    $this->assertTrue($params, 'The start wrote its params row.');
                    throw new \RuntimeException('the next step of the start fails');
                },
                function (stdClass $inserted) use ($adaptivequiz, &$aborted): void {
                    $aborted = (int) $inserted->id;
                    adaptivequizcatmodel_catquiz_post_abort_attempt_callback($adaptivequiz, $inserted);
                }
            );
            $this->fail('The fault was swallowed.');
        } catch (\RuntimeException $e) {
            $this->assertSame('the next step of the start fails', $e->getMessage());
        }
        $this->assertGreaterThan(0, $aborted);
        $this->assertFalse($DB->record_exists('adaptivequiz_attempt', ['id' => $aborted]));
        $this->assertFalse($DB->record_exists('adaptivequiz_cat_params', ['attempt' => $aborted]));
        $this->assertFalse($this->starttime($aborted));
        $this->assertSame($before, catscale::user_question_stats_generation());
        // Called again (a host that retries its callback), nothing changes.
        adaptivequizcatmodel_catquiz_post_abort_attempt_callback($adaptivequiz, (object) ['id' => $aborted]);
        $this->assertSame($before, catscale::user_question_stats_generation());
    }

    /**
     * An activity and the row of an attempt the host would insert for it.
     *
     * @return array [activity, row]
     */
    private function start_row(): array {
        $course = $this->getDataGenerator()->create_course();
        $adaptivequiz = $this->getDataGenerator()->create_module('adaptivequiz', ['course' => $course->id,
            'catmodel' => 'catquiz', 'attemptfeedbackeditor' => ['text' => '', 'format' => FORMAT_MOODLE]]);
        $row = (object) ['instance' => $adaptivequiz->id, 'userid' => 2, 'attemptstate' => attempt_state::IN_PROGRESS,
            'attemptstopcriteria' => '', 'questionsattempted' => 0, 'difficultysum' => 0, 'standarderror' => 999,
            'measure' => 0, 'timecreated' => time(), 'timemodified' => time()];
        return [$adaptivequiz, $row];
    }

    /**
     * A start through the host's lifecycle and the real callbacks of this sub-plugin.
     *
     * @param stdClass $adaptivequiz
     * @param stdClass $row
     * @param int|null $aborted set to the id of the attempt the host aborted
     * @return int the id of the attempt
     */
    private function start(stdClass $adaptivequiz, stdClass $row, ?int &$aborted = null): int {
        lifecycle::initialize(
            $row,
            function (stdClass $inserted) use ($adaptivequiz): void {
                $host = $this->createMock(attempt::class);
                $host->method('get_attempt')->willReturn($inserted);
                adaptivequizcatmodel_catquiz_post_create_attempt_callback($adaptivequiz, $host);
            },
            function (stdClass $inserted) use ($adaptivequiz, &$aborted): void {
                $aborted = (int) $inserted->id;
                adaptivequizcatmodel_catquiz_post_abort_attempt_callback($adaptivequiz, $inserted);
            }
        );
        return (int) $row->id;
    }

    /**
     * The steps of a start a failure can hit, in their order (adapter #13, re-audit 02.12.2026).
     *
     * @return array name => [where: host or adapter, step, written when it fails: CAT params row, start time, renewal]
     */
    public static function faults(): array {
        return [
            'host, after its insert, before the adapter' => ['host', 'init:callback', [false, false, 0]],
            'adapter, after the CAT insert' => ['adapter', 'params', [true, false, 0]],
            'adapter, before the cache writes' => ['adapter', 'caches:before', [true, false, 0]],
            'adapter, after the cache writes' => ['adapter', 'caches:after', [true, true, 1]],
            'host, at its commit' => ['host', 'init:commit', [true, true, 1]],
        ];
    }

    /**
     * A failure at any step of the start: the host rolls back, the adapter takes back what was written up to the
     * failure - and only that -, a second abort changes nothing. RED before the re-audit of 02.12.2026 for the steps
     * inside the setup of the caches: the start was recorded only after the setup returned.
     *
     * @param string $where
     * @param string $step
     * @param array $written
     * @dataProvider faults
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('faults')]
    public function test_a_failure_at_any_step_of_the_start_leaves_nothing(string $where, string $step, array $written): void {
        global $DB;
        $this->preventResetByRollback();
        [$adaptivequiz, $row] = $this->start_row();
        $before = catscale::user_question_stats_generation();
        $seen = null;
        $fault = function (string $at) use ($step, $before, &$seen): void {
            global $DB;
            if ($at !== $step) {
                return;
            }
            $id = (int) $DB->get_field_sql('SELECT MAX(id) FROM {adaptivequiz_attempt}');
            $seen = [
                $DB->record_exists('adaptivequiz_cat_params', ['attempt' => $id]),
                $this->starttime($id) !== false,
                catscale::user_question_stats_generation() - $before,
            ];
            throw new \RuntimeException("fails at $at");
        };
        $where === 'host' ? lifecycle::simulate_fault($fault) : start_compensation::simulate_fault($fault);
        $aborted = null;
        try {
            $this->start($adaptivequiz, $row, $aborted);
            $this->fail('The failure was swallowed.');
        } catch (\RuntimeException $e) {
            $this->assertSame("fails at $step", $e->getMessage());
        } finally {
            lifecycle::simulate_fault(null);
            start_compensation::simulate_fault(null);
        }
        $this->assertSame($written, $seen, 'What was written when the failure came.');
        $this->assertGreaterThan(0, $aborted);
        $this->assertFalse($DB->record_exists('adaptivequiz_attempt', ['id' => $aborted]));
        $this->assertFalse($DB->record_exists('adaptivequiz_cat_params', ['attempt' => $aborted]));
        $this->assertFalse($this->starttime($aborted), 'The start time is taken back.');
        $this->assertSame($before, catscale::user_question_stats_generation(), 'The renewal is taken back.');
        // Idempotent: a second abort, and the end of the request, change nothing.
        $this->assertSame(['known' => false, 'starttime' => false, 'generation' => null], start_compensation::abort($aborted));
        $this->assertSame([], start_compensation::settle());
        $this->assertSame($before, catscale::user_question_stats_generation());
    }

    /**
     * A start inside a transaction of its caller (adapter #13, re-audit 02.12.2026, nested rollback).
     *
     * Failing inside, the host aborts at once: taken back before the caller rolls back. Succeeding inside and rolled
     * back by the caller, no abort comes - the end of the request (settle) takes it back. RED before: nothing did.
     * A start that stays is forgotten there, its start time kept.
     */
    public function test_a_start_rolled_back_by_its_caller_is_taken_back(): void {
        global $DB;
        $this->preventResetByRollback();
        [$adaptivequiz, $row] = $this->start_row();
        $before = catscale::user_question_stats_generation();

        // Fails inside the caller's transaction.
        $outer = $DB->start_delegated_transaction();
        $aborted = null;
        lifecycle::simulate_fault(function (string $at): void {
            if ($at === 'init:commit') {
                throw new \RuntimeException('fails inside');
            }
        });
        try {
            $this->start($adaptivequiz, clone $row, $aborted);
            $this->fail('The failure was swallowed.');
        } catch (\RuntimeException $e) {
            $this->assertSame('fails inside', $e->getMessage());
        } finally {
            lifecycle::simulate_fault(null);
        }
        $this->assertFalse($this->starttime($aborted), 'Taken back at once.');
        $this->assertSame($before, catscale::user_question_stats_generation());
        try {
            $outer->rollback(new \RuntimeException('the caller rolls back'));
        } catch (\RuntimeException $e) {
            $this->assertSame('the caller rolls back', $e->getMessage());
        }
        $this->assertFalse($DB->record_exists('adaptivequiz_attempt', ['id' => $aborted]));

        // Succeeds inside, the caller rolls back: no abort.
        $outer = $DB->start_delegated_transaction();
        $aborted = null;
        $id = $this->start($adaptivequiz, clone $row, $aborted);
        $this->assertNull($aborted);
        $this->assertNotFalse($this->starttime($id));
        $this->assertSame([], start_compensation::settle(), 'Nothing is decided while the transaction is open.');
        try {
            $outer->rollback(new \RuntimeException('the caller rolls back'));
        } catch (\RuntimeException $e) {
            $this->assertSame('the caller rolls back', $e->getMessage());
        }
        $this->assertFalse($DB->record_exists('adaptivequiz_attempt', ['id' => $id]));
        $this->assertNotFalse($this->starttime($id), 'Left behind until the end of the request.');
        $this->assertSame(
            [$id => ['known' => true, 'starttime' => true, 'generation' => true]],
            start_compensation::settle()
        );
        $this->assertFalse($this->starttime($id));
        $this->assertSame($before, catscale::user_question_stats_generation());
        $this->assertSame([], start_compensation::settle(), 'Once.');

        // A start that stays: forgotten, its start time kept.
        $kept = $this->start($adaptivequiz, clone $row);
        $this->assertSame([], start_compensation::settle());
        $this->assertNotFalse($this->starttime($kept));
        $this->assertSame(['known' => false, 'starttime' => false, 'generation' => null], start_compensation::abort($kept));
    }

    /**
     * The end of the request with the caller's transaction still open (adapter #13 AK02, re-audits 03./04.12.2026).
     *
     * Moodle's shutdown rolls an open transaction back right after the shutdown functions, then writes the session.
     * settle(true) decides by the committed rows (a second connection): the start inside the open transaction and a
     * start rolled back earlier in the request are taken back - start time and renewal, the latest first -, a start
     * committed before is kept. RED before (03.12.): nothing was decided while a transaction was open. RED before
     * (04.12.): the start rolled back earlier stayed undecided until the end of the request.
     */
    public function test_a_start_inside_a_transaction_open_at_the_end_of_the_request_is_taken_back(): void {
        global $DB;
        $this->preventResetByRollback();
        [$adaptivequiz, $row] = $this->start_row();
        $before = catscale::user_question_stats_generation();

        // A start committed before: someone else's state for what follows.
        $kept = $this->start($adaptivequiz, clone $row);
        $keptstart = $this->starttime($kept);
        $this->assertNotFalse($keptstart);
        $this->assertSame($before + 1, catscale::user_question_stats_generation());

        // A start inside a transaction that is rolled back before the end of the request.
        $earlier = $DB->start_delegated_transaction();
        $gone = $this->start($adaptivequiz, clone $row);
        try {
            $earlier->rollback(new \RuntimeException('rolled back earlier'));
        } catch (\RuntimeException $e) {
            $this->assertSame('rolled back earlier', $e->getMessage());
        }

        // A start inside the caller's transaction, still open at the end of the request.
        $outer = $DB->start_delegated_transaction();
        $open = $this->start($adaptivequiz, clone $row);
        $this->assertNotFalse($this->starttime($open));
        $this->assertSame($before + 3, catscale::user_question_stats_generation());

        $this->assertSame([], start_compensation::settle(), 'Outside the shutdown the outcome is not known.');
        $this->assertSame(
            [
                $open => ['known' => true, 'starttime' => true, 'generation' => true],
                $gone => ['known' => true, 'starttime' => true, 'generation' => true],
            ],
            start_compensation::settle(true),
            'At the shutdown every start that is not committed is taken back, the latest first.'
        );
        $this->assertFalse($this->starttime($open));
        $this->assertFalse($this->starttime($gone));
        $this->assertSame($before + 1, catscale::user_question_stats_generation(), 'Only the kept renewal is left.');
        $this->assertSame($keptstart, $this->starttime($kept), 'The committed start keeps its start time.');
        $this->assertSame([], start_compensation::settle(true), 'Once.');

        // What the shutdown does next: the open transaction is rolled back.
        $DB->force_transaction_rollback();
        $this->assertFalse($DB->record_exists('adaptivequiz_attempt', ['id' => $open]));
        $this->assertFalse($DB->record_exists('adaptivequiz_cat_params', ['attempt' => $open]));
        $this->assertTrue($DB->record_exists('adaptivequiz_attempt', ['id' => $kept]));
        $this->assertTrue($DB->record_exists('adaptivequiz_cat_params', ['attempt' => $kept]));
        $this->assertSame([], start_compensation::settle(true));
        $this->assertSame($keptstart, $this->starttime($kept));
    }

    /**
     * A committed start whose row the open transaction deletes is kept at the shutdown (adapter #13 AK02, re-audit
     * 04.12.2026): the rollback brings the row back, so nothing of the start is taken back - its own connection does
     * not see the row, the committed view does.
     */
    public function test_a_committed_start_deleted_by_the_open_transaction_is_kept(): void {
        global $DB;
        $this->preventResetByRollback();
        [$adaptivequiz, $row] = $this->start_row();
        $kept = $this->start($adaptivequiz, clone $row);
        $keptstart = $this->starttime($kept);
        $generation = catscale::user_question_stats_generation();

        $outer = $DB->start_delegated_transaction();
        $DB->delete_records('adaptivequiz_attempt', ['id' => $kept]);
        $this->assertFalse($DB->record_exists('adaptivequiz_attempt', ['id' => $kept]));
        $this->assertSame([], start_compensation::settle(true));
        $this->assertSame($keptstart, $this->starttime($kept));
        $this->assertSame($generation, catscale::user_question_stats_generation());

        $DB->force_transaction_rollback();
        $this->assertTrue($DB->record_exists('adaptivequiz_attempt', ['id' => $kept]));
    }

    /**
     * Without a second connection the shutdown decides nothing and says so (adapter #13 AK02, re-audit 04.12.2026): a
     * start whose outcome cannot be known keeps what it set - taking back blindly could take back a committed start.
     */
    public function test_without_a_second_connection_the_shutdown_decides_nothing(): void {
        global $DB;
        $this->preventResetByRollback();
        [$adaptivequiz, $row] = $this->start_row();
        $outer = $DB->start_delegated_transaction();
        $open = $this->start($adaptivequiz, clone $row);
        $openstart = $this->starttime($open);
        $generation = catscale::user_question_stats_generation();

        // The second connection fails (the fault seam of the class; a real failed connect adds the driver's own
        // debugging and warning, which differ between Moodle versions).
        start_compensation::simulate_fault(function (string $step): void {
            if ($step === 'shutdown:connection') {
                throw new \dml_connection_exception('no second connection');
            }
        });
        try {
            $this->assertSame([], start_compensation::settle(true));
        } finally {
            start_compensation::simulate_fault(null);
        }
        $this->assertDebuggingCalled();
        $this->assertSame($openstart, $this->starttime($open));
        $this->assertSame($generation, catscale::user_question_stats_generation());

        // What the undecided start leaves behind has no effect (re-audit 04.12.2026, 20:11). Moodle rolls back; the
        // start time sits under an id without a row; the statistics come from the database at their next use.
        $DB->force_transaction_rollback();
        $this->assertFalse($DB->record_exists('adaptivequiz_attempt', ['id' => $open]));
        $this->assertFalse($DB->record_exists('adaptivequiz_cat_params', ['attempt' => $open]));
        $userid = (int) $GLOBALS['USER']->id;
        $this->assertSame(\local_catquiz\catquiz::get_user_question_stats($userid), catscale::user_question_stats($userid));
        // The next request of the session starts anew: its own id, its own start time.
        start_compensation::reset();
        $next = $this->start($adaptivequiz, clone $row);
        $this->assertNotSame($open, $next);
        $this->assertNotFalse($this->starttime($next));
        $this->assertSame([], start_compensation::settle(), 'The new start is committed and kept.');
    }

    /**
     * A failed read through the second connection takes back nothing it has not decided (adapter #13 AK02, re-audit
     * 04.12.2026, 20:11): the latest start, read before the failure, is taken back; the committed start behind it is
     * not - it stays recorded, and a later decision keeps it. The exception goes on to core_shutdown_manager.
     */
    public function test_a_failed_read_at_the_shutdown_takes_back_no_committed_start(): void {
        global $DB;
        $this->preventResetByRollback();
        [$adaptivequiz, $row] = $this->start_row();
        $kept = $this->start($adaptivequiz, clone $row);
        $keptstart = $this->starttime($kept);
        $outer = $DB->start_delegated_transaction();
        $open = $this->start($adaptivequiz, clone $row);
        $generation = catscale::user_question_stats_generation();

        $reads = 0;
        start_compensation::simulate_fault(function (string $step) use (&$reads): void {
            if ($step === 'settle:read' && ++$reads === 2) {
                throw new \dml_read_exception('read failed');
            }
        });
        try {
            start_compensation::settle(true);
            $this->fail('The failed read reaches the caller.');
        } catch (\dml_read_exception $e) {
            $this->assertSame(2, $reads);
        } finally {
            start_compensation::simulate_fault(null);
        }
        $this->assertFalse($this->starttime($open), 'The latest start was decided before the failure.');
        $this->assertSame($generation - 1, catscale::user_question_stats_generation());
        $this->assertSame($keptstart, $this->starttime($kept), 'The committed start is not taken back.');

        $DB->force_transaction_rollback();
        $this->assertSame([], start_compensation::settle(), 'Decided later, the committed start is kept.');
        $this->assertSame($keptstart, $this->starttime($kept));
    }

    /**
     * The second connection reads the primary, fresh (adapter #13 AK02, re-audit 04.12.2026, 20:11): without the read
     * replica and the persistent link of the site's options, the rest as the site has it. RED before: the site's options
     * went as they are - a replica behind could take back a committed start.
     */
    public function test_the_second_connection_reads_the_primary_fresh(): void {
        $options = ['dbport' => 5433, 'connecttimeout' => 5, 'dbpersist' => true,
            'readonly' => ['instance' => [['dbhost' => 'replica']], 'latency' => 0.5]];
        $this->assertSame(['dbport' => 5433, 'connecttimeout' => 5], start_compensation::committed_view_options($options));
        $this->assertSame([], start_compensation::committed_view_options([]));
    }

    /**
     * A repeated create callback for the same attempt changes nothing (adapter #13 AK01): no second row of CAT
     * parameters, no second setup of the caches - in the same transaction and in a later request. RED before:
     * create_new_for_attempt() wrote a row per call and the setup renewed the statistics again.
     */
    public function test_a_repeated_create_callback_changes_nothing(): void {
        global $DB;
        $this->preventResetByRollback();
        [$adaptivequiz, $row] = $this->start_row();
        $before = catscale::user_question_stats_generation();
        $call = function (stdClass $inserted) use ($adaptivequiz): void {
            $host = $this->createMock(attempt::class);
            $host->method('get_attempt')->willReturn($inserted);
            adaptivequizcatmodel_catquiz_post_create_attempt_callback($adaptivequiz, $host);
        };

        // Twice inside the start's own transaction.
        $first = clone $row;
        lifecycle::initialize($first, function (stdClass $inserted) use ($call): void {
            $call($inserted);
            $call($inserted);
        });
        $id = (int) $first->id;
        $start = $this->starttime($id);
        $this->assertNotFalse($start);
        $this->assertSame(1, $DB->count_records('adaptivequiz_cat_params', ['attempt' => $id]));
        $this->assertSame($before + 1, catscale::user_question_stats_generation());

        // Again in a later request, after the start was committed.
        start_compensation::reset();
        $this->waitForSecond();
        $call($DB->get_record('adaptivequiz_attempt', ['id' => $id]));
        $this->assertSame(1, $DB->count_records('adaptivequiz_cat_params', ['attempt' => $id]));
        $this->assertSame($before + 1, catscale::user_question_stats_generation());
        $this->assertSame($start, $this->starttime($id), 'The start time does not move.');
        $this->assertSame(
            ['known' => false, 'starttime' => false, 'generation' => null],
            start_compensation::abort($id),
            'The repetition recorded nothing to take back.'
        );
    }

    /**
     * The attempts a create callback must not set up anything for (adapter #13 AK01).
     *
     * @return array name => [what is wrong]
     */
    public static function foreign_starts(): array {
        return [
            'no attempt row' => ['missing'],
            'another activity' => ['activity'],
            'another person' => ['person'],
            'another CAT model' => ['catmodel'],
            'another CAT model as stored' => ['storedcatmodel'],
            'not in progress' => ['state'],
        ];
    }

    /**
     * A create callback for an attempt that is not the host's attempt of this activity, person and CAT model is a
     * technical error before anything is written (adapter #13 AK01). RED before: it wrote CAT parameters for any id.
     *
     * @param string $wrong
     * @dataProvider foreign_starts
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('foreign_starts')]
    public function test_the_create_callback_sets_up_nothing_for_an_attempt_that_is_not_the_hosts(string $wrong): void {
        global $DB;
        [$adaptivequiz, $row] = $this->start_row();
        $row->id = (int) $DB->insert_record('adaptivequiz_attempt', $row);
        $named = $adaptivequiz;
        switch ($wrong) {
            case 'missing':
                $DB->delete_records('adaptivequiz_attempt', ['id' => $row->id]);
                break;
            case 'activity':
                [$named] = $this->start_row();
                break;
            case 'person':
                $row->userid = (int) $row->userid + 1;
                break;
            case 'catmodel':
                $named = clone $adaptivequiz;
                $named->catmodel = '';
                break;
            case 'storedcatmodel':
                $DB->set_field('adaptivequiz', 'catmodel', '', ['id' => $adaptivequiz->id]);
                break;
            case 'state':
                $DB->set_field('adaptivequiz_attempt', 'attemptstate', attempt_state::COMPLETED, ['id' => $row->id]);
                break;
        }
        $before = catscale::user_question_stats_generation();
        $host = $this->createMock(attempt::class);
        $host->method('get_attempt')->willReturn($row);
        try {
            adaptivequizcatmodel_catquiz_post_create_attempt_callback($named, $host);
            $this->fail('The callback set up a start for an attempt that is not the host\'s.');
        } catch (\coding_exception $e) {
            $this->assertStringContainsString("attempt {$row->id}", $e->getMessage());
        }
        $this->assertSame(0, $DB->count_records('adaptivequiz_cat_params', ['attempt' => $row->id]));
        $this->assertFalse($this->starttime((int) $row->id));
        $this->assertSame($before, catscale::user_question_stats_generation());
        $this->assertSame(
            ['known' => false, 'starttime' => false, 'generation' => null],
            start_compensation::abort((int) $row->id)
        );
    }

    /**
     * A saved usage of an activity.
     *
     * @param stdClass $adaptivequiz
     * @return \question_usage_by_activity
     */
    private function usage(stdClass $adaptivequiz): \question_usage_by_activity {
        $quba = question_engine::make_questions_usage_by_activity(
            'mod_adaptivequiz',
            context_module::instance($adaptivequiz->cmid)
        );
        $quba->set_preferred_behaviour('deferredfeedback');
        return $quba;
    }

    /**
     * Without the binding the host must hold, CATquiz is not asked and the test does not stop: a technical error with
     * ids only.
     */
    public function test_a_missing_host_binding_is_a_technical_error(): void {
        $course = $this->getDataGenerator()->create_course();
        $adaptivequiz = $this->getDataGenerator()->create_module('adaptivequiz', ['course' => $course->id,
            'attemptfeedbackeditor' => ['text' => '', 'format' => FORMAT_MOODLE]]);
        $unsaved = $this->usage($adaptivequiz);
        $saved = $this->usage($adaptivequiz);
        question_engine::save_questions_usage_by_activity($saved);
        $other = $this->usage($adaptivequiz);
        question_engine::save_questions_usage_by_activity($other);
        $savedid = (int) $saved->get_id();

        $refused = [
            'no attempt' => [null, $unsaved, null, 'adapter:binding:attempt:0:0'],
            'after an answer, unbound' => [(object) ['id' => 9, 'uniqueid' => 0], $saved, 1, "adapter:binding:usage:9:{$savedid}"],
            'after an answer, another usage' => [(object) ['id' => 9, 'uniqueid' => $other->get_id()], $saved, 1,
                "adapter:binding:usage:9:{$savedid}"],
            'after an answer, unsaved' => [(object) ['id' => 9, 'uniqueid' => $savedid], $unsaved, 1, 'adapter:binding:usage:9:0'],
            'first question, another usage' => [(object) ['id' => 9, 'uniqueid' => $other->get_id()], $saved, null,
                "adapter:binding:usage:9:{$savedid}"],
        ];
        foreach ($refused as $case => [$record, $quba, $slot, $debuginfo]) {
            try {
                catquiz_item_administration::require_host_binding($record, $quba, $slot);
                $this->fail("Accepted: {$case}.");
            } catch (\moodle_exception $e) {
                $this->assertSame('hostbindingmissing', $e->errorcode, $case);
                $this->assertSame($debuginfo, $e->debuginfo, $case);
            }
        }
        // Accepted: before the first question without a usage yet, or with this one; after an answer with this one.
        catquiz_item_administration::require_host_binding((object) ['id' => 9, 'uniqueid' => 0], $unsaved, null);
        catquiz_item_administration::require_host_binding((object) ['id' => 9, 'uniqueid' => $savedid], $saved, null);
        catquiz_item_administration::require_host_binding((object) ['id' => 9, 'uniqueid' => $savedid], $saved, 1);

        // Through the item administration: the error, not an evaluation that stops the test.
        $host = $this->createMock(attempt::class);
        $host->method('get_attempt')->willReturn((object) ['id' => 9, 'uniqueid' => $other->get_id(), 'questionsattempted' => 0]);
        $administration = new catquiz_item_administration($saved, new question_answer_evaluation($saved), $adaptivequiz, $host);
        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('hostbindingmissing', 'adaptivequizcatmodel_catquiz'));
        $administration->evaluate_ability_to_administer_next_item(null);
    }

    /**
     * The CAT rows of attempts that are gone reach the host's inventory, per activity or all, and are counted there as
     * problems; nothing is written.
     */
    public function test_the_cat_rows_of_gone_attempts_reach_the_host_inventory(): void {
        global $DB;
        $course = $this->getDataGenerator()->create_course();
        $mine = $this->getDataGenerator()->create_module('adaptivequiz', ['course' => $course->id,
            'attemptfeedbackeditor' => ['text' => '', 'format' => FORMAT_MOODLE]]);
        $elsewhere = $this->getDataGenerator()->create_module('adaptivequiz', ['course' => $course->id,
            'attemptfeedbackeditor' => ['text' => '', 'format' => FORMAT_MOODLE]]);
        $cat = fn(int $hostid, int $instanceid): int => (int) $DB->insert_record('local_catquiz_attempts', (object) [
            'userid' => 2, 'component' => 'mod_adaptivequiz', 'attemptid' => $hostid, 'instanceid' => $instanceid,
            'timecreated' => time(), 'timemodified' => time()]);
        $gone = $cat(990001, (int) $mine->id);
        $cat(990002, (int) $elsewhere->id);
        $DB->insert_record('local_catquiz_progress', (object) ['attemptid' => $gone, 'userid' => 2,
            'component' => 'mod_adaptivequiz', 'json' => '{}', 'timemodified' => time()]);
        $DB->insert_record('adaptivequiz_cat_params', (object) ['attempt' => 990003, 'difficultysum' => 0,
            'standarderror' => 999, 'measure' => 0]);

        $writes = $DB->perf_get_writes();
        $scoped = orphan_inventory::for_lifecycle((int) $mine->id);
        $all = orphan_inventory::for_lifecycle(null);
        $this->assertSame($writes, $DB->perf_get_writes(), 'The inventory writes nothing.');

        $this->assertSame([$gone], $scoped['cat_attempt_without_host']['ids']);
        $this->assertSame(1, $scoped['progress_without_host']['count']);
        $this->assertArrayNotHasKey('params_without_host', $scoped, 'Params name no activity.');
        $this->assertSame(2, $all['cat_attempt_without_host']['count']);
        $this->assertSame(1, $all['params_without_host']['count']);
        foreach ($all as $entry) {
            $this->assertSame('orphan', $entry['class']);
        }

        $inventory = lifecycle::inventory((int) $mine->id);
        $this->assertSame($scoped, $inventory['catmodel']['adaptivequizcatmodel_catquiz']);
        $this->assertSame(2, lifecycle::problems($inventory));
    }
}
