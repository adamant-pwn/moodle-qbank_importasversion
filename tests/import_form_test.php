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

use context_user;
use qbank_importasversion\form\import_form;
use stored_file;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once(__DIR__ . '/../classes/form/import_form.php');

/**
 * Tests for the file selected by the single-question import form.
 *
 * @package   qbank_importasversion
 * @copyright 2026 Oleksandr Kulkov
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers    \qbank_importasversion\form\import_form
 */
final class import_form_test extends \advanced_testcase {
    /** @var stored_file First upload in the draft area. */
    private stored_file $original;

    /** @var import_form Form after validation, before the controller copies the XML. */
    private import_form $form;

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->original = $this->upload(file_get_unused_draft_itemid(), 'question.xml');
        import_form::mock_submit(['newfile' => $this->original->get_itemid()]);
        $this->form = new import_form();
        $this->assertTrue($this->form->is_validated());
    }

    /**
     * Add a question XML file to the teacher's draft area.
     *
     * @param int $draftid Draft area used by the file picker.
     * @param string $name Filename in the picker.
     * @param string $fixture XML fixture to upload.
     * @return stored_file The new upload.
     */
    private function upload(int $draftid, string $name, string $fixture = 'edited-true-false-question.xml'): stored_file {
        global $USER;
        return get_file_storage()->create_file_from_pathname([
            'contextid' => context_user::instance($USER->id)->id,
            'component' => 'user',
            'filearea' => 'draft',
            'itemid' => $draftid,
            'filepath' => '/',
            'filename' => $name,
        ], __DIR__ . '/fixtures/' . $fixture);
    }

    /**
     * The picker keeps both files while a second tab asks whether to overwrite the original.
     */
    public function test_pending_overwrite_keeps_both_uploads_and_selects_the_first(): void {
        $pending = $this->upload($this->original->get_itemid(), 'question (1).xml', 'merge-source-tagged.xml');

        $data = $this->form->get_import_data();

        $fs = get_file_storage();
        $this->assertNotFalse($fs->get_file_by_id($this->original->get_id()));
        $this->assertNotFalse($fs->get_file_by_id($pending->get_id()));
        $this->assertSame((int)$this->original->get_id(), (int)$data->file->get_id());
        $this->assertSame($this->original->get_contenthash(), $data->file->get_contenthash());
    }

    /**
     * Selecting the same file again creates a new upload under the original name.
     */
    public function test_replaced_upload_stops_the_import(): void {
        $draftid = $this->original->get_itemid();
        $this->original->delete();
        $replacement = $this->upload($draftid, 'question.xml');

        $this->assertNull($this->form->get_import_data());
        $this->assertNotFalse(get_file_storage()->get_file_by_id($replacement->get_id()));
    }

    /**
     * Replacing the contents in place keeps the file ID.
     */
    public function test_changed_contents_stop_the_import(): void {
        $replacement = $this->upload(file_get_unused_draft_itemid(), 'other.xml', 'merge-source-tagged.xml');
        $this->original->replace_file_with($replacement);

        $this->assertNull($this->form->get_import_data());
        $this->assertSame($replacement->get_contenthash(), $this->original->get_contenthash());
    }
}
