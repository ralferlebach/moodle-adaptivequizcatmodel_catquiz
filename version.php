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
 * Plugin basic info.
 *
 * @package    adaptivequizcatmodel_catquiz
 * @copyright  2023 Georg Maißer <georg.maisser@wunderbyte.at>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$plugin->version = 2026120402;
$plugin->release = '1.0.4';
$plugin->maturity = MATURITY_ALPHA;
$plugin->requires = 2024100700;
// Issue #31 (local_catquiz): the line for Moodle 4.5. "incompatible" keeps it off 5.0 and later.
$plugin->supported = [405, 405];
$plugin->incompatible = 500;
$plugin->component = 'adaptivequizcatmodel_catquiz';
$plugin->dependencies = [
    // 2026100902 brings the result contract (mod_adaptivequiz issue #14), which this subplugin implements;
    // 2026100905 the stop codes of issue #20, which this subplugin hands over; 2026111700 the test information
    // source (mod_adaptivequiz #25) and the stop codes scalescomplete and noeligiblebeforeminimum (#12);
    // 2026111701 the switch of the request timing (mod_adaptivequiz #17), which trace_test checks.
    // 2026120200 the lifecycle of mod_adaptivequiz #27 (post_abort_attempt_callback, lifecycle_inventory_callback, the
    // host binding the item administration checks).
    'mod_adaptivequiz' => 2026120300,
];
