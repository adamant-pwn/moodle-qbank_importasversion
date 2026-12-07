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

namespace qbank_importasversion;

/**
 * Tests for importing many questions as new versions.
 *
 * @package   qbank_importasversion
 * @copyright 2026 ETH Zurich
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers    \qbank_importasversion\bulk_import
 */
final class bulk_import_test extends \advanced_testcase {
    /** @var \context the question bank context. */
    private $context;

    /** @var \stdClass[] two categories in that context. */
    private $categories;

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        // A failed save rolls back the import transaction, so the test cannot use an outer rollback.
        $this->preventResetByRollback();
        $this->setAdminUser();
        $generator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $first = $generator->create_question_category();
        $this->context = \context::instance_by_id($first->contextid);
        $second = $generator->create_question_category(['contextid' => $first->contextid]);
        $this->categories = [$first, $second];
    }

    /**
     * Create a true/false question with an ID number.
     *
     * @param int $category index into $this->categories.
     * @param string $idnumber
     * @param string $qtype
     * @return \stdClass
     */
    private function create(int $category, string $idnumber, string $qtype = 'truefalse'): \stdClass {
        $generator = $this->getDataGenerator()->get_plugin_generator('core_question');
        return $generator->create_question(
            $qtype,
            null,
            ['category' => $this->categories[$category]->id, 'idnumber' => $idnumber, 'name' => $idnumber]
        );
    }

    /**
     * Write a Moodle XML file with true/false questions.
     *
     * @param array $questions idnumber => question text.
     * @return string the file path.
     */
    private function file(array $questions): string {
        $xml = '<?xml version="1.0" encoding="UTF-8"?><quiz>';
        foreach ($questions as $idnumber => $text) {
            $xml .= '<question type="truefalse"><name><text>' . $idnumber . '</text></name>'
                . '<questiontext format="html"><text>' . $text . '</text></questiontext>'
                . '<idnumber>' . $idnumber . '</idnumber>'
                . '<answer fraction="100" format="moodle_auto_format"><text>true</text><feedback><text></text></feedback></answer>'
                . '<answer fraction="0" format="moodle_auto_format"><text>false</text><feedback><text></text></feedback></answer>'
                . '</question>';
        }
        $file = make_request_directory() . '/import.xml';
        file_put_contents($file, $xml . '</quiz>');
        return $file;
    }

    /**
     * Get the latest version of the question bank entry of a question.
     *
     * @param \stdClass $question
     * @return \stdClass with version, questiontext and status.
     */
    private function latest(\stdClass $question): \stdClass {
        global $DB;
        return $DB->get_record_sql("SELECT qv.version, q.questiontext, qv.status
                                      FROM {question_versions} qv
                                      JOIN {question} q ON q.id = qv.questionid
                                     WHERE qv.questionbankentryid = ?
                                  ORDER BY qv.version DESC", [$question->questionbankentryid], IGNORE_MULTIPLE);
    }

    public function test_import_updates_matches_in_any_category_and_skips_the_rest(): void {
        $one = $this->create(0, 'one');
        $two = $this->create(1, 'two');
        $this->create(0, 'shared');
        $this->create(1, 'shared');
        $this->create(0, 'other', 'shortanswer');
        $file = $this->file(['one' => 'New one', 'two' => 'New two', 'missing' => 'x', 'shared' => 'x', 'other' => 'x',
            '' => 'No ID number']);

        $plan = bulk_import::plan($this->context, $file);
        $this->assertSame([], $plan->errors);
        $this->assertSame(['one' => bulk_import::READY, 'two' => bulk_import::READY,
            'missing' => bulk_import::NOTFOUND, 'shared' => bulk_import::AMBIGUOUS, 'other' => bulk_import::TYPEMISMATCH,
            '' => bulk_import::NOIDNUMBER], array_column($plan->rows, 'status', 'idnumber'));
        $this->assertEquals(1, $this->latest($one)->version, 'Planning must not save anything.');

        $result = bulk_import::import($this->context, $file, false, false);
        $this->assertSame(2, $result->imported);
        $this->assertEquals(2, $this->latest($one)->version);
        $this->assertSame('New one', $this->latest($one)->questiontext);
        $this->assertSame('New two', $this->latest($two)->questiontext);
        $this->assertSame(2, count(array_filter(array_column($result->rows, 'questionid'))));
    }

    public function test_duplicate_idnumbers_in_the_file_are_skipped(): void {
        $one = $this->create(0, 'one');
        $file = make_request_directory() . '/import.xml';
        $single = file_get_contents($this->file(['one' => 'A']));
        file_put_contents($file, str_replace('</quiz>', '', $single) . substr($single, strpos($single, '<question')));

        $result = bulk_import::import($this->context, $file, false, false);
        $this->assertSame([bulk_import::DUPLICATE, bulk_import::DUPLICATE], array_column($result->rows, 'status'));
        $this->assertSame(0, $result->imported);
        $this->assertEquals(1, $this->latest($one)->version);
    }

    public function test_a_failed_save_imports_nothing(): void {
        global $DB;
        $one = $this->create(0, 'one');
        $two = $this->create(0, 'two');
        $versions = $DB->count_records('question_versions');

        // The second save fails.
        $property = new \ReflectionProperty(\question_bank::class, 'questiontypes');
        $property->setAccessible(true);
        $original = $property->getValue();
        $types = $original;
        $types['truefalse'] = $this->getMockBuilder(\qtype_truefalse::class)
            ->onlyMethods(['save_question_options'])->getMock();
        $types['truefalse']->method('save_question_options')
            ->willReturnOnConsecutiveCalls(true, (object) ['error' => 'Broken']);
        $property->setValue(null, $types);
        try {
            $result = bulk_import::import($this->context, $this->file(['one' => 'A', 'two' => 'B']), false, false);
        } finally {
            $property->setValue(null, $original);
        }

        $this->assertSame(0, $result->imported);
        $this->assertSame('two', $result->failed->idnumber);
        $this->assertSame('Broken', $result->error);
        $this->assertEquals($versions, $DB->count_records('question_versions'));
        $this->assertEquals(1, $this->latest($one)->version);
    }

    public function test_a_warning_is_saved_as_draft_only_when_allowed(): void {
        $one = $this->create(0, 'one');
        $property = new \ReflectionProperty(\question_bank::class, 'questiontypes');
        $property->setAccessible(true);
        $original = $property->getValue();
        $types = $original;
        $types['truefalse'] = $this->getMockBuilder(\qtype_truefalse::class)
            ->onlyMethods(['save_question_options'])->getMock();
        $types['truefalse']->method('save_question_options')->willReturnCallback(function () {
            return (object) ['notice' => 'Check this'];
        });
        $property->setValue(null, $types);
        try {
            $strict = bulk_import::import($this->context, $this->file(['one' => 'A']), false, false);
            $draft = bulk_import::import($this->context, $this->file(['one' => 'A']), false, true);
        } finally {
            $property->setValue(null, $original);
        }

        $this->assertSame('Check this', $strict->error);
        $this->assertSame(1, $draft->imported);
        $this->assertSame('draft', $this->latest($one)->status);
    }

    public function test_a_user_who_can_only_edit_their_own_questions_cannot_update_others(): void {
        $one = $this->create(0, 'one');
        $user = $this->getDataGenerator()->create_user();
        $roleid = create_role('Own questions', 'ownquestions', '');
        assign_capability('moodle/question:editmine', CAP_ALLOW, $roleid, $this->context->id);
        role_assign($roleid, $user->id, $this->context->id);
        $this->setUser($user);

        $plan = bulk_import::plan($this->context, $this->file(['one' => 'A']));
        $this->assertSame(bulk_import::NOPERMISSION, $plan->rows[0]->status);
    }

    public function test_every_skip_status_has_a_string(): void {
        $statuses = (new \ReflectionClass(bulk_import::class))->getConstants();
        unset($statuses['READY'], $statuses['CHUNK']);
        foreach ($statuses as $status) {
            $this->assertTrue(get_string_manager()->string_exists('status_' . $status, 'qbank_importasversion'), $status);
        }
    }

    /**
     * The question objects that Moodle's XML format reads from a file in one piece, without category entries.
     *
     * @param string $file
     * @return \stdClass[]
     */
    private function read_in_one_piece(string $file): array {
        $format = new \qformat_xml();
        $readdata = new \ReflectionMethod($format, 'readdata');
        $readdata->setAccessible(true);
        ob_start();
        $questions = $format->readquestions($readdata->invoke($format, $file));
        ob_end_clean();
        return array_values(array_filter($questions, function ($question) {
            return $question->qtype !== 'category';
        }));
    }

    /**
     * Parse a file with bulk_import::read().
     *
     * @param string $file
     * @param array $errors receives the errors.
     * @return \stdClass[]
     */
    private function read(string $file, array &$errors): array {
        $read = new \ReflectionMethod(bulk_import::class, 'read');
        $read->setAccessible(true);
        $format = new \qformat_xml();
        $errors = [];
        return $read->invokeArgs(null, [$format, $file, &$errors]);
    }

    /**
     * Remove the draft item ids, which differ between two parses of the same file.
     *
     * @param mixed $value
     * @return mixed
     */
    private function without_itemids($value) {
        if (is_object($value)) {
            $value = (array) $value;
        }
        if (!is_array($value)) {
            return $value;
        }
        $result = [];
        foreach ($value as $key => $item) {
            $result[$key] = preg_match('/itemid$/', (string) $key) ? null : $this->without_itemids($item);
        }
        return $result;
    }

    /**
     * A Moodle XML file with category entries between true/false questions.
     *
     * @param string $newline
     * @return string the file contents.
     */
    private function xml_with_categories(string $newline): string {
        $question = '<question type="truefalse"><name><text>{id}</text></name>'
            . '<questiontext format="html"><text>First line' . $newline . 'second line &amp; <![CDATA[<b>more</b>]]></text>'
            . '</questiontext><idnumber>{id}</idnumber>'
            . '<answer fraction="100" format="moodle_auto_format"><text>true</text><feedback><text></text></feedback></answer>'
            . '<answer fraction="0" format="moodle_auto_format"><text>false</text><feedback><text></text></feedback></answer>'
            . '</question>' . $newline;
        $category = '<question type="category"><category><text>$course$/top/{id}</text></category>'
            . '<info format="html"><text></text></info><idnumber></idnumber></question>' . $newline;
        return '<?xml version="1.0" encoding="UTF-8"?>' . $newline . '<quiz>' . $newline
            . str_replace('{id}', 'A', $category) . str_replace('{id}', 'one', $question)
            . str_replace('{id}', 'B', $category) . str_replace('{id}', 'two', $question)
            . str_replace('{id}', 'three', $question) . '</quiz>' . $newline;
    }

    public function test_questions_are_read_as_from_the_whole_file(): void {
        $variants = [
            'LF' => $this->xml_with_categories("\n"),
            'CRLF' => $this->xml_with_categories("\r\n"),
            'CR only' => $this->xml_with_categories("\r"),
            'BOM' => "\xEF\xBB\xBF" . $this->xml_with_categories("\n"),
            'BOM and CR only' => "\xEF\xBB\xBF" . $this->xml_with_categories("\r"),
        ];
        foreach ($variants as $name => $xml) {
            $file = make_request_directory() . '/import.xml';
            file_put_contents($file, $xml);
            $errors = [];
            $questions = $this->read($file, $errors);
            $this->assertSame([], $errors, $name);
            $this->assertSame(['one', 'two', 'three'], array_column($questions, 'idnumber'), $name);
            $this->assertEquals($this->without_itemids($this->read_in_one_piece($file)), $this->without_itemids($questions), $name);
        }
        // Category entries do not count as questions.
        $plan = bulk_import::plan($this->context, $file);
        $this->assertSame([1, 2, 3], array_column($plan->rows, 'index'));
    }

    public function test_a_malformed_file_imports_nothing(): void {
        $one = $this->create(0, 'one');
        $valid = file_get_contents($this->file(['one' => 'A', 'two' => 'B']));
        $files = [
            'error after a valid question' => str_replace('</question></quiz>', '</quiz>', $valid),
            'truncated' => substr($valid, 0, strrpos($valid, '<question')) . '<question type="truefalse"><name>',
            'not XML' => 'This is not XML.',
        ];
        // The text before the details of Moodle's "Error parsing XML: ..." message.
        $details = ['errorstring' => '', 'errorline' => 0, 'errorchar' => 0];
        $parseerror = strtok(get_string('errorparsingxml', 'error', $details), ':');
        foreach ($files as $name => $xml) {
            $file = make_request_directory() . '/import.xml';
            file_put_contents($file, $xml);
            $result = bulk_import::import($this->context, $file, false, false);
            $this->assertCount(1, $result->errors, $name);
            $this->assertStringContainsString($parseerror, $result->errors[0], $name);
            $this->assertSame([], $result->rows, $name);
            $this->assertSame(0, $result->imported, $name);
            $this->assertEquals(1, $this->latest($one)->version, $name);
        }
    }

    public function test_a_file_without_questions_is_reported(): void {
        $files = [
            'empty' => '',
            'only white space' => " \n",
            'only a BOM' => "\xEF\xBB\xBF",
            'no questions' => '<?xml version="1.0"?><quiz></quiz>',
            'only categories' => '<quiz><question type="category"><category><text>A</text></category></question></quiz>',
            'another root element' => '<other><question type="truefalse"></question></other>',
        ];
        foreach ($files as $name => $xml) {
            $file = make_request_directory() . '/import.xml';
            file_put_contents($file, $xml);
            $plan = bulk_import::plan($this->context, $file);
            $this->assertSame([get_string('noquestionsinfile', 'question')], $plan->errors, $name);
            $this->assertSame([], $plan->rows, $name);
        }
    }

    public function test_an_invalid_file_is_reported(): void {
        $file = make_request_directory() . '/import.xml';
        file_put_contents($file, 'This is not XML.');
        $plan = bulk_import::plan($this->context, $file);
        $this->assertNotEmpty($plan->errors);
        $this->assertSame([], $plan->rows);
    }
}
