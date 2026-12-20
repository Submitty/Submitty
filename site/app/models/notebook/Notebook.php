<?php

namespace app\models\notebook;

use app\libraries\CodeMirrorUtils;
use app\libraries\Core;
use app\libraries\FileUtils;
use app\models\AbstractModel;
use app\exceptions\NotImplementedException;
use app\exceptions\AuthorizationException;
use app\exceptions\FileNotFoundException;
use app\exceptions\IOException;

/**
 * @method array getInputs()
 * @method array getNotebook()
 * @method array getImagePaths()
 * @method array getFileSubmissions()
 * @method array getItemPool()
 * @method string getGradeableId()
 */
class Notebook extends AbstractModel {
    /** @prop
     * @var array parsed notebook from the config */
    protected $notebook;
    /** @prop
     * @var array notebook elements that can hold user input */
    protected $inputs = [];
    /** @prop
     * @var string parsed notebook from the config */
    protected $gradeable_id;
    /** @prop
     * @var array of image names and their locations */
    protected $image_paths;
    /** @prop
     * @var array of file_submission notebook cells */
    protected $file_submissions = [];
    /** @prop
     * @var array of items. **/
    protected $item_pool = [];


    public function __construct(Core $core, array $details, string $gradeable_id) {
        parent::__construct($core);

        $this->gradeable_id = $gradeable_id;
        $this->parseNotebook($details);
    }


    protected function parseNotebook(array $details): void {
         // Setup $this->notebook
        $actual_input = [];
        $this->notebook = [];
        $this->item_pool = $details["item_pool"] ?? [];

        // For each item in the notebook array inside the $details collect data and assign to variables in
        // $this->notebook
        for ($i = 0; $i < count($details); $i++) {
            $notebook_cell = $details[$i];
            $do_add = true;

            // These values are appended to a submission or test_input folder path, so reject any with a ".."
            // segment, which would point outside that folder
            foreach (['filename', 'image', 'directory'] as $path_key) {
                if (
                    isset($notebook_cell[$path_key])
                    && (!is_string($notebook_cell[$path_key]) || in_array('..', explode('/', $notebook_cell[$path_key]), true))
                ) {
                    throw new \InvalidArgumentException("Invalid notebook {$path_key}: " . json_encode($notebook_cell[$path_key]));
                }
            }

            // If cell is of markdown type then figure out if it is markdown_string or markdown_file and pass this
            // markdown forward as 'data' as opposed to 'string' or 'file'
            if (
                isset($notebook_cell['type'])
                && $notebook_cell['type'] === 'markdown'
            ) {
                $markdown = $this->getMarkdownData($notebook_cell);

                // Remove string or file from $notebook_cell
                unset($notebook_cell['markdown_string']);
                unset($notebook_cell['markdown_file']);

                // Read as data
                $notebook_cell['markdown_data'] = $markdown;

                // If next entry is an input type, we assign this as a label - otherwise it is plain markdown
                if ($i < count($details) - 1) {
                    $next_cell = &$details[$i + 1];
                    if (
                        isset($next_cell['type'])
                        && ($next_cell['type'] == 'short_answer' || $next_cell['type'] == 'multiple_choice')
                    ) {
                        $next_cell['label'] = $markdown;
                        // Do not add current cell to notebook, since it is embedded in the label
                        $do_add = false;
                    }
                }
            }
            elseif (
                isset($notebook_cell['type'])
                && $notebook_cell['type'] === 'short_answer'
            ) {
                $notebook_cell['codemirror_mode'] = CodeMirrorUtils::getCodeMirrorMode($notebook_cell['programming_language'] ?? null);
            }

            // Add this cell $this->notebook
            if ($do_add) {
                $this->notebook[] = $notebook_cell;
            }

            // If cell is a type of input add it to the $actual_inputs array
            if (isset($notebook_cell['type']) && in_array($notebook_cell['type'], ['short_answer', 'multiple_choice'])) {
                $actual_input[] = $notebook_cell;
            }

            if (
                isset($notebook_cell['type'])
                && $notebook_cell['type'] === 'file_submission'
                && !in_array($notebook_cell, $this->file_submissions)
            ) {
                $notebook_cell['label'] = $notebook_cell['label'] ?? "";
                $this->file_submissions[] = $notebook_cell;
            }
        }

        $this->image_paths = $this->getNotebookImagePaths();

        // Setup $this->inputs
        for ($i = 0; $i < count($actual_input); $i++) {
            if ($actual_input[$i]['type'] == 'short_answer') {
                    $this->inputs[$i] = new SubmissionCodeBox($this->core, $actual_input[$i]);
            }
            elseif ($actual_input[$i]['type'] == 'multiple_choice') {
                $actual_input[$i]['allow_multiple'] = $actual_input[$i]['allow_multiple'] ?? false;

                $this->inputs[$i] = new SubmissionMultipleChoice($this->core, $actual_input[$i]);
            }
        }

        if (isset($details['item_pool'])) {
            $this->notebook['item_pool'] = $details['item_pool'];
        }
    }


    private function getMarkdownData($cell) {
        // If markdown_string is set then just return that
        if (isset($cell['markdown_string'])) {
            return $cell['markdown_string'];
        }
        elseif (isset($cell['markdown_file'])) {
            // Else if markdown_file is set then read the file and return its contents
            // TODO: Implement reading from markdown_file and passing that along
            throw new NotImplementedException("Reading from a markdown_file is not yet implemented.");
        }
        else {
            // Else something unexpected happened
            throw new \InvalidArgumentException("An error occurred parsing notebook data.\n" .
                "Markdown configuration may only specify one of 'markdown_string' or 'markdown_file'");
        }
    }


   /**
    * Gets a new 'notebook' which contains information about most recent submissions
    *
    * @return array An updated 'notebook' which has the most recent submission data entered into the
    * @param array $new_notebook a notebook config to parse
    * @param int $version which version to get notebook submission values from
    * @param string $student_id which student's notebook to pull data from
    * @param ?int $display_version selected version (may not be active version)
    * @param string $gradeable_id
    */
    public function getMostRecentNotebookSubmissions(int $version, array $new_notebook, string $student_id, ?int $display_version, string $gradeable_id): array {
        foreach ($new_notebook as $notebookKey => $notebookVal) {
            if (isset($notebookVal['type'])) {
                if ($notebookVal['type'] == "short_answer") {
                    // If no previous submissions set string to default initial_value
                    if ($version === 0) {
                        $recentSubmission = $notebookVal['initial_value'] ?? "";
                        $version_answer = $notebookVal['initial_value'] ?? "";
                    }
                    else {
                        // Else there has been a previous submission try to get it
                        try {
                            // Try to get the most recent submission
                            $recentSubmission = $this->getRecentSubmissionContents($notebookVal['filename'], $version, $student_id);
                            //get answer for the selected display version
                            if ($display_version !== 0) {
                                $question_name = $notebookVal['filename'];
                                $file_path = $this->core->getConfig()->getCoursePath();
                                $file_path = FileUtils::joinPaths($file_path, "submissions", $gradeable_id, $student_id, $display_version, $question_name);
                                $version_answer = rtrim(file_get_contents($file_path));
                            }
                            else {
                                $version_answer = $notebookVal['initial_value'] ?? "";
                            }
                        }
                        catch (AuthorizationException $e) {
                            // If the user lacked permission then just set to default instructor provided string
                            $recentSubmission = $notebookVal['initial_value'] ?? "";
                            $version_answer = $notebookVal['initial_value'] ?? "";
                        }
                    }

                    // Add field to the array
                    $new_notebook[$notebookKey]['recent_submission'] = $recentSubmission;
                    $new_notebook[$notebookKey]['version_submission'] = $version_answer;
                }
                elseif ($notebookVal['type'] == "multiple_choice") {
                    // If no previous submissions do nothing, else there has been, so try and get it
                    if ($version === 0) {
                        continue;
                    }
                    else {
                        try {
                            // Try to get the most recent submission and add field to array
                            $recentSubmission = $this->getRecentSubmissionContents($notebookVal['filename'], $version, $student_id);
                            $new_notebook[$notebookKey]['recent_submission'] = $recentSubmission;
                            //get answer for the selected display version
                            if ($display_version !== 0) {
                                $question_name = $notebookVal['filename'];
                                $file_path = $this->core->getConfig()->getCoursePath();
                                $file_path = FileUtils::joinPaths($file_path, "submissions", $gradeable_id, $student_id, $display_version, $question_name);
                                $version_answer = rtrim(file_get_contents($file_path));
                                // Add field to the array
                                $new_notebook[$notebookKey]['version_submission'] = $version_answer;
                            }
                            else {
                                $new_notebook[$notebookKey]['version_submission'] = '';
                            }
                        }
                        catch (AuthorizationException $e) {
                            // If failed to get the most recent submission then skip
                            continue;
                        }
                    }
                }
            }
        }

        // Operate on notebook to add prev_submission field to inputs
        return $new_notebook;
    }


    /**
     * Get the data from the student's most recent submission
     *
     * @param string $filename Name of the file to collect the data out of
     * @param int $version which version to get from
     * @param string $student_id id of which user to collect data from
     * @throws AuthorizationException if the user lacks permissions to read the submissions file
     * @throws FileNotFoundException if file with passed filename could not be found
     * @throws IOException if there was an error reading contents from the file
     * @return string if successful returns the contents of a students most recent submission
     */
    private function getRecentSubmissionContents(string $filename, int $version, string $student_id): string {

        // Get items in path to student's submission folder
        $course_path = $this->core->getConfig()->getCoursePath();
        $gradable_dir = $this->getGradeableId();

        // Join path items
        $complete_file_path = FileUtils::joinPaths(
            $course_path,
            'submissions',
            $gradable_dir,
            $student_id,
            strval($version),
            $filename
        );

        // Check if the user has permission to access this submission
        $isAuthorized = $this->core->getAccess()->canI('path.read', ["dir" => "submissions", "path" => $complete_file_path]);

        // If user lacks permission to get the submission contents throw Auth exception
        if (!$isAuthorized) {
            throw new AuthorizationException("The user lacks permissions to access this data.");
        }

        // If desired file does not exist in the most recent submission directory throw exception
        if (!file_exists($complete_file_path)) {
            throw new FileNotFoundException("Unable to locate submission file.");
        }

        // Read file contents into string
        $file_contents = file_get_contents($complete_file_path);

        // If file_contents is False an error has occurred
        if ($file_contents === false) {
            throw new IOException("An error occurred retrieving submission contents.");
        }

        // Remove trailing newline
        $file_contents = rtrim($file_contents, "\n");

        return $file_contents;
    }


    private function getNotebookImagePaths() {
        $image_paths = [];
        foreach ($this->notebook as $cell) {
            if (isset($cell['type']) && $cell['type'] == "image") {
                $image_name = $cell['image'];
                $imgPath = FileUtils::joinPaths(
                    $this->core->getConfig()->getCoursePath(),
                    'test_input',
                    $this->gradeable_id,
                    $image_name
                );
                $content_type = FileUtils::getContentType($imgPath);
                if (substr($content_type, 0, 5) === 'image') {
                    // Read image path, convert to base64 encoding
                    $inputImageData = base64_encode(file_get_contents($imgPath));
                    // Format the image SRC:  data:{mime};base64,{data};
                    $inputimagesrc = 'data: ' . mime_content_type($imgPath) . ';charset=utf-8;base64,' . $inputImageData;
                    // insert the sample image data
                    $image_paths[$image_name] = $inputimagesrc;
                }
            }
        }
        return $image_paths;
    }


    public function getNumParts(): int {
        return count($this->file_submissions);
    }

    public function getTestCases(): array {
        $ret = [];
        foreach ($this->item_pool as $item) {
            if ($item["testcases"]) {
                $ret += $item["testcases"];
            }
        }
        return $ret;
    }
}
