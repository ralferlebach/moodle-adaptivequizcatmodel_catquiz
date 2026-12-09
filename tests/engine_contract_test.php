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

use advanced_testcase;
use adaptivequizcatmodel_catquiz\local\catmodel\itemadministration\catquiz_item_administration;

/**
 * The answer of CATquiz at the boundary to the host (local_catquiz #64, D64c).
 *
 * catquiz_handler::fetch_question_id() answers [question id, "", OK] or [0, message, status]. An answer that says both
 * - no question and OK, or a question and an end - is a technical inconsistency of the engine. It used to become a
 * regular stop of the test with the code "statusok", an end the attempt does not have.
 *
 * @package    adaptivequizcatmodel_catquiz
 * @copyright  2026 onwards Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(catquiz_item_administration::class)]
final class engine_contract_test extends advanced_testcase {
    /**
     * A question: the next item.
     */
    public function test_a_question_is_handed_out(): void {
        $evaluation = catquiz_item_administration::evaluation_for([123, '', 'statusok']);
        $this->assertFalse($evaluation->item_administration_is_to_stop());
        $this->assertSame(123, $evaluation->next_item()->question_id());
    }

    /**
     * An end with its status: a stop with the code of the status (the stop contract, unchanged).
     */
    public function test_an_end_is_a_stop_with_its_code(): void {
        $evaluation = catquiz_item_administration::evaluation_for([0, 'No question left.', 'noremainingquestions']);
        $this->assertTrue($evaluation->item_administration_is_to_stop());
        $this->assertSame('No question left.', $evaluation->stoppage_reason());
        $this->assertSame('noeligiblequestions', $evaluation->stop_code());
    }

    /**
     * An older CATquiz gives no status: a stop without a code, as before.
     */
    public function test_an_end_of_an_older_engine_has_no_code(): void {
        $evaluation = catquiz_item_administration::evaluation_for([0, 'The test ended.']);
        $this->assertTrue($evaluation->item_administration_is_to_stop());
        $this->assertNull($evaluation->stop_code());
    }

    /**
     * Data provider: contradictory answers of the engine, with the diagnosis they must carry.
     *
     * @return array
     */
    public static function contradictions(): array {
        return [
            'no question, but OK' => [[0, 'Test ended.', 'statusok'], 'adapter:contract:0:statusok:statusok'],
            'a question, but an end' => [
                [77, '', 'noremainingquestions'],
                'adapter:contract:77:noremainingquestions:noeligiblequestions',
            ],
        ];
    }

    /**
     * A contradictory answer is a technical error with the engine's question id, its status and the stop code the
     * host would have recorded - never a stop of the test.
     *
     * @param array $fetched
     * @param string $debuginfo
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('contradictions')]
    public function test_a_contradictory_answer_is_a_technical_error(array $fetched, string $debuginfo): void {
        try {
            $evaluation = catquiz_item_administration::evaluation_for($fetched);
        } catch (\moodle_exception $e) {
            $this->assertSame('enginecontractviolation', $e->errorcode);
            $this->assertSame('adaptivequizcatmodel_catquiz', $e->module);
            $this->assertSame($debuginfo, $e->debuginfo);
            return;
        }
        $this->fail('The contradictory answer became ' . ($evaluation->item_administration_is_to_stop()
            ? 'a regular stop with the code ' . var_export($evaluation->stop_code(), true)
            : 'the next question ' . var_export($evaluation->next_item()->question_id(), true)) . '.');
    }
}
