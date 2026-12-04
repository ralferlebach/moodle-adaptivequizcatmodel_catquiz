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

use local_catquiz\local\attempt\cat_model_params;

/**
 * The CAT state of an attempt start: only for the host's attempt the callback names, and only once (adapter #13 AK01).
 *
 * post_create_attempt_callback gets an activity and an attempt from the host. The host calls it once per start, under
 * its creation lock and in the transaction of the start - but the callback does not rely on that:
 * - require_host() reads the attempt and its activity back from the database. The attempt has to exist, be in progress,
 *   belong to the activity the callback names and to the person of the row; the activity has to use this CAT model -
 *   as stored, not only in the object the host passes (re-audit 04.12.2026: a stale object). Anything else is a
 *   technical error before anything is written; the host rolls the start back.
 * - params_once() writes the CAT parameters of the attempt only when there are none. A repeated callback finds them
 *   and changes nothing - neither a second row nor a second setup of the caches.
 *
 * No lock and no index of its own (adapter #13 AK01, re-audit 04.12.2026) - the host's contract covers it:
 * - mod_adaptivequiz creates an attempt only under the lock `adaptivequiz_attemptcreate_<activity>_<user>`
 *   (classes/local/attempt.php, lifecycle::PERSON_LOCKS), so two starts of one person in one activity never overlap;
 * - lifecycle::initialize() inserts the row and calls this callback in one delegated transaction: before the commit,
 *   the row is visible only to that request, so no other request gets past require_host() for it;
 * - after the commit the host calls post_create_attempt_callback for that attempt no more. Should it ever (or anyone
 *   else), params_once() finds the parameters and changes nothing (test_a_repeated_create_callback_changes_nothing,
 *   also in a later request after the commit).
 *
 * @package    adaptivequizcatmodel_catquiz
 * @copyright  2026 onwards Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class attempt_start {
    /** @var string The value of adaptivequiz.catmodel for this CAT model. */
    public const COMPONENT = 'catquiz';

    /**
     * The host's attempt the callback names, as the database holds it.
     *
     * @param \stdClass $adaptivequiz the activity the callback names
     * @param \stdClass $row the attempt row the host gives
     * @return \stdClass the stored attempt row
     * @throws \coding_exception when the attempt is not the host's attempt of this activity, person and CAT model (the
     *      CAT model as passed and as stored)
     */
    public static function require_host(\stdClass $adaptivequiz, \stdClass $row): \stdClass {
        global $DB;
        $id = (int) ($row->id ?? 0);
        $stored = $id > 0 ? $DB->get_record('adaptivequiz_attempt', ['id' => $id]) : false;
        $problem = null;
        if (!$stored) {
            $problem = 'there is no such attempt';
        } else if ((int) $stored->instance !== (int) $adaptivequiz->id || (int) ($row->instance ?? 0) !== (int) $adaptivequiz->id) {
            $problem = 'the attempt is not one of the activity';
        } else if ((int) $stored->userid !== (int) ($row->userid ?? 0)) {
            $problem = 'the attempt is not one of the person';
        } else if (!self::uses_this_model($adaptivequiz, (int) $stored->instance)) {
            $problem = 'the activity does not use this CAT model';
        } else if ((string) $stored->attemptstate !== 'inprogress') {
            $problem = 'the attempt is not in progress';
        }
        if ($problem !== null) {
            throw new \coding_exception("post_create_attempt_callback for attempt $id: $problem");
        }
        return $stored;
    }

    /**
     * Whether the activity uses this CAT model - in the object the host passes and as stored.
     *
     * @param \stdClass $adaptivequiz the activity the callback names
     * @param int $instance adaptivequiz.id of the stored attempt
     * @return bool
     */
    private static function uses_this_model(\stdClass $adaptivequiz, int $instance): bool {
        global $DB;
        return (string) ($adaptivequiz->catmodel ?? '') === self::COMPONENT
            && (string) $DB->get_field('adaptivequiz', 'catmodel', ['id' => $instance]) === self::COMPONENT;
    }

    /**
     * Writes the CAT parameters of an attempt when it has none.
     *
     * @param int $attemptid adaptivequiz_attempt.id
     * @return bool true: written now; false: there already (a repeated callback)
     */
    public static function params_once(int $attemptid): bool {
        global $DB;
        if ($DB->record_exists(cat_model_params::TABLE, ['attempt' => $attemptid])) {
            return false;
        }
        cat_model_params::create_new_for_attempt($attemptid);
        return true;
    }
}
