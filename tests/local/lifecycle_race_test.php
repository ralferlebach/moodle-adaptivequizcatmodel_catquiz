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

use adaptivequizcatmodel_catquiz\trace_scenario;
use advanced_testcase;
use mod_adaptivequiz\local\attempt\lifecycle;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/adaptivequiz/catmodel/catquiz/tests/fixtures/trace_scenario.php');
require_once($CFG->dirroot . '/mod/adaptivequiz/tests/fixtures/concurrent_processes.php');
require_once($CFG->dirroot . '/mod/adaptivequiz/lib.php');
require_once($CFG->dirroot . '/mod/adaptivequiz/locallib.php');
require_once($CFG->dirroot . '/local/catquiz/lib.php');

/**
 * The lifecycle of mod_adaptivequiz #27 with the real CAT model (adapter #13, re-audit 01.12.2026 evening §3.3): real
 * processes, the callbacks of this sub-plugin and the selection of CATquiz - not the test CAT model of the host.
 *
 * - A reset or a deletion while CATquiz selects the next item (after the selection wrote the progress, before the
 *   usage is saved and bound): it waits for the person's request, then removes the attempt with everything CATquiz
 *   holds for it - no CAT attempt, no progress, no orphan in the inventory of host and CAT model.
 * - A deletion while an attempt starts (the CAT model's callback in the start transaction): it waits; afterwards the
 *   start is gone whole.
 *
 * @package    adaptivequizcatmodel_catquiz
 * @copyright  2026 onwards Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(start_compensation::class)]
final class lifecycle_race_test extends advanced_testcase {
    use \mod_adaptivequiz_concurrent_processes;

    /**
     * The tests skip the feedback in this process; the next test of the suite must not inherit it. Left set, the
     * replays of scale_set_complete_replay_test ran without feedback (full suite 02.12.2026: se_max, no standard error).
     */
    protected function tearDown(): void {
        putenv('CATQUIZ_TESTING_SKIP_FEEDBACK');
        parent::tearDown();
    }

    /**
     * What CATquiz and the host hold for a person.
     *
     * @param int $userid
     * @return int[]
     */
    private function held(int $userid): array {
        global $DB;
        $catattempts = $DB->get_fieldset_select('local_catquiz_attempts', 'id', 'userid = ?', [$userid]);
        return [
            'hostattempts' => $DB->count_records('adaptivequiz_attempt', ['userid' => $userid]),
            'catattempts' => count($catattempts),
            'progress' => $DB->count_records('local_catquiz_progress', ['userid' => $userid]),
            'params' => (int) $DB->count_records_sql('SELECT COUNT(1) FROM {adaptivequiz_cat_params} p
                LEFT JOIN {adaptivequiz_attempt} a ON a.id = p.attempt WHERE a.id IS NULL'),
        ];
    }

    /**
     * The removals.
     *
     * @return array
     */
    public static function removals(): array {
        return ['course reset' => ['reset'], 'deleting the attempt' => ['delete']];
    }

    /**
     * A removal while CATquiz selects the next item of the person waits for that request and then leaves nothing.
     *
     * @dataProvider removals
     * @param string $removal
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('removals')]
    public function test_a_removal_during_the_selection_waits_and_leaves_nothing(string $removal): void {
        global $DB;
        $this->require_concurrent_processes();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        putenv('CATQUIZ_TESTING_SKIP_FEEDBACK=true');
        $this->setAdminUser();
        $scenario = trace_scenario::create($this->getDataGenerator());
        $this->setUser($scenario->userid);
        $first = $scenario->request(null);
        $this->assertNotNull($first['questionid'], 'The first item was administered.');
        $row = $DB->get_record('adaptivequiz_attempt', ['id' => $first['attemptid']], '*', MUST_EXIST);
        $this->assertSame(1, $this->held($scenario->userid)['catattempts']);
        $this->barriers();

        $answers = $this->at_the_same_time(2, function (int $process) use ($scenario, $row, $removal) {
            global $DB;
            if ($process === 0) {
                $this->setUser($scenario->userid);
                $handshake = null;
                lifecycle::simulate_fault(function (string $name) use (&$handshake): void {
                    if ($name === 'item:selected' && $handshake === null) {
                        // CATquiz has chosen the next item and written the progress; the usage is not saved yet.
                        $this->signal('selected');
                        $handshake = $this->hold_until_person_waits();
                    }
                });
                try {
                    $result = $scenario->request(true);
                    return ['result' => $result['questionid'] !== null ? 'next' : 'stopped', 'handshake' => $handshake];
                } catch (\moodle_exception $e) {
                    return ['result' => $e->errorcode, 'handshake' => $handshake];
                }
            }
            $this->wait_for('selected');
            $this->announce_person_locks();
            if ($removal === 'reset') {
                adaptivequiz_reset_userdata((object) ['courseid' => $scenario->adaptivequiz->course,
                    'reset_adaptivequiz_all' => 1]);
            } else {
                adaptivequiz_delete_attempt($scenario->adaptivequiz, $row);
            }
            return ['removed' => !$DB->record_exists('adaptivequiz_attempt', ['id' => $row->id])];
        });

        $this->assertArrayHasKey('ok', $answers[0], json_encode($answers));
        $this->assertArrayHasKey('ok', $answers[1], json_encode($answers));
        $this->assertSame('seen', $answers[0]['ok']['handshake'], 'The removal did not wait for the selection.');
        $this->assertSame('next', $answers[0]['ok']['result'], json_encode($answers));
        $this->assertTrue($answers[1]['ok']['removed']);
        $this->assertSame(
            ['hostattempts' => 0, 'catattempts' => 0, 'progress' => 0, 'params' => 0],
            $this->held($scenario->userid),
            json_encode($answers)
        );
        $inventory = lifecycle::inventory((int) $scenario->adaptivequiz->id);
        $this->assertSame(0, lifecycle::problems($inventory), json_encode($inventory));
    }

    /**
     * A deletion of the activity while an attempt starts with the CAT model's callback waits for the start and leaves
     * nothing of either. Host #27 (re-audit 02.12.2026): when the start's request still runs its phase once the
     * deletion holds the activity, the deletion deletes nothing (attemptbusy) and the start goes on whole; run again
     * after it, the deletion leaves nothing.
     */
    public function test_deleting_the_activity_during_a_start_leaves_nothing(): void {
        global $DB;
        $this->require_concurrent_processes();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        putenv('CATQUIZ_TESTING_SKIP_FEEDBACK=true');
        $this->setAdminUser();
        $scenario = trace_scenario::create($this->getDataGenerator());
        $this->barriers();

        $answers = $this->at_the_same_time(2, function (int $process) use ($scenario) {
            global $DB;
            if ($process === 0) {
                $this->setUser($scenario->userid);
                $handshake = null;
                lifecycle::simulate_fault(function (string $name) use (&$handshake): void {
                    if ($name === 'init:commit' && $handshake === null) {
                        // The row and the CAT model's state are written, not committed. The deletion finds no person
                        // with an attempt yet; it waits for the start on the row of the activity (database lock).
                        $this->signal('started');
                        $handshake = $this->hold_until_waited();
                    }
                });
                try {
                    $result = $scenario->request(null);
                    return ['result' => $result['questionid'] !== null ? 'first' : 'stopped', 'handshake' => $handshake];
                } catch (\moodle_exception $e) {
                    return ['result' => $e->errorcode, 'handshake' => $handshake];
                }
            }
            $this->wait_for('started');
            try {
                adaptivequiz_delete_instance($scenario->adaptivequiz->id);
                return ['deleted' => !$DB->record_exists('adaptivequiz', ['id' => $scenario->adaptivequiz->id])];
            } catch (\moodle_exception $e) {
                return ['deleted' => false, 'error' => $e->errorcode];
            }
        });

        $this->assertArrayHasKey('ok', $answers[0], json_encode($answers));
        $this->assertArrayHasKey('ok', $answers[1], json_encode($answers));
        // Seen on PostgreSQL; on MariaDB without the right PROCESS not observable (then the pause of the fixture).
        $this->assertContains($answers[0]['ok']['handshake'], ['seen', 'unobservable'], 'The deletion did not wait.');
        if (!$answers[1]['ok']['deleted']) {
            $this->assertSame('attemptbusy', $answers[1]['ok']['error'] ?? null, json_encode($answers));
            $this->assertSame('first', $answers[0]['ok']['result'], 'The start went on whole: ' . json_encode($answers));
            $this->assertSame(1, $this->held($scenario->userid)['hostattempts']);
            $this->assertSame(1, $this->held($scenario->userid)['catattempts']);
            adaptivequiz_delete_instance($scenario->adaptivequiz->id);
            $this->assertFalse($DB->record_exists('adaptivequiz', ['id' => $scenario->adaptivequiz->id]));
        }
        $this->assertSame(
            ['hostattempts' => 0, 'catattempts' => 0, 'progress' => 0, 'params' => 0],
            $this->held($scenario->userid),
            json_encode($answers)
        );
        $this->assertSame(0, lifecycle::problems(lifecycle::inventory()), json_encode(lifecycle::inventory()));
    }
}
