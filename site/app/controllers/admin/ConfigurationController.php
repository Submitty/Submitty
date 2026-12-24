<?php

namespace app\controllers\admin;

use app\controllers\AbstractController;
use app\exceptions\FileReadException;
use app\libraries\FileUtils;
use app\libraries\Utils;
use app\libraries\response\JsonResponse;
use app\libraries\routers\AccessControl;
use app\libraries\response\MultiResponse;
use app\libraries\response\WebResponse;
use app\models\Course;
use app\models\RainbowCustomizationJSON;
use app\views\admin\ConfigurationView;
use Symfony\Component\Routing\Annotation\Route;

/**
 * Class ConfigurationController
 * @package app\controllers\admin
 */
#[AccessControl(role: "INSTRUCTOR")]
class ConfigurationController extends AbstractController {
    const NO_SELF_REGISTER = 0; // Self registration disabled
    const REQUEST_SELF_REGISTER = 1; // Self registration allowed, users request and instructors can approve
    const ALL_SELF_REGISTER = 2; // Self registration allowed, and all users who register are automatically added

    /**
     * The course.json settings the repository sync reads. Kept in one place so
     * that saving and the queued-pull check cannot drift apart.
     *
     * @var list<string>
     */
    private const COURSE_REPOSITORY_FIELDS = [
        'course_repo_url',
        'course_repo_branch',
        'course_repo_subdirectory',
    ];

    /**
     * @return MultiResponse
     */
    #[Route("/api/courses/{_semester}/{_course}/config", methods: ["GET"])]
    #[Route("/courses/{_semester}/{_course}/config", methods: ["GET"])]
    public function viewConfiguration(): MultiResponse {
        $term = $this->core->getConfig()->getTerm();
        $course = $this->core->getConfig()->getCourse();
        $course_info = $this->core->getQueries()->getCourseConfigFields($term, $course);

        $fields = [
            'course_name'                    => $this->core->getConfig()->getCourseName(),
            'course_home_url'                => $this->core->getConfig()->getCourseHomeUrl(),
            'default_hw_late_days'           => $this->core->getConfig()->getDefaultHwLateDays(),
            'default_student_late_days'      => $this->core->getConfig()->getDefaultStudentLateDays(),
            'zero_rubric_grades'             => $this->core->getConfig()->shouldZeroRubricGrades(),
            'upload_message'                 => $this->core->getConfig()->getUploadMessage(),
            'display_rainbow_grades_summary' => $this->core->getConfig()->displayRainbowGradesSummary(),
            'display_custom_message'         => $this->core->getConfig()->displayCustomMessage(),
            'course_email'                   => $this->core->getConfig()->getCourseEmail(),
            'vcs_base_url'                   => $this->core->getConfig()->getVcsBaseUrl(),
            'vcs_type'                       => $this->core->getConfig()->getVcsType(),
            'forum_enabled'                  => $this->core->getConfig()->isForumEnabled(),
            'forum_create_thread_message'    => $this->core->getConfig()->getForumCreateThreadMessage(),
            'grade_inquiry_message'          => $this->core->getConfig()->getGradeInquiryMessage(),
            'private_repository'             => $this->core->getConfig()->getPrivateRepository(),
            'course_repo_url'                => Utils::maskCourseRepositoryUrlCredentials($this->core->getConfig()->getCourseRepoUrl()),
            'course_repo_branch'             => $this->core->getConfig()->getCourseRepoBranch(),
            'course_repo_subdirectory'       => $this->core->getConfig()->getCourseRepoSubdirectory(),
            'room_seating_gradeable_id'      => $this->core->getConfig()->getRoomSeatingGradeableId(),
            'seating_only_for_instructor'    => $this->core->getConfig()->isSeatingOnlyForInstructor(),
            'self_registration_type'         => (int) ($course_info['self_registration_type'] ?? self::NO_SELF_REGISTER),
            'registration_sections'          => $this->core->getQueries()->getRegistrationSections(),
            'default_section'                => $course_info['default_section_id'] ?? null,
            'auto_rainbow_grades'            => $this->core->getConfig()->getAutoRainbowGrades(),
            'queue_enabled'                  => $this->core->getConfig()->isQueueEnabled(),
            'queue_message'                  => $this->core->getConfig()->getQueueMessage(),
            'seek_message_enabled'           => $this->core->getConfig()->isSeekMessageEnabled(),
            'seek_message_instructions'      => $this->core->getConfig()->getSeekMessageInstructions(),
            'queue_announcement_message'     => $this->core->getConfig()->getQueueAnnouncementMessage(),
            'polls_enabled'                  => $this->core->getConfig()->isPollsEnabled(),
            'submission_clustering_enabled'  => $this->core->getConfig()->isSubmissionClusteringEnabled(),
            'chat_enabled'                   => $this->core->getConfig()->isChatEnabled(),
            'course_status'                  => $course_info['status'] ?? null,
            'unarchivable'                   => (bool) ($course_info['unarchivable'] ?? false),
        ];
        $seating_options = $this->getGradeableSeatingOptions();
        $admin_in_course = false;
        if ($this->core->getConfig()->isSubmittyAdminUserVerified()) {
            $admin_in_course =  $this->core->getQueries()->checkIsInstructorInCourse(
                $this->core->getConfig()->getVerifiedSubmittyAdminUser(),
                $this->core->getConfig()->getCourse(),
                $this->core->getConfig()->getTerm()
            );
        }

        return new MultiResponse(
            JsonResponse::getSuccessResponse([
                'config' => $fields,
                'gradeable_seating_options' => $seating_options,
                'email_enabled' => $this->core->getConfig()->isEmailEnabled(),
                'submitty_admin_user' => [
                    'user_id' => $this->core->getConfig()->getVerifiedSubmittyAdminUser(),
                    'verified' => $this->core->getConfig()->isSubmittyAdminUserVerified(),
                    'in_course' => $admin_in_course,
                ]
            ]),
            new WebResponse(
                ConfigurationView::class,
                'viewConfig',
                $fields,
                $seating_options,
                $this->core->getConfig()->isEmailEnabled(),
                [
                    'user_id' => $this->core->getConfig()->getVerifiedSubmittyAdminUser(),
                    'verified' => $this->core->getConfig()->isSubmittyAdminUserVerified(),
                    'in_course' => $admin_in_course,
                ],
                $this->core->getCsrfToken(),
                $this->doesRainbowCustomizationExist()
            )
        );
    }

    /**
     * @return JsonResponse
     */
    #[Route("/api/courses/{_semester}/{_course}/config", methods: ["POST"])]
    #[Route("/courses/{_semester}/{_course}/config", methods: ["POST"])]
    public function updateConfiguration(): JsonResponse {
        if (!isset($_POST['name'])) {
            return JsonResponse::getFailResponse('Name of config value not provided');
        }
        if (!is_string($_POST['name'])) {
            return JsonResponse::getFailResponse('Name of config value must be a string');
        }
        $name = $_POST['name'];

        if (!isset($_POST['entry'])) {
            return JsonResponse::getFailResponse('Name of config entry not provided');
        }
        // An array-valued entry would reach trim() and raise a TypeError rather
        // than returning a validation failure.
        if (!is_string($_POST['entry'])) {
            return JsonResponse::getFailResponse('Config entry must be a string');
        }
        $entry = $_POST['entry'];

        if ($name === "room_seating_gradeable_id") {
            $gradeable_seating_options = $this->getGradeableSeatingOptions();
            $gradeable_ids = [];
            foreach ($gradeable_seating_options as $option) {
                $gradeable_ids[] = $option['g_id'];
            }
            if (!in_array($entry, $gradeable_ids)) {
                return JsonResponse::getFailResponse('Invalid gradeable chosen for seating');
            }
        }
        elseif (in_array($name, ['default_hw_late_days', 'default_student_late_days'])) {
            if (!ctype_digit($entry)) {
                return JsonResponse::getFailResponse('Must enter a number for this field');
            }
            if ($entry > 10000) {
                return JsonResponse::getFailResponse('Value must be less than or equal to 10000');
            }
            $entry = intval($entry);
        }
        elseif (
            in_array(
                $name,
                [
                    'zero_rubric_grades',
                    'display_rainbow_grades_summary',
                    'display_custom_message',
                    'forum_enabled',
                    'seating_only_for_instructor',
                    'queue_enabled',
                    'seek_message_enabled',
                    'polls_enabled',
                    'submission_clustering_enabled',
                    'chat_enabled'
                ]
            )
        ) {
            $entry = $entry === "true";
        }
        elseif ($name === "course_home_url") {
            if (!filter_var($entry, FILTER_VALIDATE_URL) && !empty($entry)) {
                return JsonResponse::getFailResponse($entry . ' is not a valid URL');
            }
        }
        elseif (in_array($name, self::COURSE_REPOSITORY_FIELDS, true)) {
            // Autosaving a repository field must apply exactly the rules Pull
            // enforces, or the site stores a value the daemon then refuses.
            $normalized = $this->normalizeCourseRepositorySetting($name, $entry);
            if (array_key_exists('message', $normalized)) {
                return JsonResponse::getFailResponse($normalized['message']);
            }
            $entry = $normalized['value'];
        }
        elseif ($name === 'auto_rainbow_grades') {
            $entry = $entry === "true";
        }

        if ($name === 'all_self_registration') {
            $this->core->getQueries()->setSelfRegistrationType($this->core->getConfig()->getTerm(), $this->core->getConfig()->getCourse(), $entry === 'true' ?  ConfigurationController::ALL_SELF_REGISTER : ConfigurationController::NO_SELF_REGISTER);
            $this->core->getQueries()->setDefaultRegistrationSection($this->core->getConfig()->getTerm(), $this->core->getConfig()->getCourse(), $_POST['default_section']);
            $name = 'self_registration_type';
            $entry = $entry === 'true' ? ConfigurationController::ALL_SELF_REGISTER : ConfigurationController::NO_SELF_REGISTER;
        }

        if ($name === 'default_section_id') {
            $this->core->getQueries()->setDefaultRegistrationSection($this->core->getConfig()->getTerm(), $this->core->getConfig()->getCourse(), $entry);
        }

        $config_json = $this->core->getConfig()->getCourseJson();
        $optional_course_detail_names = self::COURSE_REPOSITORY_FIELDS;
        if (
            !isset($config_json['course_details'][$name])
            && !in_array($name, $optional_course_detail_names, true)
            && !str_contains($name, 'self_registration')
            && $name !== 'default_section_id'
            && $name !== 'submission_clustering_enabled'
        ) {
            return JsonResponse::getFailResponse('Not a valid config name');
        }
        $config_json['course_details'][$name] = $entry;

        if (!$this->core->getConfig()->saveCourseJson(['course_details' => $config_json['course_details']])) {
            return JsonResponse::getFailResponse('Could not save config file');
        }

        // All late day cache now invalid
        if ($name === 'default_student_late_days') {
            $this->core->getQueries()->flushAllLateDayCache();
        }

        return JsonResponse::getSuccessResponse(null);
    }

    #[Route("/api/courses/{_semester}/{_course}/config/course_repository/pull", methods: ["POST"])]
    #[Route("/courses/{_semester}/{_course}/config/course_repository/pull", methods: ["POST"])]
    public function pullCourseRepository(): JsonResponse {
        $queue_dir = FileUtils::joinPaths($this->core->getConfig()->getSubmittyPath(), 'daemon_job_queue');
        $job_filename = "sync_course_repo__{$this->core->getConfig()->getTerm()}__{$this->core->getConfig()->getCourse()}.json";
        $queue_file = FileUtils::joinPaths($queue_dir, $job_filename);
        $processing_file = FileUtils::joinPaths($queue_dir, "PROCESSING_{$job_filename}");

        // Claim the slot before persisting anything: a rejected pull must leave
        // the course configuration exactly as it found it.
        if (is_file($processing_file)) {
            return JsonResponse::getFailResponse('A repository pull is already in progress');
        }
        if (is_file($queue_file)) {
            // The queued job reads the settings from config.json when the daemon
            // picks it up, so saving different ones now would change a queued
            // job's input behind the caller's back.
            $conflict = $this->rejectPostedCourseRepositoryChange();
            if ($conflict !== null) {
                return $conflict;
            }
            return JsonResponse::getSuccessResponse(['queue_status' => 'queued']);
        }

        // Validate before persisting: saving first and rejecting afterwards let a
        // posted empty URL overwrite the configured one. Check the type before
        // casting, so a posted course_repo_url[] cannot print a conversion
        // notice ahead of the JSON body in debug mode.
        $posted_repo_url = $this->core->getConfig()->getCourseRepoUrl();
        if (array_key_exists('course_repo_url', $_POST)) {
            if (!is_string($_POST['course_repo_url'])) {
                return JsonResponse::getFailResponse('Repository URL must be a string');
            }
            $posted_repo_url = $_POST['course_repo_url'];
        }
        $prospective = $this->normalizeCourseRepositorySetting('course_repo_url', $posted_repo_url);
        if (array_key_exists('message', $prospective)) {
            return JsonResponse::getFailResponse($prospective['message']);
        }
        $repo_url = trim($prospective['value']);
        if ($repo_url === '') {
            return JsonResponse::getFailResponse('Set a Course Repository URL before pulling');
        }
        if (str_starts_with($repo_url, '-')) {
            return JsonResponse::getFailResponse('Repository URL cannot start with "-"');
        }
        if (!Utils::isAllowedCourseRepositoryUrl($repo_url)) {
            return JsonResponse::getFailResponse('Repository URL must start with https://, http://, ssh:// or git://, or use the git@host:path form');
        }

        // The daemon reads config.json when it picks the job up, so the posted
        // settings must be on disk first. Keep what they were: if the queue
        // write then fails there is no job to read them.
        $settings_snapshot = $this->courseRepositorySettingsSnapshot();
        $save_response = $this->savePostedCourseRepositorySettings($settings_written);
        if ($save_response !== null) {
            return $save_response;
        }

        $job_data = [
            'job' => 'SyncCourseRepo',
            'semester' => $this->core->getConfig()->getTerm(),
            'course' => $this->core->getConfig()->getCourse(),
            'triggered_by' => $this->core->getUser()->getId(),
        ];

        if (!$this->publishDaemonJob($queue_file, $job_data)) {
            if (!$this->restoreCourseRepositorySettings($settings_snapshot, $settings_written)) {
                return JsonResponse::getFailResponse(
                    'Unable to queue course repository pull, and the posted repository settings could not be put back'
                );
            }
            return JsonResponse::getFailResponse('Unable to queue course repository pull');
        }

        return JsonResponse::getSuccessResponse(['queue_status' => 'queued']);
    }

    #[Route("/api/courses/{_semester}/{_course}/config/course_repository/status", methods: ["GET"])]
    #[Route("/courses/{_semester}/{_course}/config/course_repository/status", methods: ["GET"])]
    public function courseRepositoryStatus(): JsonResponse {
        $queue_dir = FileUtils::joinPaths($this->core->getConfig()->getSubmittyPath(), 'daemon_job_queue');
        $job_filename = "sync_course_repo__{$this->core->getConfig()->getTerm()}__{$this->core->getConfig()->getCourse()}.json";
        $queue_file = FileUtils::joinPaths($queue_dir, $job_filename);
        $processing_file = FileUtils::joinPaths($queue_dir, "PROCESSING_{$job_filename}");
        $status_file = FileUtils::joinPaths($this->core->getConfig()->getCoursePath(), 'config', 'course_repo_sync_status.json');

        $queue_status = 'idle';
        if (is_file($processing_file)) {
            $queue_status = 'processing';
        }
        elseif (is_file($queue_file)) {
            $queue_status = 'queued';
        }

        $last_sync = null;
        if (is_file($status_file) && is_readable($status_file)) {
            $last_sync = json_decode(file_get_contents($status_file), true);
            if (!is_array($last_sync)) {
                $last_sync = null;
            }
        }

        return JsonResponse::getSuccessResponse([
            'queue_status' => $queue_status,
            'last_sync' => $last_sync,
        ]);
    }

    /**
     * Write a daemon job so that a worker only ever sees it complete.
     *
     * writeJsonFile() creates the final name and then fills it, and the job
     * handler dispatches on creation, so a worker could read a half-written
     * file and delete it. The handler ignores a ".tmp" name and picks the job
     * up when it is renamed into place, which is what the daemon's own
     * producers already do.
     *
     * The staging name is unique per call. The checks above do not lock the
     * course, so two requests can reach this point together; on one shared
     * staging path each would overwrite the other's half-written file and
     * rename it into place.
     *
     * @param array<string, mixed> $job_data
     */
    private function publishDaemonJob(string $queue_file, array $job_data): bool {
        $staging_file = $queue_file . '.' . uniqid('', true) . '.tmp';
        // Nothing consumes a staging file, so one left by a failed publish would
        // only accumulate. writeJsonFile() creates nothing when the encode fails.
        if (!FileUtils::writeJsonFile($staging_file, $job_data) || !rename($staging_file, $queue_file)) {
            if (file_exists($staging_file)) {
                unlink($staging_file);
            }
            return false;
        }
        return true;
    }

    /**
     * Refuse a request that posts repository settings the queued job will not
     * use. Returns null when the request would change nothing, so an unchanged
     * or absent setting still reports the queued status.
     */
    private function rejectPostedCourseRepositoryChange(): ?JsonResponse {
        $stored = [
            'course_repo_url' => $this->core->getConfig()->getCourseRepoUrl(),
            'course_repo_branch' => $this->core->getConfig()->getCourseRepoBranch(),
            'course_repo_subdirectory' => $this->core->getConfig()->getCourseRepoSubdirectory(),
        ];
        foreach (self::COURSE_REPOSITORY_FIELDS as $field) {
            if (!array_key_exists($field, $_POST)) {
                continue;
            }
            // Report an unusable value the same way the ordinary path does,
            // rather than calling it a conflict.
            if (!is_string($_POST[$field])) {
                return JsonResponse::getFailResponse("{$field} must be a string");
            }
            $normalized = $this->normalizeCourseRepositorySetting($field, $_POST[$field]);
            if (array_key_exists('message', $normalized)) {
                return JsonResponse::getFailResponse($normalized['message']);
            }
            if ($normalized['value'] !== $stored[$field]) {
                return JsonResponse::getFailResponse(
                    "A repository pull is already queued; {$field} was not applied"
                );
            }
        }
        return null;
    }

    /**
     * The stored repository settings, so a failed publish can put them back.
     * A field the course does not set is recorded as null, which is how
     * Config::setConfigValues() already reads a missing key.
     *
     * @return array<string, mixed>
     */
    private function courseRepositorySettingsSnapshot(): array {
        $config_json = $this->core->getConfig()->getCourseJson();
        $course_details = $config_json['course_details'] ?? [];
        $snapshot = [];
        foreach (self::COURSE_REPOSITORY_FIELDS as $field) {
            $snapshot[$field] = is_array($course_details) && array_key_exists($field, $course_details)
                ? $course_details[$field]
                : null;
        }
        return $snapshot;
    }

    /**
     * Put the repository settings back as the snapshot found them. Reads
     * config.json again rather than trusting this request's copy, and writes
     * that document back with only the repository fields changed, so a setting
     * another request saved meanwhile is carried through instead of reverted.
     * A repository field someone else has changed since is left as they left
     * it. Writes nothing when there is nothing to put back.
     *
     * @param array<string, mixed> $snapshot the values found before the save
     * @param array<string, mixed> $written the values this request stored
     * @return bool false when the stored settings still differ from the snapshot
     */
    private function restoreCourseRepositorySettings(array $snapshot, array $written): bool {
        $config_path = $this->core->getConfig()->getCourseJsonPath();
        $config_json = FileUtils::readJsonFile($config_path);
        if (!is_array($config_json) || !is_array($config_json['course_details'] ?? null)) {
            return false;
        }
        $course_details = $config_json['course_details'];

        $changed = false;
        foreach ($snapshot as $field => $value) {
            $present = array_key_exists($field, $course_details);
            $current = $present ? $course_details[$field] : null;
            // Another request has saved this field since; that value is newer
            // than the one being rolled back, so leave it alone.
            if ($current !== ($written[$field] ?? null)) {
                continue;
            }
            if ($value === null) {
                if ($present) {
                    unset($course_details[$field]);
                    $changed = true;
                }
                continue;
            }
            if (!$present || $course_details[$field] !== $value) {
                $course_details[$field] = $value;
                $changed = true;
            }
        }
        if (!$changed) {
            return true;
        }

        $config_json['course_details'] = $course_details;
        if (!FileUtils::writeJsonFile($config_path, $config_json)) {
            return false;
        }
        $this->core->getConfig()->loadCourseJson(
            $this->core->getConfig()->getTerm(),
            $this->core->getConfig()->getCourse(),
            $config_path
        );
        return true;
    }

    /**
     * @param array<string, mixed>|null $written set to the repository values
     *     this request stored, which a rollback compares against the file
     * @param-out array<string, mixed> $written
     */
    private function savePostedCourseRepositorySettings(?array &$written = null): ?JsonResponse {
        $repo_fields = self::COURSE_REPOSITORY_FIELDS;
        $written = $this->courseRepositorySettingsSnapshot();

        $has_repo_field = false;
        foreach ($repo_fields as $field) {
            if (array_key_exists($field, $_POST)) {
                $has_repo_field = true;
                break;
            }
        }
        if (!$has_repo_field) {
            return null;
        }

        $config_json = $this->core->getConfig()->getCourseJson();
        $course_details = $config_json['course_details'] ?? [];
        if (!is_array($course_details)) {
            return JsonResponse::getFailResponse('Could not save config file');
        }

        foreach ($repo_fields as $field) {
            if (!array_key_exists($field, $_POST)) {
                continue;
            }
            if (!is_string($_POST[$field])) {
                return JsonResponse::getFailResponse("{$field} must be a string");
            }
            $normalized = $this->normalizeCourseRepositorySetting($field, $_POST[$field]);
            if (array_key_exists('message', $normalized)) {
                return JsonResponse::getFailResponse($normalized['message']);
            }
            $course_details[$field] = $normalized['value'];
        }

        foreach ($repo_fields as $field) {
            $written[$field] = $course_details[$field] ?? null;
        }
        if (!$this->core->getConfig()->saveCourseJson(['course_details' => $course_details])) {
            return JsonResponse::getFailResponse('Could not save config file');
        }
        $this->core->getConfig()->loadCourseJson(
            $this->core->getConfig()->getTerm(),
            $this->core->getConfig()->getCourse(),
            $this->core->getConfig()->getCourseJsonPath()
        );

        return null;
    }

    /**
     * Apply the repository-field rules the Pull job also enforces.
     *
     * Exactly one key is ever set: 'value' carries the normalized entry to
     * store, 'message' the reason it was rejected.
     *
     * @return array{value?: string, message?: string}
     */
    private function normalizeCourseRepositorySetting(string $name, string $entry): array {
        // json_encode() returns false on invalid UTF-8, which would leave the
        // daemon with an empty job file while the request reported success.
        if (!mb_check_encoding($entry, 'UTF-8')) {
            return ['message' => "{$name} must be valid UTF-8"];
        }
        if ($name === 'course_repo_url') {
            // The settings page renders the stored URL with its password masked,
            // so saving without touching the field posts the mask back.
            $stored_repo_url = $this->core->getConfig()->getCourseRepoUrl();
            if ($entry === Utils::maskCourseRepositoryUrlCredentials($stored_repo_url) && $entry !== $stored_repo_url) {
                return ['value' => $stored_repo_url];
            }
            if (preg_match('/\s/', $entry)) {
                return ['message' => 'Repository URL cannot contain whitespace'];
            }
            if ($entry !== '' && str_starts_with($entry, '-')) {
                return ['message' => 'Repository URL cannot start with "-"'];
            }
            // Say why a credentialed URL was refused; the generic scheme message
            // sends instructors looking for a typo in a URL whose scheme is fine.
            if ($entry !== '' && preg_match(Utils::URL_CREDENTIALS_PATTERN, $entry) === 1 && !str_starts_with(strtolower($entry), 'https://')) {
                return ['message' => 'A repository URL that embeds a username and password may only use https://'];
            }
            if ($entry !== '' && !Utils::isAllowedCourseRepositoryUrl($entry)) {
                return ['message' => 'Repository URL must start with https://, http://, ssh:// or git://, or use the git@host:path form'];
            }
            return ['value' => $entry];
        }

        if ($name === 'course_repo_branch') {
            $entry = trim($entry);
            if ($entry === '') {
                $entry = 'main';
            }
            if (!preg_match('/^[A-Za-z0-9._\/-]+$/', $entry) || str_contains($entry, '..') || str_starts_with($entry, '/') || str_starts_with($entry, '-')) {
                return ['message' => 'Invalid repository branch name'];
            }
            return ['value' => $entry];
        }

        if ($name === 'course_repo_subdirectory') {
            $entry = trim($entry, " \t\n\r\0\x0B/");
            if ($entry === '.') {
                $entry = '';
            }
            if (str_contains($entry, '..')) {
                return ['message' => 'Repository subdirectory cannot contain ".."'];
            }
            if ($entry !== '' && !preg_match('/^[A-Za-z0-9._\/-]+$/', $entry)) {
                return ['message' => 'Invalid repository subdirectory'];
            }
            return ['value' => $entry];
        }

        return ['message' => 'Not a valid config name'];
    }

    /**
     * Archive a course
     * @return JsonResponse
     */
    #[Route("/courses/{_semester}/{_course}/config/archive", methods: ["POST"])]
    #[Route("/api/courses/{_semester}/{_course}/config/archive", methods: ["POST"])]
    public function archiveCourse(): JsonResponse {
        $term = $this->core->getConfig()->getTerm();
        $course = $this->core->getConfig()->getCourse();

        // Only instructors can archive their own course
        if (!$this->core->getUser()->accessFaculty()) {
            return JsonResponse::getFailResponse('Only instructors can archive a course');
        }

        $this->core->getQueries()->setCourseStatus($term, $course, Course::ARCHIVED_STATUS);

        return JsonResponse::getSuccessResponse([
            'message' => 'Course archived successfully'
        ]);
    }

    /**
     * Unarchive a course
     * @return JsonResponse
     */
    #[Route("/courses/{_semester}/{_course}/config/unarchive", methods: ["POST"])]
    #[Route("/api/courses/{_semester}/{_course}/config/unarchive", methods: ["POST"])]
    public function unarchiveCourse(): JsonResponse {
        $term = $this->core->getConfig()->getTerm();
        $course = $this->core->getConfig()->getCourse();

        // Only instructors can unarchive their own course
        if (!$this->core->getUser()->accessFaculty()) {
            return JsonResponse::getFailResponse('Only instructors can unarchive a course');
        }

        // Check if course is marked as unarchivable
        if ($this->core->getQueries()->isCourseUnarchivable($term, $course)) {
            return JsonResponse::getFailResponse('This course is marked as unarchivable by a system administrator');
        }

        $this->core->getQueries()->setCourseStatus($term, $course, Course::ACTIVE_STATUS);

        return JsonResponse::getSuccessResponse([
            'message' => 'Course unarchived successfully'
        ]);
    }

    private function getGradeableSeatingOptions(): array {
        $gradeable_seating_options = $this->core->getQueries()->getAllGradeablesIdsAndTitles();

        $seating_dir = FileUtils::joinPaths($this->core->getConfig()->getCoursePath(), 'reports', 'seating');

        $gradeable_seating_options = array_filter($gradeable_seating_options, function ($seating_option) use ($seating_dir) {
            return is_dir(FileUtils::joinPaths($seating_dir, $seating_option['g_id']));
        });

        return array_merge([['g_id' => '', 'g_title' => '--None--']], $gradeable_seating_options);
    }

    private function doesRainbowCustomizationExist(): bool {
        $customization_json = new RainbowCustomizationJSON($this->core);
        if (!$customization_json->doesManualCustomizationExist()) { // Check if manual_customization.json exists
            try {
                $customization_json->loadFromJsonFile(); // Check if any customization.json exists
            }
            catch (FileReadException $e) { // loadFromJsonFile() throws FileReadException if file is missing or empty
                return false;
            }
        }
        return true;
    }
}
