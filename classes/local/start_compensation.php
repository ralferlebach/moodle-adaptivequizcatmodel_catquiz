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
    /** @var array<int, array> attempt id => what its start set: starttime, generation (null: not known) */
    private static array $started = [];

    /**
     * Sets up the caches of an attempt start, as CATquiz does, and records what it set.
     *
     * @param int $attemptid adaptivequiz_attempt.id
     * @param callable|null $setup what sets the caches up; null: catquiz_handler::prepare_attempt_caches() (a test can
     *      give one that renews nothing, as an older local_catquiz)
     */
    public static function prepare(int $attemptid, ?callable $setup = null): void {
        $readable = method_exists(catscale::class, 'user_question_stats_generation');
        $before = $readable ? catscale::user_question_stats_generation() : null;
        ($setup ?? [catquiz_handler::class, 'prepare_attempt_caches'])($attemptid);
        $after = $readable ? catscale::user_question_stats_generation() : null;
        self::$started[$attemptid] = [
            'starttime' => attempt_cache::cache()->get(attempt_cache::key('starttime', $attemptid)),
            // Only a renewal by this start, one step up, is taken back later.
            'generation' => ($before !== null && $after === $before + 1) ? $after : null,
        ];
    }

    /**
     * Takes back what the start of a rolled-back attempt set, where it is still the start's (idempotent).
     *
     * @param int $attemptid adaptivequiz_attempt.id
     * @return array flags for the diagnosis: known (a start of this request), starttime, generation (true: taken back,
     *      false: changed meanwhile or nothing to take back, null: not known with this local_catquiz)
     */
    public static function abort(int $attemptid): array {
        if (!array_key_exists($attemptid, self::$started)) {
            return ['known' => false, 'starttime' => false, 'generation' => null];
        }
        $set = self::$started[$attemptid];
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
     * Forgets every record - for tests.
     */
    public static function reset(): void {
        self::$started = [];
    }
}
