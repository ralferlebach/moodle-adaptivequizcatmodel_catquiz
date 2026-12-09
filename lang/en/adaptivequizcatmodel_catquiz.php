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
 * Strings for the English language.
 *
 * @package    adaptivequizcatmodel_catquiz
 * @copyright  2023 Vitaly Potenko <potenkov@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['cleanupfailed'] = 'The CATquiz data of {$a->what} could not be deleted. Nothing was deleted: the data is as before and the deletion can run again. Cause: {$a->cause}';
$string['enginecontractviolation'] = 'CATquiz answered with a question and a status that do not match. Nothing was changed; please open the activity again. If this repeats, tell the teacher.';
$string['formelementnegative'] = 'Input a positive number from 1 to 999';
$string['formlowlevelgreaterthan'] = 'Lowest level must be less than highest level';
$string['highestlevel'] = 'Highest level of difficulty';
$string['highestlevel_help'] = 'The highest or most difficult level the assessment can select questions from.  During an attempt the activity will not go beyond this level of difficulty';
$string['hostbindingmissing'] = 'The attempt is not bound to its questions as expected. Nothing was changed; please open the activity again. If this repeats, tell the teacher.';
$string['itemadministration:stopbecauseincorrectanswer'] = 'You have answered incorrectly, so we stopped the attempt, sorry :P';
$string['itemadministration:stopbecausenomorequestions'] = 'We have run out of questions, you won!';
$string['lowestlevel'] = 'Lowest level of difficulty';
$string['lowestlevel_help'] = 'The lowest or least difficult level the assessment can select questions from.  During an attempt the activity will not go beyond this level of difficulty';
$string['pluginname'] = 'Catquiz CAT model';
$string['privacy:metadata:local_catquiz'] = 'What CATquiz computes for an attempt - abilities per scale, the working state and the timings of the attempt - is stored by local_catquiz, in the context of this activity.';
$string['recoveryneedscatquiz'] = 'The recovery of older CATquiz results needs a local_catquiz that rejects attempts beyond their maximum number of questions (adaptivequizcatmodel_catquiz #8). It runs once local_catquiz is upgraded.';
$string['resultsource'] = 'CATquiz, scale "{$a}" (ability)';
$string['resultsourcenoscale'] = 'CATquiz (no scale selected yet)';
