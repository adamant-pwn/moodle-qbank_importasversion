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
 * Defines the import questions form.
 *
 * @package    qbank_importasversion
 * @copyright  2023 Andreas Steiger andreas.steiger@math.ethz.ch
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace qbank_importasversion\form;

defined('MOODLE_INTERNAL') || die();

use file_storage;
use moodle_exception;
use moodleform;
use qformat_xml;
use stdClass;
use stored_file;

require_once($CFG->libdir . '/formslib.php');
require_once($CFG->dirroot . '/question/format.php');
require_once($CFG->dirroot . '/question/format/xml/format.php');

/**
 * Form to import questions as new versions into the question bank.
 *
 * @copyright  2023 Andreas Steiger andreas.steiger@math.ethz.ch
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class import_form extends moodleform {
    /** @var stored_file|null XML selected when the form was validated. */
    private ?stored_file $validatedfile = null;

    #[\Override]
    protected function definition() {
        $mform = $this->_form;

        $mform->addElement(
            'filepicker',
            'newfile',
            get_string('import'),
            null,
            ['accepted_types' => '.xml']
        );
        $mform->addRule('newfile', null, 'required', null, 'client');

        $mform->addElement('advcheckbox', 'force', get_string('forceimport', 'qbank_importasversion'));
        $mform->addHelpButton('force', 'forceimport', 'qbank_importasversion');
        $mform->setDefault('force', 0);
        $mform->setType('force', PARAM_BOOL);

        $mform->addElement('hidden', 'id');
        $mform->setType('id', PARAM_INT);

        $mform->addElement('hidden', 'courseid');
        $mform->setType('courseid', PARAM_INT);

        $mform->addElement('hidden', 'cmid');
        $mform->setType('cmid', PARAM_INT);

        $mform->addElement('hidden', 'returnurl');
        $mform->setType('returnurl', PARAM_LOCALURL);

        // Submit and cancel buttons.
        $buttonarray = [];
        $buttonarray[] = $mform->createElement('submit', 'submitbutton', get_string('import'));
        if (\core_tag_tag::is_enabled('core_question', 'question')) {
            $buttonarray[] = $mform->createElement(
                'submit',
                'mergetagsbutton',
                get_string('importandmergetags', 'qbank_importasversion')
            );
        }
        $buttonarray[] = $mform->createElement('cancel');
        $mform->addGroup($buttonarray, 'buttonar', '', [' '], false);
        $mform->closeHeaderBefore('buttonar');
    }

    /**
     * Checks that a file has been uploaded, and that it is of a plausible type.
     *
     * @param array $data the submitted data.
     * @param array $errors the errors so far.
     * @return array the updated errors.
     */
    protected function validate_uploaded_file($data, $errors) {
        global $CFG;

        if (empty($data['newfile'])) {
            $errors['newfile'] = get_string('required');
            return $errors;
        }

        $files = $this->get_draft_files('newfile');
        if (!is_array($files) || count($files) < 1) {
            $errors['newfile'] = get_string('required');
            return $errors;
        }

        $qformat = new qformat_xml();

        $file = reset($files);
        if (!$qformat->can_import_file($file)) {
            $a = new stdClass();
            $a->actualtype = $file->get_mimetype();
            $a->expectedtype = $qformat->mime_type();
            $errors['newfile'] = get_string('importwrongfiletype', 'question', $a);
            return $errors;
        }

        $fileerrors = $qformat->validate_file($file);
        if ($fileerrors) {
            $errors['newfile'] = $fileerrors;
        } else {
            $this->validatedfile = $file;
        }

        return $errors;
    }

    #[\Override]
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        $errors = $this->validate_uploaded_file($data, $errors);
        return $errors;
    }

    /**
     * Release the XML after a successful import, unless the selection has changed.
     */
    public function release_upload(): void {
        $upload = $this->validatedfile;
        if (!$upload) {
            return;
        }

        // A second tab can upload another file to this draft while Moodle imports the first.
        $contextid = $upload->get_contextid();
        $draftid = $upload->get_itemid();
        $files = get_file_storage()->get_area_files($contextid, 'user', 'draft', $draftid);
        $current = $files[$upload->get_pathnamehash()] ?? null;
        $dirhash = file_storage::get_pathname_hash($contextid, 'user', 'draft', $draftid, '/', '.');
        if (
            count($files) !== 2 || !isset($files[$dirhash]) || !$current ||
            $current->get_id() !== $upload->get_id() ||
            $current->get_contenthash() !== $upload->get_contenthash()
        ) {
            return;
        }

        // Delete only the two records we checked. A fresh lookup could include a later upload.
        $files[$dirhash]->delete();
        $current->delete();
    }
}
