<?php

namespace app\models\gradeable;

use app\libraries\Core;
use app\libraries\DateUtils;
use app\libraries\FileUtils;
use app\libraries\GradingQueue;
use app\models\AbstractModel;

/**
 * Class AutoGradedVersion
 * @package app\models\gradeable
 *
 * Data about and results of autograding for one submission version
 *
 * @method int getVersion()
 * @method float getNonHiddenNonExtraCredit()
 * @method float getNonHiddenExtraCredit()
 * @method float getHiddenNonExtraCredit()
 * @method float getHiddenExtraCredit()
 * @method \DateTime getSubmissionTime()
 * @method bool isAutogradingComplete()
 * @method string getAutograderMachine()
 */
class AutoGradedVersion extends AbstractModel {
    /** @var GradedGradeable Reference to the GradedGradeable */
    private $graded_gradeable = null;
    /** @prop
     * @var int The submission version for this AutoGradedVersion */
    protected $version = 0;
    /** @prop
     * @var float The number of "normal" points */
    protected $non_hidden_non_extra_credit = 0;
    /** @prop
     * @var float The number of "normal extra credit" points */
    protected $non_hidden_extra_credit = 0;
    /** @prop
     * @var float The number of "hidden" points */
    protected $hidden_non_extra_credit = 0;
    /** @prop
     * @var float The number of "hidden extra credit" points */
    protected $hidden_extra_credit = 0;
    /** @prop
     * @var \Datetime Time the user submitted this version */
    protected $submission_time = null;
    /** @prop
     * @var bool If the autograding has complete for this version */
    protected $autograding_complete = false;
    /** @prop
     * @var string The name of the worker machine that graded this version. */
    protected $autograder_machine = null;

    /** @prop
     * @var AutoGradedTestcase[] The testcases for this version indexed by testcase id (lazy loaded)  */
    private $graded_testcases = null;
    /** @prop
     * @var float The number of early submission incentive points this version is worth */
    private $early_incentive_points = 0.0;
    /** @var AutoGradedVersionHistory[] Array of history info loaded from history.json in results folder
     *      This will only have a size more than 1 if the version was graded multiple times
     */
    private $history = [];

    /** @prop
     * @var string[] An array of the names of all meta files in submission directory */
    private $meta_files = null;
    /** @prop
     * @var array[] An array indexed by part number of array of file paths
     *      Note: paths are relative to part directory
     *      Note: 0'th part contains all files, flattened
     */
    private $files = null;
    /** @prop
     * @var array<string,string>[] An array of all the processed submission files  */
    private $submissions_processed_files = null;
    /** @prop
     * @var array[] An array of all the autograded results files  */
    private $results_files = null;
    /** @prop
     * @var array[] An array of all the autograded results public files  */
    private $results_public_files = null;

    /** @prop
     * @var int The position of the submission in the queue (0 if being graded, -1 if not in queue)
     *      Note: null default value used to indicate that no queue status data has been loaded
     */
    private $queue_position = null;

    /** @var array<mixed>|null Cached validated autograding_error.json payload */
    private ?array $autograding_error = null;

    /** @var bool Whether autograding_error.json has been loaded from disk */
    private bool $autograding_error_loaded = false;

    /**
     * AutoGradedVersion constructor.
     * @param Core $core
     * @param GradedGradeable $graded_gradeable
     * @param array $details
     * @throws \InvalidArgumentException If the submission time failed to parse
     */
    public function __construct(Core $core, GradedGradeable $graded_gradeable, array $details) {
        parent::__construct($core);

        if ($graded_gradeable === null) {
            throw new \InvalidArgumentException('Graded gradeable cannot be null');
        }
        $this->graded_gradeable = $graded_gradeable;
        $this->setVersionInternal($details['version']);
        $this->setPointsInternal($details);
        $this->setSubmissionTimeInternal($details['submission_time']);
        $this->setAutogradingCompleteInternal($details['autograding_complete']);
    }

    public function toArray() {
        $details = parent::toArray();

        // Make sure to convert the date into a string
        $details['submission_time'] = DateUtils::dateTimeToString($this->submission_time);

        // Serialize the lazy-loaded testcase results
        $details['testcases'] = parent::parseObject($this->getTestcases());

        return $details;
    }

    /**
     * Loads information about the status of out item in the queue
     */
    private function loadQueueStatus() {
        $this->queue_position = $this->core->getGradingQueue()->getQueueStatusAGV($this);
    }

    /**
     * Loads information about all files submitted for this version
     */
    private function loadSubmissionFiles() {
        $submitter_id = $this->graded_gradeable->getSubmitter()->getId();
        $gradeable = $this->graded_gradeable->getGradeable();
        $course_path = $this->core->getConfig()->getCoursePath();
        $config = $gradeable->getAutogradingConfig();

        // Get the path to load files from (based on submission type)
        $dirs = $gradeable->isVcs() ? ['submissions', 'checkout'] : ['submissions'];

        foreach ($dirs as $dir) {
            $this->meta_files[$dir] = [];
            $this->files[$dir][0] = [];

            $path = FileUtils::joinPaths($course_path, $dir, $gradeable->getId(), $submitter_id, $this->version);

            // Now load all files in the directory, flattening the results
            $submitted_files = FileUtils::getAllFiles($path, [], true);
            foreach ($submitted_files as $file => $details) {
                $filename = basename($file);
                if (FileUtils::isSubmissionMetaFile($filename)) {
                    $this->meta_files[$dir][$file] = $details;
                }
                else {
                    $this->files[$dir][0][$file] = $details;
                }
            }
            // If there is only one part (no separation of upload files),
            //  be sure to set the "Part 1" files to the "all" files
            if ($config->getNumParts() === 1 && !$config->isNotebookGradeable()) {
                $this->files[$dir][1] = $this->files[$dir][0];
            }

            $part_names = $config->getPartNames();
            $notebook_model = null;
            if ($config->isNotebookGradeable()) {
                $notebook_model = $config->getUserSpecificNotebook($submitter_id);

                $part_names = range(1, $notebook_model->getNumParts());
            }

            // A second time, look through the folder, but now split up based on part number
            foreach ($part_names as $i => $name) {
                foreach ($submitted_files as $file => $details) {
                    $dir_name = "part{$i}/";
                    $index = $i;
                    if ($config->isNotebookGradeable() && isset($notebook_model->getFileSubmissions()[$i])) {
                        $dir_name = $notebook_model->getFileSubmissions()[$i]["directory"];
                        $index = $name;
                    }

                    if (substr($file, 0, strlen($dir_name)) === $dir_name) {
                        $this->files[$dir][$index][substr($file, strlen($dir_name))] = $details;
                    }
                }
            }
        }
    }
    public function dockerErrorFileExists(): bool {
        $course_path = $this->core->getConfig()->getCoursePath();
        $gradeable = $this->graded_gradeable->getGradeable();
        $submitter_id = $this->graded_gradeable->getSubmitter()->getId();
        $gradeable_id = $gradeable->getId();
        $gradeable_version = $this->graded_gradeable->getAutoGradedGradeable()->getActiveVersion();

        $filepath = FileUtils::joinPaths(
            $this->core->getConfig()->getCoursePath(),
            "results",
            $gradeable_id,
            $submitter_id,
            $gradeable_version,
            "logs",
            "docker_error.json"
        );

        return file_exists($filepath);
    }
    /**
     * @return array<mixed>|null An array with specific keys and values, or null if the file doesn't exist
     */
    public function getDockerErrorFileData(): array|null {
        $course_path = $this->core->getConfig()->getCoursePath();
        $gradeable = $this->graded_gradeable->getGradeable();
        $submitter_id = $this->graded_gradeable->getSubmitter()->getId();
        $gradeable_id = $gradeable->getId();
        $gradeable_version = $this->graded_gradeable->getAutoGradedGradeable()->getActiveVersion();

        $filepath = FileUtils::joinPaths(
            $this->core->getConfig()->getCoursePath(),
            "results",
            $gradeable_id,
            $submitter_id,
            $gradeable_version,
            "logs",
            "docker_error.json"
        );
        if (file_exists($filepath)) {
            $json_content = file_get_contents($filepath);

            return json_decode($json_content, true);
        }
        return null;
    }

    /**
     * Read and validate autograding_error.json from a version results directory.
     *
     * The autograder daemons write this file when grading ends without results.json
     * (worker crash, incompatible job removed from the queue, missing submission, ...).
     * It is validated at this boundary: only a payload with the supported
     * schema_version and a non-empty string `message` is trusted; missing/corrupt
     * files and unknown (future) schemas yield null so callers fall back to the
     * generic error UI.  Views must only ever render `message` (students) and, when
     * the user may grade, `detail`.
     *
     * @return array<mixed>|null
     */
    public static function readValidatedAutogradingError(string $results_path): ?array {
        $data = FileUtils::readJsonFile(
            FileUtils::joinPaths($results_path, 'autograding_error.json')
        );
        if (!is_array($data)) {
            return null;
        }
        if (!array_key_exists('schema_version', $data) || !is_int($data['schema_version'])) {
            return null;
        }
        if ($data['schema_version'] !== 1) {
            return null;
        }
        if (!array_key_exists('message', $data) || !is_string($data['message'])) {
            return null;
        }
        if (trim($data['message']) === '') {
            return null;
        }
        return $data;
    }

    /**
     * Load and cache this version's autograding failure report, if any.
     *
     * @return array<mixed>|null
     */
    private function loadAutogradingError(): ?array {
        if (!$this->autograding_error_loaded) {
            $results_path = FileUtils::joinPaths(
                $this->core->getConfig()->getCoursePath(),
                'results',
                $this->graded_gradeable->getGradeable()->getId(),
                $this->graded_gradeable->getSubmitter()->getId(),
                $this->version
            );
            $this->autograding_error = self::readValidatedAutogradingError($results_path);
            $this->autograding_error_loaded = true;
        }
        return $this->autograding_error;
    }

    /**
     * @return array<mixed>|null The validated autograding failure report for this
     *                           version, or null when grading produced none
     */
    public function getAutogradingError(): ?array {
        return $this->loadAutogradingError();
    }

    /**
     * @return string|null Student-safe failure reason (single line), or null.  Views
     *                     must HTML-escape this before rendering.
     */
    public function getAutogradingErrorMessage(): ?string {
        $error = $this->loadAutogradingError();
        $message = $error['message'] ?? null;
        return is_string($message) ? $message : null;
    }

    /**
     * @return string|null Grader-only failure detail (may name the exception raised
     *                     on the worker).  Only for users with grading access; null
     *                     when absent, blank, or not a string.
     */
    public function getAutogradingErrorDetail(): ?string {
        $error = $this->loadAutogradingError();
        if ($error === null || !isset($error['detail']) || !is_string($error['detail']) || trim($error['detail']) === '') {
            return null;
        }
        return $error['detail'];
    }

    /**
     * Loads information about processed submission files
     */
    private function loadProcessedSubmissionFiles(): void {
        $this->submissions_processed_files = [];
        $submitter_id = $this->graded_gradeable->getSubmitter()->getId();
        $gradeable = $this->graded_gradeable->getGradeable();
        $course_path = $this->core->getConfig()->getCoursePath();
        $config = $gradeable->getAutogradingConfig();

        $submissions_processed_path = FileUtils::joinPaths($course_path, 'submissions_processed', $gradeable->getId(), $submitter_id, $this->version);

        $submissions_processed_files = FileUtils::getAllFiles($submissions_processed_path, [], true);
        foreach ($submissions_processed_files as $file => $details) {
            $this->submissions_processed_files[$file] = $details;
        }
    }

    public function getTestcaseMessages() {
        $this->loadTestcases();

        $output = [];

        // If results were found then append message arrays to output array
        // where key is the testcase_label
        if (!is_null($this->graded_testcases)) {
            foreach ($this->graded_testcases as $graded_testcase) {
                $testcase_label = $graded_testcase->getTestcase()->getTestcaseLabel();

                // If a testcase_label exists then get the auto grading messages
                if ($testcase_label != "") {
                    // If this testcase_label doesn't already exist as a key in the output array, then create a
                    // child array for that testcase_label
                    if (!array_key_exists($testcase_label, $output)) {
                        $output[$testcase_label] = [];
                    }

                    $autochecks = $graded_testcase->getAutochecks();

                    foreach ($autochecks as $autocheck) {
                        foreach ($autocheck->getMessages() as $msg) {
                            array_push($output[$testcase_label], $msg); //autocheck->getMessages()[0]);
                        }
                    }
                }
            }
        }

        return $output;
    }

    /**
     * Loads AutoGradedTestcase instances for all testcases in this Gradeable from the disk
     */
    private function loadTestcases() {
        $submitter_id = $this->graded_gradeable->getSubmitter()->getId();
        $gradeable = $this->graded_gradeable->getGradeable();
        $course_path = $this->core->getConfig()->getCoursePath();
        $config = $gradeable->getAutogradingConfig();

        $results_path = FileUtils::joinPaths($course_path, 'results', $gradeable->getId(), $submitter_id, $this->version);
        $results_public_path = FileUtils::joinPaths($course_path, 'results_public', $gradeable->getId(), $submitter_id, $this->version);

        // Load files produced by autograding
        $result_files = FileUtils::getAllFiles($results_path, [], true);
        foreach ($result_files as $file => $details) {
            $this->results_files[$file] = $details;
        }

        $result_public_files = FileUtils::getAllFiles($results_public_path, [], true);
        foreach ($result_public_files as $file => $details) {
            $this->results_public_files[$file] = $details;
        }

        // Load file that contains numeric results
        $result_details = FileUtils::readJsonFile(FileUtils::joinPaths($results_path, 'results.json'));
        if ($result_details === false) {
            // Couldn't find the file, so grading hasn't happened yet...
            $this->graded_testcases = [];
            return;
        }

        $queue_file = FileUtils::readJsonFile(FileUtils::joinPaths($results_path, 'queue_file.json'));
        if ($queue_file !== false && array_key_exists('which_machine', $queue_file)) {
            $this->autograder_machine = $queue_file['which_machine'];
        }

        // Load the historical results (for early submission incentive)
        $history = FileUtils::readJsonFile(FileUtils::joinPaths($results_path, 'history.json'));
        if ($history !== false) {
            $this->history = array_map(function ($data) {
                return new AutoGradedVersionHistory($this->core, $data);
            }, $history);
        }


        // Load the testcase results (and calculate early incentive points)
        if (!is_null($config)) {
            foreach ($config->getPersonalizedTestcases($submitter_id) as $testcase) {
                if (!isset($result_details['testcases'][$testcase->getIndex()])) {
                    // TODO: Autograding results file was incomplete.  This is a big problem, but how should
                    // TODO:   we handle this error
                }
                if (
                    $result_details != null
                    && count($result_details['testcases']) > $testcase->getIndex()
                    && $result_details['testcases'][$testcase->getIndex()] != null
                ) {
                    $graded_testcase = new AutoGradedTestcase(
                        $this->core,
                        $testcase,
                        $results_path,
                        $results_public_path,
                        $result_details['testcases'][$testcase->getIndex()]
                    );
                    $this->graded_testcases[$testcase->getIndex()] = $graded_testcase;
                    if (in_array($testcase, $config->getEarlySubmissionTestCases())) {
                        $this->early_incentive_points += $graded_testcase->getPoints();
                    }
                }
            }
        }
    }

    /**
     * Gets All of the graded testcases for this version
     * @return AutoGradedTestcase[]
     */
    public function getTestcases() {
        if ($this->graded_testcases === null) {
            $this->loadTestcases();
        }
        return $this->graded_testcases;
    }

    /**
     * Gets the number of points earned that count towards early submission incentives
     * @return float
     */
    public function getEarlyIncentivePoints() {
        if ($this->graded_gradeable === null) {
            $this->loadTestcases();
        }
        return $this->early_incentive_points;
    }

    /**
     * Gets an array of file details (indexed by file name) for all submitted files
     * @return array
     */
    public function getFiles() {
        return $this->getPartFiles(0);
    }

    /**
     * Gets an array of file details (indexed by file name) for the given part
     * @param int $part The submission box the file was uploaded with (0 for all parts)
     * @return array
     */
    public function getPartFiles($part = 0) {
        if ($this->files === null) {
            $this->loadSubmissionFiles();
        }
        return [
            'submissions' => (array_key_exists($part, $this->files['submissions'])) ? $this->files['submissions'][$part] : [],
            'checkout' => ($this->graded_gradeable->getGradeable()->isVcs()) ? $this->files['checkout'][$part] : []
        ];
    }

    /**
     * Gets an array of file details (indexed by file name) for all meta files uploaded (i.e. Mac '._' files)
     * @return array
     */
    public function getMetaFiles() {
        if ($this->files === null) {
            $this->loadSubmissionFiles();
        }
        return ['submissions' => $this->meta_files['submissions'], 'checkout' => ($this->graded_gradeable->getGradeable()->isVcs()) ? $this->meta_files['checkout'] : []];
    }

    /**
     * Gets an array of file details (indexed by file name) for all processed submission files
     * @return array<string,string>[]
     */
    public function getProcessedFiles(): array {
        if ($this->submissions_processed_files === null) {
            $this->loadProcessedSubmissionFiles();
        }
        return $this->submissions_processed_files;
    }

    /**
     * Gets an array of file details (indexed by file name) for all autograded results files
     * @return array
     */
    public function getResultsFiles() {
        if ($this->results_files === null) {
            $this->loadTestcases();
        }
        return $this->results_files;
    }

    /**
     * Gets an array of file details (indexed by file name) for all autograded results public files
     * @return array
     */
    public function getResultsPublicFiles() {
        if ($this->results_public_files === null) {
            $this->loadTestcases();
        }
        return $this->results_public_files;
    }

    /**
     * Gets if this version is in the queue to be graded
     * @return bool
     */
    public function isQueued() {
        if ($this->queue_position === null) {
            $this->loadQueueStatus();
        }
        return $this->queue_position > GradingQueue::GRADING;
    }

    /**
     * Gets if this version is being graded
     * @return bool
     */
    public function isGrading() {
        if ($this->queue_position === null) {
            $this->loadQueueStatus();
        }
        return $this->queue_position === GradingQueue::GRADING;
    }

    /**
     * Gets the position of this version in the queue
     * @return int GradingQueue::GRADING if being graded, GradingQueue::NOT_QUEUED if not in queue,
     *              otherwise the queue count
     */
    public function getQueuePosition() {
        if ($this->queue_position === null) {
            return $this->loadQueueStatus();
        }
        return $this->queue_position;
    }

    /**
     * Gets the total number of non-hidden points the submitter earned for this version
     * @return int
     */
    public function getNonHiddenPoints() {
        return $this->non_hidden_non_extra_credit + $this->non_hidden_extra_credit;
    }

    /**
     * Gets the percent of the possible visible points the submitter earned
     * @param bool $clamp True to clamp the output to 1
     * @return float percentage (0 to 1), or NAN if no visible percent
     */
    public function getNonHiddenPercent($clamp = false) {
        $divisor = $this->graded_gradeable->getGradeable()->getAutogradingConfig()->getTotalNonHiddenNonExtraCredit();
        $dividend = $this->getNonHiddenNonExtraCredit() + $this->getNonHiddenExtraCredit();

        // Avoid divide-by-zero (== not a typo)
        if ($divisor == 0) {
            return NAN;
        }
        $result = floatval($dividend) / $divisor;

        if ($clamp === true && $result > 1.0) {
            return 1.0;
        }
        elseif ($result < 0) {
            return 0.0;
        }
        return $result;
    }

    /**
     * Gets the number of hidden points earned (including extra credit)
     * @return int
     */
    public function getHiddenPoints() {
        return $this->hidden_non_extra_credit + $this->hidden_extra_credit;
    }

    /**
     * Gets the total points earned (including extra credit and hidden)
     * @return int
     */
    public function getTotalPoints() {
        return $this->getNonHiddenPoints() + $this->getHiddenPoints();
    }

    /**
     * Gets the percent of all possible points the submitter earned
     * @param bool $clamp True to clamp the output to 1
     * @return float percentage (0 to 1), or NAN if no points possible
     */
    public function getTotalPercent($clamp = false) {
        $config = $this->graded_gradeable->getGradeable()->getAutogradingConfig();
        $divisor = $config->getTotalNonHiddenNonExtraCredit() + $config->getTotalHiddenNonExtraCredit();
        $dividend = $this->getNonHiddenNonExtraCredit() + $this->getNonHiddenExtraCredit() +
            $this->getHiddenNonExtraCredit() + $this->getHiddenExtraCredit();

        // avoid divide-by-zero
        if ((float) $divisor == (float) 0) {
            return NAN;
        }
        $result = floatval($dividend) / $divisor;

        if ($clamp === true && $result > 1.0) {
            return 1.0;
        }
        elseif ($result < 0) {
            return 0.0;
        }
        return $result;
    }

    /**
     * Gets the number of days late this version is
     * @return int result clamped to be >= 0
     */
    public function getDaysLate() {
        return $this->getGradedGradeable()->getGradeable()->hasDueDate() ? max(0, DateUtils::calculateDayDiff(
            $this->getGradedGradeable()->getGradeable()->getSubmissionDueDate(),
            $this->submission_time
        )) : 0;
    }

    /**
     * Gets the number of days early this version is
     * @return int result clamped to be >= 0
     */
    public function getDaysEarly() {
        return $this->getGradedGradeable()->getGradeable()->hasDueDate() ? max(0, -DateUtils::calculateDayDiff(
            $this->getGradedGradeable()->getGradeable()->getSubmissionDueDate(),
            $this->submission_time
        )) : 0;
    }

    /**
     * Gets all grade history for this version (empty array if none)
     * @return AutoGradedVersionHistory[]
     */
    public function getHistory() {
        if ($this->graded_testcases === null) {
            $this->loadTestcases();
        }
        return $this->history;
    }

    /**
     * Gets the most recent grade history for this version (or null of none)
     * @return AutoGradedVersionHistory|null
     */
    public function getLatestHistory() {
        $history = $this->getHistory();
        if (count($history) === 0) {
            return null;
        }
        return $history[count($history) - 1];
    }

    /**
     * Gets the number times this version has been graded (history.json)
     * @return int
     */
    public function getHistoryCount() {
        return count($this->getHistory());
    }

    /**
     * Gets if this version has any history data (history.json)
     * @return bool
     */
    public function anyHistory() {
        return $this->getHistoryCount() !== 0;
    }

    /**
     * Gets the graded gradeable this version data is associated with
     * @return GradedGradeable the graded gradeable this version data is associated with
     */
    public function getGradedGradeable() {
        return $this->graded_gradeable;
    }

    /* Overridden setters with validation */

    /**
     * Sets the version this graded version data is for
     * @param int|string $version
     */
    private function setVersionInternal($version) {
        if ((is_int($version) || ctype_digit($version)) && intval($version) >= 0) {
            $this->version = intval($version);
        }
        else {
            throw new \InvalidArgumentException('Version number must be a non-negative integer');
        }
    }

    const point_properties = [
        'non_hidden_non_extra_credit',
        'non_hidden_extra_credit',
        'hidden_non_extra_credit',
        'hidden_extra_credit'
    ];

    /**
     * Sets the point properties and asserts that they're numeric
     * @param array $points
     */
    private function setPointsInternal(array $points) {
        foreach (self::point_properties as $property) {
            if (is_numeric($points[$property])) {
                $this->$property = floatval($points[$property]);
            }
            else {
                throw new \InvalidArgumentException('Graded version point values must be numeric');
            }
        }
    }

    /**
     * Sets the date that the submitter submitted this version
     * @param string|\DateTime $submission_time The date or date string of when the submitter submitted this version
     * @throws \InvalidArgumentException if $submission_time is null or an invalid \DateTime string
     */
    private function setSubmissionTimeInternal($submission_time) {
        if ($submission_time !== null) {
            $this->submission_time = DateUtils::parseDateTime($submission_time, $this->core->getConfig()->getTimezone());
        }
        else {
            throw new \InvalidArgumentException('Graded version submission time must not be null');
        }
    }

    public function getMetrics_Sum(): array {
        $who = $this->getGradedGradeable()->getSubmitter()->getId();
        $gradeable = $this->graded_gradeable->getGradeable();
        $version = $this->version;

        $metrics = $this->core->getQueries()->getMetricSum($who, $gradeable->getId(), $version);
        if (isset($metrics[0]['total_elapsed_time']) && isset($metrics[0]['total_max_rss_size'])) {
            return [
                'runtime' => $metrics[0]['total_elapsed_time'],
                'memory' => $metrics[0]['total_max_rss_size']
            ];
        }
        return [
            'runtime' => null,
            'memory' => null
        ];
    }

    public function getSubmitterId(): string {
        return $this->getGradedGradeable()->getSubmitter()->getId();
    }

    /**
     * Sets whether or not autograding has been completed for this version
     * @param bool $complete Is autograding complete for this version
     */
    private function setAutogradingCompleteInternal($complete) {
        $this->autograding_complete = $complete === 'true' || $complete === true;
    }

    /* Intentionally Unimplemented accessor methods (all setters) */

    /** @internal */
    public function setVersion($version) {
        throw new \BadFunctionCallException('Cannot set version number of graded version');
    }

    /** @internal */
    public function setNonHiddenNonExtraCredit($points) {
        throw new \BadFunctionCallException('Cannot set point values of graded version');
    }

    /** @internal */
    public function setNonHiddenExtraCredit($points) {
        throw new \BadFunctionCallException('Cannot set point values of graded version');
    }

    /** @internal */
    public function setHiddenNonExtraCredit($points) {
        throw new \BadFunctionCallException('Cannot set point values of graded version');
    }

    /** @internal */
    public function setHiddenExtraCredit($points) {
        throw new \BadFunctionCallException('Cannot set point values of graded version');
    }

    /** @internal */
    public function setSubmissionTime($submission_time) {
        throw new \BadFunctionCallException('Cannot set submission time of graded version');
    }

    /** @internal */
    public function setAutogradingComplete($complete) {
        throw new \BadFunctionCallException('Cannot set completeness of graded version');
    }
}
