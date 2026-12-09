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

namespace adaptivequizcatmodel_catquiz\local\catmodel\itemadministration;

use adaptivequizcatmodel_catquiz\local\catmodel\stop_code;
use local_catquiz\catquiz_handler;
use mod_adaptivequiz\local\attempt;
use mod_adaptivequiz\local\itemadministration\item_administration;
use mod_adaptivequiz\local\itemadministration\item_administration_evaluation;
use mod_adaptivequiz\local\itemadministration\next_item;
use local_catquiz\local\question\question_answer_evaluation;
use question_usage_by_activity;
use stdClass;

/**
 * Contains implementations of the item administration interface.
 *
 * @package    adaptivequizcatmodel_catquiz
 * @copyright  2023 Vitaly Potenko <potenkov@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class catquiz_item_administration implements item_administration {
    /** @var string The status of an answer of CATquiz that carries a question (local_catquiz\local\status::OK). */
    public const ENGINE_STATUS_OK = 'statusok';

    /**
     * @var question_usage_by_activity $quba
     */
    private $quba;

    /**
     * @var question_answer_evaluation
     */
    private $questionanswerevaluation;

    /**
     * @var stdClass $adaptivequiz
     */
    private $adaptivequiz;

    /**
     * @var attempt $attempt
     */
    private attempt $attempt;

    /**
     * The constructor.
     *
     * @param question_usage_by_activity $quba
     * @param question_answer_evaluation $questionanswerevaluation
     * @param stdClass $adaptivequiz
     * @param attempt $attempt
     */
    public function __construct(
        question_usage_by_activity $quba,
        question_answer_evaluation $questionanswerevaluation,
        stdClass $adaptivequiz,
        attempt $attempt
    ) {
        $this->quba = $quba;
        $this->questionanswerevaluation = $questionanswerevaluation;
        $this->adaptivequiz = $adaptivequiz;
        $this->attempt = $attempt;
    }

    /**
     * Implements the interface.
     *
     * The example logic is to stop the attempt if the question is answered incorrectly, in case of a correct answer just fetch
     * any random question from the configured pool.
     *
     * @param int|null $previousquestionslot
     * @return item_administration_evaluation
     */
    public function evaluate_ability_to_administer_next_item(?int $previousquestionslot): item_administration_evaluation {
        global $CFG;
        require_once($CFG->dirroot . '/mod/adaptivequiz/catmodel/catquiz/lib.php');
        // The share of this sub-plugin in the timeline of CATquiz (adapter #6).
        return adaptivequizcatmodel_catquiz_span('adapter:evaluate', fn() => $this->evaluate($previousquestionslot));
    }

    /**
     * The evaluation itself.
     *
     * @param int|null $previousquestionslot
     * @return item_administration_evaluation
     */
    private function evaluate(?int $previousquestionslot): item_administration_evaluation {
        /* Issue #6: when the previous item is still unanswered (for example the page
           was reloaded before the answer was submitted), reuse its existing QUBA slot
           instead of selecting a new question. Selecting a new question here would
           make mod_adaptivequiz add a SECOND slot for the same item, letting the
           question usage and the CAT progress diverge - the attempt then runs past
           its configured length. This has to happen before the CAT selection, not
           after it. */
        if (
            $previousquestionslot !== null
            && $this->quba->get_question_state($previousquestionslot)->is_active()
        ) {
            // A reload: traced as a request of its own kind, it used to leave no trace at all (adapter #6). The
            // attempt is only read while the trace is on.
            $timeline = '\\local_catquiz\\local\\monitoring\\timeline';
            if (adaptivequizcatmodel_catquiz_tracing() && defined($timeline . '::KIND_RELOAD')) {
                $record = $this->attempt->get_attempt();
                if (isset($record->id)) {
                    adaptivequizcatmodel_catquiz_note('attemptid', (int) $record->id);
                    $timeline::attempt((int) $record->id, (int) ($record->questionsattempted ?? 0), $timeline::KIND_RELOAD);
                }
            }
            return adaptivequizcatmodel_catquiz_span(
                'adapter:slot_reuse',
                fn() => item_administration_evaluation::with_next_item(next_item::from_quba_slot($previousquestionslot)),
                ['reused' => true]
            );
        }

        $record = $this->attempt->get_attempt();
        // Adapter #13: CATquiz is asked only for an attempt the host has bound to this usage.
        self::require_host_binding($record, $this->quba, $previousquestionslot);
        try {
            $meta = isset($record->id) ? ['attemptid' => (int) $record->id] : [];
            if ($meta) {
                adaptivequizcatmodel_catquiz_note('attemptid', $meta['attemptid']);
            }
            // The selection of CATquiz as seen from this sub-plugin, inside adapter:evaluate (adapter #6).
            $fetched = adaptivequizcatmodel_catquiz_span(
                'adapter:fetch_question_id',
                fn() => catquiz_handler::fetch_question_id($this->adaptivequiz->id, 'mod_adaptivequiz', $record),
                $meta
            );
        } catch (\moodle_exception $e) {
            throw self::session_exception_for($e);
        }
        return self::evaluation_for($fetched);
    }

    /**
     * What the answer of CATquiz means for the host: the next question or a stop.
     *
     * The contract of catquiz_handler::fetch_question_id(): a question is [question id, "", status OK], an end
     * [0, message, status]. An answer that says both - no question and OK, or a question and a status other than OK
     * - is a technical inconsistency of the engine (local_catquiz #64, D64c): it becomes a technical error, never a
     * stop of the test and never a question. A stop would end the attempt with a reason it does not have. An older
     * CATquiz gives no status; its answers stay as they were.
     *
     * @param array $fetched the answer of catquiz_handler::fetch_question_id()
     * @return item_administration_evaluation
     * @throws \moodle_exception enginecontractviolation, with `adapter:contract:<question id>:<status>:<stop code>`
     */
    public static function evaluation_for(array $fetched): item_administration_evaluation {
        [$questionid, $errormessage] = $fetched;
        $status = isset($fetched[2]) ? (string) $fetched[2] : null;
        $ok = $status === self::ENGINE_STATUS_OK;
        if ($status !== null && $status !== '' && (($questionid === 0) === $ok)) {
            // The stop code the host would have recorded - for the diagnosis only, no stop is made.
            $code = (string) stop_code::from_status($status);
            if (function_exists('adaptivequizcatmodel_catquiz_note')) {
                adaptivequizcatmodel_catquiz_note('contract', "{$questionid}:{$status}");
            }
            throw new \moodle_exception(
                'enginecontractviolation',
                'adaptivequizcatmodel_catquiz',
                '',
                null,
                "adapter:contract:{$questionid}:{$status}:{$code}"
            );
        }

        if ($questionid === 0) {
            // Why, as a code (mod_adaptivequiz #20); an older CATquiz gives no status.
            return item_administration_evaluation::with_stoppage_reason(
                $errormessage,
                stop_code::from_status($fetched[2] ?? null)
            );
        }

        return item_administration_evaluation::with_next_item(next_item::from_question_id($questionid));
    }

    /**
     * Refuses an attempt the host has not bound as this request expects (adapter #13, mod_adaptivequiz #27) - a
     * technical error, never a stop of the test: a stop would end the attempt with a reason it does not have and
     * finalise a measurement from a state the host does not hold.
     *
     * - The attempt must exist (an id).
     * - After an answer or a timeout (a previous slot): the attempt holds this usage, saved.
     * - Before the first question: the attempt holds no usage yet, or this one.
     *
     * The error carries ids only (`adapter:binding:<what>:<attempt id>:<usage id>`), no question or person data.
     *
     * @param mixed $record the attempt row of the host
     * @param question_usage_by_activity $quba
     * @param int|null $previousquestionslot
     * @throws \moodle_exception hostbindingmissing
     */
    public static function require_host_binding($record, question_usage_by_activity $quba, ?int $previousquestionslot): void {
        $attemptid = is_object($record) && isset($record->id) ? (int) $record->id : 0;
        $bound = is_object($record) ? (int) ($record->uniqueid ?? 0) : 0;
        $usage = ctype_digit((string) $quba->get_id()) ? (int) $quba->get_id() : 0;
        $what = null;
        if ($attemptid <= 0) {
            $what = 'attempt';
        } else if ($previousquestionslot !== null && ($bound <= 0 || $bound !== $usage)) {
            $what = 'usage';
        } else if ($previousquestionslot === null && $bound > 0 && $bound !== $usage) {
            $what = 'usage';
        }
        if ($what === null) {
            return;
        }
        if (function_exists('adaptivequizcatmodel_catquiz_note')) {
            adaptivequizcatmodel_catquiz_note('binding', $what);
        }
        throw new \moodle_exception(
            'hostbindingmissing',
            'adaptivequizcatmodel_catquiz',
            '',
            null,
            "adapter:binding:{$what}:{$attemptid}:{$usage}"
        );
    }

    /**
     * What the activity is to be told about an exception of CATquiz (local_catquiz #96).
     *
     * A saved test state that does not belong to this attempt is refused by CATquiz, fail-closed. That is
     * no error of the page: the person gets the message of CATquiz on the activity page, the attempt stays
     * untouched. A host without the exception type for that, and every other exception, is passed on.
     *
     * @param \moodle_exception $e
     * @return \moodle_exception
     */
    public static function session_exception_for(\moodle_exception $e): \moodle_exception {
        $type = '\\mod_adaptivequiz\\local\\catmodel\\catmodel_session_exception';
        if ($e->module === 'local_catquiz' && $e->errorcode === 'progressintegrityerror' && class_exists($type)) {
            // The message itself - getMessage() carries the debug information as well when debugging is on.
            return new $type(get_string($e->errorcode, $e->module, $e->a), $e->debuginfo ?? null);
        }
        return $e;
    }
}
