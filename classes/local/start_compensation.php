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

    /** @var \Closure|null A fault of a test at a step of the start ('params', 'caches:before', 'caches:after'). */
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
            $outermost = self::outermost_transaction();
            self::$started[$attemptid] = [
                // Only a start time this start wrote is taken back later.
                'starttime' => ($startafter !== false && $startafter !== $startbefore) ? $startafter : false,
                // Only a renewal by this start, one step up, is taken back later.
                'generation' => ($before !== null && $after === $before + 1) ? $after : null,
                'identity' => self::identity($row),
                // The outermost transaction the start ran in; held weakly, it never keeps a finished one alive.
                'transaction' => $outermost === null ? null : \WeakReference::create($outermost),
            ];
            // A transaction around the host's may still roll the start back after the host committed its own part;
            // then no abort callback comes. At the end of the request settle() looks (re-audit 02.12.2026); a
            // transaction still open then is rolled back by the shutdown right after (adapter #13 AK02, 03.12.2026).
            if (!self::$settling && !(defined('PHPUNIT_TEST') && PHPUNIT_TEST)) {
                self::$settling = true;
                \core_shutdown_manager::register_function([self::class, 'settle'], [true]);
            }
        }
    }

    /**
     * At the end of the request: a recorded start whose attempt row is not there - rolled back by a transaction around
     * the host's, which calls no abort - is taken back as abort() does; a start whose row is there is forgotten.
     *
     * While a transaction is still open, its outcome is not known - except at the shutdown of the request: Moodle's
     * shutdown rolls a transaction still open back right after the shutdown functions (core_shutdown_manager). Then
     * exactly the starts that ran inside that transaction are taken back (adapter #13 AK02, re-audit 03.12.2026: before,
     * their start time and renewal outlived the rollback). Starts of other, finished transactions are left as they are
     * until no transaction is open - the open one may still change what their rows look like.
     *
     * @param bool $atshutdown true when called by the shutdown of the request
     * @return array attempt id => what abort() took back, for the starts taken back
     */
    public static function settle(bool $atshutdown = false): array {
        global $DB;
        $settled = [];
        if (!self::$started) {
            return $settled;
        }
        if ($DB->is_transaction_started()) {
            $open = $atshutdown ? self::outermost_transaction() : null;
            if ($open === null) {
                return $settled;
            }
            foreach (self::$started as $attemptid => $set) {
                if ($set['transaction'] !== null && $set['transaction']->get() === $open) {
                    $settled[$attemptid] = self::abort($attemptid);
                }
            }
            return $settled;
        }
        foreach (self::$started as $attemptid => $set) {
            $conditions = ['id' => $attemptid];
            if ($set['identity'] !== null) {
                [$instance, $userid] = explode(':', $set['identity']);
                $conditions += ['instance' => (int) $instance, 'userid' => (int) $userid];
            }
            if ($DB->record_exists('adaptivequiz_attempt', $conditions)) {
                unset(self::$started[$attemptid]);
                continue;
            }
            $settled[$attemptid] = self::abort($attemptid);
        }
        return $settled;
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
     * The outermost open delegated transaction of the database - the one whose end decides about everything inside.
     *
     * Moodle has no public accessor for it; the list is read without changing it. Without the list (another database
     * class) null: settle() then decides only when no transaction is open, as before.
     *
     * @return \moodle_transaction|null
     */
    private static function outermost_transaction(): ?\moodle_transaction {
        global $DB;
        if (!$DB->is_transaction_started()) {
            return null;
        }
        try {
            $list = (new \ReflectionProperty(\moodle_database::class, 'transactions'))->getValue($DB);
        } catch (\ReflectionException $e) {
            return null;
        }
        $first = is_array($list) ? reset($list) : false;
        return $first instanceof \moodle_transaction ? $first : null;
    }

    /**
     * Forgets every record - for tests.
     */
    public static function reset(): void {
        self::$started = [];
        self::$fault = null;
    }
}
