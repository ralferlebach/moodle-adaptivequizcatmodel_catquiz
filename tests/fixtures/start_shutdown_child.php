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

/**
 * A request that ends with its caller's transaction open (adapter #13 AK02, re-audit 04.12.2026) - run as a process of
 * its own by start_shutdown_test, on the site of the PHPUnit run (PHPUNIT_UTIL: no reset, no test lock).
 *
 * It starts an attempt inside a transaction that it rolls back, then one inside a transaction it leaves open, and ends.
 * PHP's shutdown runs Moodle's: the shutdown functions (start_compensation::settle(true), then the probe), then the
 * rollback of the open transaction, then the session is written. The probe notes what it sees right after settle(),
 * and once more after Moodle's whole shutdown (a PHP shutdown function registered during it runs after it).
 *
 * Arguments: Moodle's lib directory, Composer's autoload.php, activity id, user id, output file.
 *
 * @package    adaptivequizcatmodel_catquiz
 * @copyright  2026 onwards Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// phpcs:disable moodle.Files.MoodleInternal.MoodleInternalGlobalState
// Loaded as admin/tool/phpunit/cli/util.php loads the test site: PHPUnit's bootstrap of Moodle as a utility.
define('PHPUNIT_UTIL', true);
[, $libdir, $autoload, $adaptivequizid, $userid, $out] = $argv;
require($autoload);
require($libdir . '/phpunit/bootstrap.php');
require_once($CFG->dirroot . '/mod/adaptivequiz/catmodel/catquiz/lib.php');

use adaptivequizcatmodel_catquiz\local\start_compensation;
use local_catquiz\catscale;
use local_catquiz\local\attempt_cache;
use mod_adaptivequiz\local\attempt\lifecycle;

\core\session\manager::set_user($DB->get_record('user', ['id' => (int) $userid], '*', MUST_EXIST));
$adaptivequiz = $DB->get_record('adaptivequiz', ['id' => (int) $adaptivequizid], '*', MUST_EXIST);

/**
 * A start through the host's lifecycle and the real callbacks of this sub-plugin.
 *
 * @param stdClass $adaptivequiz
 * @return int the attempt id
 */
function start_shutdown_child_start(stdClass $adaptivequiz): int {
    $row = (object) ['instance' => $adaptivequiz->id, 'userid' => (int) $GLOBALS['USER']->id,
        'attemptstate' => 'inprogress', 'attemptstopcriteria' => '', 'questionsattempted' => 0, 'difficultysum' => 0,
        'standarderror' => 999, 'measure' => 0, 'timecreated' => time(), 'timemodified' => time()];
    lifecycle::initialize(
        $row,
        function (stdClass $inserted) use ($adaptivequiz): void {
            $host = new class ($inserted) extends \mod_adaptivequiz\local\attempt {
                /** @var stdClass */
                private $row;
                /**
                 * Only the row.
                 * @param stdClass $row
                 */
                public function __construct(stdClass $row) {
                    $this->row = $row;
                }
                /**
                 * The row.
                 * @return stdClass
                 */
                public function get_attempt(): stdClass {
                    return $this->row;
                }
            };
            adaptivequizcatmodel_catquiz_post_create_attempt_callback($adaptivequiz, $host);
        },
        function (stdClass $inserted) use ($adaptivequiz): void {
            adaptivequizcatmodel_catquiz_post_abort_attempt_callback($adaptivequiz, $inserted);
        }
    );
    return (int) $row->id;
}

/**
 * What the probe sees.
 *
 * @param int[] $ids
 * @return array
 */
function start_shutdown_child_state(array $ids): array {
    global $DB;
    $state = ['transaction' => $DB->is_transaction_started(), 'generation' => catscale::user_question_stats_generation()];
    foreach ($ids as $name => $id) {
        $state[$name] = [
            'row' => $DB->record_exists('adaptivequiz_attempt', ['id' => $id]),
            'params' => $DB->count_records('adaptivequiz_cat_params', ['attempt' => $id]),
            'starttime' => attempt_cache::cache()->get(attempt_cache::key('starttime', $id)) !== false,
        ];
    }
    return $state;
}

$report = ['before' => catscale::user_question_stats_generation()];
$earlier = $DB->start_delegated_transaction();
$ids = ['gone' => start_shutdown_child_start($adaptivequiz)];
try {
    $earlier->rollback(new \RuntimeException('rolled back earlier'));
} catch (\RuntimeException $e) {
    $report['rolledback'] = $e->getMessage();
}
$outer = $DB->start_delegated_transaction();
$ids['open'] = start_shutdown_child_start($adaptivequiz);
$report['atstart'] = start_shutdown_child_state($ids);

// As start_compensation::prepare() registers it outside a PHPUnit run - first, so it runs before the probe.
\core_shutdown_manager::register_function([start_compensation::class, 'settle'], [true]);
\core_shutdown_manager::register_function(function () use (&$report, $ids, $out): void {
    $report['aftersettle'] = start_shutdown_child_state($ids);
    register_shutdown_function(function () use (&$report, $ids, $out): void {
        $report['aftershutdown'] = start_shutdown_child_state($ids);
        file_put_contents($out, json_encode($report));
    });
});
// The request ends here, with $outer open.
