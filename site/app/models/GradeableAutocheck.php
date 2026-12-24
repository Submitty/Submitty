<?php

namespace app\models;

use app\libraries\Core;
use app\libraries\DiffViewer;
use app\libraries\Utils;

/**
 * Class GradeableAutocheck
 *
 * Contains information pertaining to the autocheck element that's contained within a
 * GradeableTestcase. There is 0+ autochecks per GradeableTestcase.
 *
 * @method string getIndex()
 * @method DiffViewer getDiffViewer()
 * @method string getDescription()
 * @method array[] getMessages()
 * @method boolean getPublic()
 * @method boolean isDisplayAsSequenceDiagram()
 */
class GradeableAutocheck extends AbstractModel {
    /** @prop
     * @var string */
    protected $index;

    /** @var DiffViewer DiffViewer instance to hold the student, instructor, and differences */
    protected $diff_viewer;

    /** @prop
     * @var string Description to show for displaying the diff */
    protected $description = "";

    /** @prop
     * @var array[] Message to show underneath the description for a diff */
    protected $messages = [];

    /** @prop
     * @var boolean If this check's file is in results_public */
    protected $public;

    /** @prop
     * @var boolean If this check's file should be displayed as a sequence diagram */
    protected $display_as_sequence_diagram;

    /**
     * GradeableAutocheck constructor.
     *
     * @param Core $core
     * @param array $details
     * @param string $course_path
     * @param string $results_path
     * @param string $results_public_path
     * @param int $idx
     */
    public function __construct(Core $core, $details, $course_path, $results_path, $results_public_path, $idx) {
        parent::__construct($core);
        $this->index = $idx;

        if (isset($details['description'])) {
            $this->description = Utils::prepareHtmlString($details['description']);
        }

        if (isset($details['messages'])) {
            foreach ($details['messages'] as $message) {
                $this->messages[] = ['message' => $message['message'],
                                            'type' => Utils::prepareHtmlString($message['type'])];
            }
        }

        if (isset($details["display_as_sequence_diagram"])) {
            $this->display_as_sequence_diagram = $details["display_as_sequence_diagram"];
        }
        else {
            $this->display_as_sequence_diagram = false;
        }

        // These names are appended to a results or course folder path, so ignore any with a ".." segment, which could
        // point outside that folder
        foreach (["actual_file", "expected_file", "difference_file", "image_difference_file"] as $key) {
            if (
                isset($details[$key])
                && (!is_string($details[$key]) || in_array("..", explode("/", $details[$key]), true))
            ) {
                unset($details[$key]);
                $this->core->addErrorMessage("Invalid {$key} in the autograding results.");
            }
        }

        $actual_file = $expected_file = $expected_string = $difference_file = $image_difference = "";

        if (isset($details["actual_file"])) {
            $this->public = (isset($details["results_public"]) && $details["results_public"]);
            $path = ($this->public ? $results_public_path : $results_path) . "/details/" . $details["actual_file"];

            if (file_exists($path)) {
                $actual_file = $path;
            }
        }

        if (isset($details["use_expected_string"])) {
            if (isset($details["expected_string"])) {
                $expected_string = $details["expected_string"];
            }
            else {
                $this->core->addErrorMessage("Expected string not specified.");
            }
        }
        elseif (isset($details["expected_file"])) {
            if (substr($details["expected_file"], 0, 11) == "test_output") {
                if (file_exists($course_path . "/" . $details["expected_file"])) {
                    $expected_file = $course_path . "/" . $details["expected_file"];
                }
                else {
                    $this->core->addErrorMessage("Expected file not found.");
                }
            }
            elseif (substr($details["expected_file"], 0, 16) == "generated_output") {
                $result_path_array = array_reverse(explode("/", $results_path));
                $path_array = explode("/", $details["expected_file"]);
                $inserted_array = [$result_path_array[2],"random_output"];
                array_splice($path_array, 1, 0, $inserted_array);
                if (file_exists($course_path . "/" . implode('/', $path_array))) {
                    $expected_file = $course_path . "/" . implode('/', $path_array);
                }
                else {
                    $expected_file = $course_path . "/" . implode('/', $path_array);
                    $this->core->addErrorMessage($expected_file);
                }
            }
            elseif (substr($details["expected_file"], 0, 13) == "random_output") {
                if (file_exists($results_path . "/" . $details["expected_file"])) {
                    $expected_file = $results_path . "/" . $details["expected_file"];
                }
                else {
                    $this->core->addErrorMessage("Expected file not found.");
                }
            // Try to find the file in the details directory. Do not print an error,
            // as the file is likely student generated.
            }
            else {
                if (file_exists($results_path . "/details/" . $details["expected_file"])) {
                    $expected_file = $results_path . "/details/" . $details["expected_file"];
                }
            }
        }

        if (isset($details["difference_file"]) && file_exists($results_path . "/details/" . $details["difference_file"])) {
            $difference_file = $results_path . "/details/" . $details["difference_file"];
        }

        if (
            isset($details["image_difference_file"])
            && file_exists($results_path . "/details/" . $details["image_difference_file"])
        ) {
            $this->index = $idx;
            $image_difference = $results_path . "/details/" . $details["image_difference_file"];
        }

        $this->diff_viewer = new DiffViewer($actual_file, $expected_file, $expected_string, $difference_file, $image_difference, strval($this->index));
    }
}
