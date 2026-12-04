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

use advanced_testcase;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/adaptivequiz/lib.php');

/**
 * The real end of a request with the caller's transaction open (adapter #13 AK02, re-audit 04.12.2026): a PHP process
 * of its own (tests/fixtures/start_shutdown_child.php) starts an attempt inside a transaction it rolls back, one inside
 * a transaction it leaves open, and ends - PHP's shutdown runs Moodle's.
 *
 * The contract shown: Moodle runs the shutdown functions while the transaction is still open; start_compensation then
 * takes back both starts that are not committed (start time and renewal of the session); Moodle rolls the transaction
 * back after that; at the end no row, no CAT parameters, no start time and the generation of the statistics as before.
 *
 * @package    adaptivequizcatmodel_catquiz
 * @copyright  2026 onwards Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(start_compensation::class)]
final class start_shutdown_test extends advanced_testcase {
    /**
     * Both starts that are not committed are taken back before Moodle rolls the open transaction back.
     */
    public function test_a_request_ending_with_its_transaction_open_takes_back_what_did_not_stick(): void {
        global $CFG, $DB;
        $this->resetAfterTest();
        $this->preventResetByRollback();
        if (!function_exists('proc_open')) {
            $this->markTestSkipped('proc_open is not available.');
        }
        $course = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($user->id, $course->id);
        $adaptivequiz = $this->getDataGenerator()->create_module('adaptivequiz', ['course' => $course->id,
            'catmodel' => 'catquiz', 'attemptfeedbackeditor' => ['text' => '', 'format' => FORMAT_MOODLE]]);
        $autoload = is_file($CFG->dirroot . '/vendor/autoload.php') ? $CFG->dirroot . '/vendor/autoload.php'
            : dirname($CFG->dirroot) . '/vendor/autoload.php';
        $out = make_request_directory() . '/report.json';

        $process = proc_open(
            [PHP_BINARY, $CFG->dirroot . '/mod/adaptivequiz/catmodel/catquiz/tests/fixtures/start_shutdown_child.php',
                $CFG->libdir, $autoload, (string) $adaptivequiz->id, (string) $user->id, $out],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        $this->assertIsResource($process);
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);
        // What the process wrote, the reset after the test does not know of: every table counts as written.
        foreach ($DB->get_tables(false) as $table) {
            \testing_util::set_table_modified_by_sql('UPDATE ' . $DB->get_prefix() . $table . ' SET');
        }
        $this->assertSame(0, $code, $output);
        $this->assertFileExists($out, $output);
        $report = json_decode(file_get_contents($out), true);

        $before = $report['before'];
        $this->assertSame('rolled back earlier', $report['rolledback']);
        // Before the end: the open start is there in its transaction, both set their start time and renewed.
        $this->assertTrue($report['atstart']['transaction']);
        $this->assertTrue($report['atstart']['open']['row']);
        $this->assertFalse($report['atstart']['gone']['row']);
        $this->assertTrue($report['atstart']['open']['starttime']);
        $this->assertTrue($report['atstart']['gone']['starttime']);
        $this->assertSame($before + 2, $report['atstart']['generation']);

        // Moodle's shutdown functions run with the transaction open; settle(true) took back both starts.
        $this->assertTrue($report['aftersettle']['transaction'], 'The shutdown functions run before the rollback.');
        $this->assertFalse($report['aftersettle']['open']['starttime']);
        $this->assertFalse($report['aftersettle']['gone']['starttime']);
        $this->assertSame($before, $report['aftersettle']['generation']);

        // After Moodle's shutdown: rolled back, nothing of either start left.
        $this->assertFalse($report['aftershutdown']['transaction'], 'Moodle rolls the open transaction back.');
        foreach (['open', 'gone'] as $start) {
            $this->assertFalse($report['aftershutdown'][$start]['row'], $start);
            $this->assertSame(0, $report['aftershutdown'][$start]['params'], $start);
            $this->assertFalse($report['aftershutdown'][$start]['starttime'], $start);
        }
        $this->assertSame($before, $report['aftershutdown']['generation']);
    }
}
