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

use local_catquiz\catquiz_handler;
use local_catquiz\catscale;
use local_catquiz\local\attempt_cache;

/**
 * What the start of an attempt sets up outside the database, and how a start that the host rolled back takes exactly
 * that back (adapter #13, mod_adaptivequiz #27).
 *
 * The host creates an attempt and runs post_create_attempt_callback in one transaction. A rollback takes back the rows;
 * the session cache of CATquiz keeps what the callback set there:
 * - the start time of the attempt (`starttime_<attempt id>`);
 * - the generation of the question statistics of the session, counted up by the start.
 *
 * post_abort_attempt_callback compensates both, each only when it is still the value this start set - a later start
 * or renewal in the same session keeps its own. It runs at most once per start: a second call finds nothing recorded
 * and changes nothing. The record lives in the request that started the attempt, the only one that can roll it back.
 *
 * @package    adaptivequizcatmodel_catquiz
 * @copyright  2026 onwards Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class start_compensation {
    /** @var array<int, array> attempt id => what its start set: starttime, generation (null: not known), identity */
    private static array $started = [];

    /** @var bool Whether settle() runs at the end of this request. */
    private static bool $settling = false;

    /** @var \Closure|null A fault of a test at a step ('params', 'caches:before', 'caches:after', 'shutdown:connection',
     *       'settle:read'). */
    private static ?\Closure $fault = null;

    /**
     * Lets a test fail the start at one of its steps (adapter #13, re-audit 02.12.2026).
     *
     * @param \Closure|null $fault gets the step name; null switches it off
     */
    public static function simulate_fault(?\Closure $fault): void {
        self::$fault = $fault;
    }

    /**
     * A step of the start; a test can fail it.
     *
     * @param string $step
     */
    public static function step(string $step): void {
        if (self::$fault !== null) {
            (self::$fault)($step);
        }
    }

    /**
     * Sets up the caches of an attempt start, as CATquiz does, and records what it set.
     *
     * The record is written also when the setup fails after a write (re-audit 02.12.2026): a start the host rolls back
     * then takes back what was set up to the failure. A value counts as the start's only when the start changed it.
     *
     * @param int $attemptid adaptivequiz_attempt.id
     * @param callable|null $setup what sets the caches up; null: catquiz_handler::prepare_attempt_caches() (a test can
     *      give one that renews nothing, as an older local_catquiz)
     * @param \stdClass|null $row the host's attempt row: its activity and person identify the start beyond its id
     */
    public static function prepare(int $attemptid, ?callable $setup = null, ?\stdClass $row = null): void {
        $readable = method_exists(catscale::class, 'user_question_stats_generation');
        $before = $readable ? catscale::user_question_stats_generation() : null;
        $cache = attempt_cache::cache();
        $key = attempt_cache::key('starttime', $attemptid);
        $startbefore = $cache->get($key);
        try {
            self::step('caches:before');
            ($setup ?? [catquiz_handler::class, 'prepare_attempt_caches'])($attemptid);
            self::step('caches:after');
        } finally {
            $after = $readable ? catscale::user_question_stats_generation() : null;
            $startafter = $cache->get($key);
            self::$started[$attemptid] = [
                // Only a start time this start wrote is taken back later.
                'starttime' => ($startafter !== false && $startafter !== $startbefore) ? $startafter : false,
                // Only a renewal by this start, one step up, is taken back later.
                'generation' => ($before !== null && $after === $before + 1) ? $after : null,
                'identity' => self::identity($row),
            ];
            // A transaction around the host's may still roll the start back after the host committed its own part;
            // then no abort callback comes. At the end of the request settle() looks (re-audit 02.12.2026), also when a
            // transaction is still open then (adapter #13 AK02, 03./04.12.2026).
            if (!self::$settling && !(defined('PHPUNIT_TEST') && PHPUNIT_TEST)) {
                self::$settling = true;
                \core_shutdown_manager::register_function([self::class, 'settle'], [true]);
            }
        }
    }

    /**
     * At the end of the request: a recorded start whose attempt row is not committed - rolled back by a transaction
     * around the host's, which calls no abort - is taken back as abort() does; a start whose row is committed is
     * forgotten.
     *
     * While a transaction is open, its outcome is not known - except at the shutdown of the request (adapter #13 AK02,
     * re-audits 03./04.12.2026). core_shutdown_manager::shutdown_handler() rolls a transaction still open back right
     * after the shutdown functions, and closes the session after that (Moodle 4.5, 5.1, 5.3). So at the shutdown, a row
     * that is not committed now never will be. Which rows are committed, a second connection to the database shows - a
     * fresh one through the public driver API, which sees only committed rows. Decided that way, for every recorded
     * start, before the session is written:
     * - a start inside the open transaction: not committed, taken back;
     * - a start rolled back earlier in the request: not committed, taken back - also when another transaction is open;
     * - a committed start, even one the open transaction deletes: kept, the rollback brings its row back.
     * No internal of moodle_database is read. When the second connection cannot be opened, nothing is decided (as
     * before) and a debugging message says so. When a read through it fails, the starts decided before stay decided
     * and the rest stays undecided; the exception reaches core_shutdown_manager, which logs it and goes on with the
     * rollback and the session (re-audit 04.12.2026, 20:11). A committed start is never taken back on a failure.
     *
     * What an undecided start leaves behind is session cache only, and it has no effect (re-audit 04.12.2026, 20:11):
     * - its start time sits under the key of an attempt id that has no row; only the feedback of an existing attempt
     *   reads that key, and a new start of that id writes its own (set(), not add());
     * - its renewal of the question statistics deleted the entry of the old generation; undone or not, the
     *   statistics are read from the database at their next use - as after every regular start.
     * No database row is involved: the attempt row and its CAT parameters go with the transaction.
     *
     * @param bool $atshutdown true when called by the shutdown of the request
     * @return array attempt id => what abort() took back, for the starts taken back
     */
    public static function settle(bool $atshutdown = false): array {
        global $DB;
        if (!self::$started) {
            return [];
        }
        if (!$DB->is_transaction_started()) {
            return self::decide($DB);
        }
        if (!$atshutdown) {
            return [];
        }
        $committed = self::committed_view();
        if ($committed === null) {
            return [];
        }
        try {
            return self::decide($committed);
        } finally {
            $committed->dispose();
        }
    }

    /**
     * Decides every recorded start by whether its attempt row is there in the given view of the database, the latest
     * start first.
     *
     * @param \moodle_database $db the connection of the request (no transaction open) or a second one (committed rows)
     * @return array attempt id => what abort() took back, for the starts taken back
     */
    private static function decide(\moodle_database $db): array {
        $settled = [];
        // The latest start first: a renewal is taken back only while it is the latest (undo_user_question_stats_renewal),
        // so two starts that did not stick unwind in the order back.
        foreach (array_reverse(self::$started, true) as $attemptid => $set) {
            $conditions = ['id' => $attemptid];
            if ($set['identity'] !== null) {
                [$instance, $userid] = explode(':', $set['identity']);
                $conditions += ['instance' => (int) $instance, 'userid' => (int) $userid];
            }
            self::step('settle:read');
            if ($db->record_exists('adaptivequiz_attempt', $conditions)) {
                unset(self::$started[$attemptid]);
                continue;
            }
            $settled[$attemptid] = self::abort($attemptid);
        }
        return $settled;
    }

    /**
     * A second connection to the database of the site, for its committed rows - opened as Moodle opens its own, but
     * fresh and to the primary (committed_view_options()).
     *
     * @return \moodle_database|null null when it cannot be opened
     */
    private static function committed_view(): ?\moodle_database {
        global $CFG;
        try {
            self::step('shutdown:connection');
            $db = \moodle_database::get_driver_instance($CFG->dbtype, $CFG->dblibrary);
            $options = self::committed_view_options($CFG->dboptions ?? []);
            $db->connect($CFG->dbhost, $CFG->dbuser, $CFG->dbpass, $CFG->dbname, $CFG->prefix, $options);
            return $db;
        } catch (\Throwable $e) {
            debugging('start_compensation: no second connection at the shutdown, the starts stay undecided: '
                . $e->getMessage(), DEBUG_DEVELOPER);
            return null;
        }
    }

    /**
     * The options of the second connection (re-audit 04.12.2026, 20:11): the site's, without a read replica and
     * without a persistent link. A replica ('readonly') gets the reads of a connection that has written nothing, and
     * may not have a committed row yet - a committed start would be taken back. A persistent link ('dbpersist') with
     * the same parameters may be the request's own connection, which sees its open transaction.
     *
     * @param array $dboptions $CFG->dboptions
     * @return array
     */
    public static function committed_view_options(array $dboptions): array {
        unset($dboptions['readonly'], $dboptions['dbpersist']);
        return $dboptions;
    }

    /**
     * Takes back what the start of a rolled-back attempt set, where it is still the start's (idempotent).
     *
     * @param int $attemptid adaptivequiz_attempt.id
     * @param \stdClass|null $row the host's attempt row as it was inserted; a row of another activity or person than
     *      the start recorded is not this start - nothing is taken back
     * @return array flags for the diagnosis: known (a start of this request), starttime, generation (true: taken back,
     *      false: changed meanwhile or nothing to take back, null: not known with this local_catquiz)
     */
    public static function abort(int $attemptid, ?\stdClass $row = null): array {
        if (!array_key_exists($attemptid, self::$started)) {
            return ['known' => false, 'starttime' => false, 'generation' => null];
        }
        $set = self::$started[$attemptid];
        $identity = self::identity($row);
        if ($set['identity'] !== null && $identity !== null && $identity !== $set['identity']) {
            // The same id, another start (an id given again after a restart of the database server).
            return ['known' => false, 'starttime' => false, 'generation' => null];
        }
        unset(self::$started[$attemptid]);

        $cache = attempt_cache::cache();
        $key = attempt_cache::key('starttime', $attemptid);
        $starttime = $set['starttime'] !== false && $cache->get($key) === $set['starttime'];
        if ($starttime) {
            $cache->delete($key);
        }
        $generation = null;
        if ($set['generation'] !== null && method_exists(catscale::class, 'undo_user_question_stats_renewal')) {
            $generation = catscale::undo_user_question_stats_renewal((int) $set['generation']);
        }
        return ['known' => true, 'starttime' => $starttime, 'generation' => $generation];
    }

    /**
     * The activity and the person of a start, from the host's attempt row.
     *
     * @param \stdClass|null $row
     * @return string|null 'instance:user', null when not given
     */
    private static function identity(?\stdClass $row): ?string {
        if ($row === null || !isset($row->instance, $row->userid)) {
            return null;
        }
        return (int) $row->instance . ':' . (int) $row->userid;
    }

    /**
     * Forgets every record - for tests.
     */
    public static function reset(): void {
        self::$started = [];
        self::$fault = null;
    }
}
