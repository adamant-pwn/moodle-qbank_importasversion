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
 * Tests for uploads used by the single-question import form.
 *
 * @package qbank_importasversion
 * @copyright 2026 Oleksandr Kulkov
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(import_form::class)]
final class import_form_test extends \advanced_testcase {
    /** @var stored_file The file selected in the submitted form. */
    private stored_file $upload;

    /** @var import_form The validated form. */
    private import_form $form;

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->upload = $this->upload_xml(file_get_unused_draft_itemid());
        import_form::mock_submit(['newfile' => $this->upload->get_itemid()]);
        $this->form = new import_form();
        $this->assertNotNull($this->form->get_data());
    }

    /**
     * Upload the same fixture each time so a replacement can have the same name and contents.
     *
     * @param int $draftid File picker draft area.
     * @param string $filename Name to use in the picker.
     * @return stored_file
     */
    private function upload_xml(int $draftid, string $filename = 'question.xml'): stored_file {
        global $USER;
        return get_file_storage()->create_file_from_pathname([
            'contextid' => context_user::instance($USER->id)->id,
            'component' => 'user',
            'filearea' => 'draft',
            'itemid' => $draftid,
            'filepath' => '/',
            'filename' => $filename,
        ], __DIR__ . '/fixtures/edited-true-false-question.xml');
    }

    /**
     * The completed XML and its directory are gone. A separate form still has its upload.
     */
    public function test_release_only_the_completed_draft(): void {
        $other = $this->upload_xml(file_get_unused_draft_itemid());

        $this->form->release_upload();

        $fs = get_file_storage();
        $files = $fs->get_area_files($this->upload->get_contextid(), 'user', 'draft', $this->upload->get_itemid());
        $this->assertEmpty($files);
        $this->assertNotFalse($fs->get_file_by_id($other->get_id()));
    }

    /**
     * A second upload can have the same path and content but a different file ID.
     */
    public function test_replacement_with_same_name_and_contents_is_preserved(): void {
        $draftid = $this->upload->get_itemid();
        $this->upload->delete();
        $replacement = $this->upload_xml($draftid);

        $this->form->release_upload();

        $this->assertNotFalse(get_file_storage()->get_file_by_id($replacement->get_id()));
    }

    /**
     * The file picker keeps two files while the user decides whether to overwrite.
     */
    public function test_pending_overwrite_preserves_both_files(): void {
        $other = $this->upload_xml($this->upload->get_itemid(), 'question (1).xml');

        $this->form->release_upload();

        $fs = get_file_storage();
        $this->assertNotFalse($fs->get_file_by_id($this->upload->get_id()));
        $this->assertNotFalse($fs->get_file_by_id($other->get_id()));
    }
}
