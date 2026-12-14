<?php

namespace app\controllers\admin;

use app\controllers\AbstractController;
use app\exceptions\FileReadException;
use app\libraries\FileUtils;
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
    // Only network transports are accepted for a course repository. "file://" and
    // bare local paths would let a course pull any repository readable by the
    // daemon, and "ext::" hands git a command to run.
    const ALLOWED_REPO_SCHEMES = ['https://', 'http://', 'ssh://', 'git://'];
    // scp-style shorthand, e.g. git@github.com:owner/repo.git
    const SCP_LIKE_REPO_PATTERN = '#^[A-Za-z0-9._-]+@[A-Za-z0-9._-]+:(?!/)[A-Za-z0-9._/~-]+$#';
    // "user:password@host" in the authority of a scheme URL, which git sends as
    // HTTP Basic credentials: only allowed where the transport encrypts them.
    const URL_CREDENTIALS_PATTERN = '#^[A-Za-z][A-Za-z0-9+.-]*://[^/@]*:[^/@]*@#';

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
            'course_repo_url'                => $this->core->getConfig()->getCourseRepoUrl(),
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
        $name = $_POST['name'];

        if (!isset($_POST['entry'])) {
            return JsonResponse::getFailResponse('Name of config entry not provided');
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
        elseif ($name == "course_home_url") {
            if (!filter_var($entry, FILTER_VALIDATE_URL) && !empty($entry)) {
                return JsonResponse::getFailResponse($entry . ' is not a valid URL');
            }
        }
        elseif ($name === 'course_repo_url') {
            if (preg_match('/\s/', $entry)) {
                return JsonResponse::getFailResponse('Repository URL cannot contain whitespace');
            }
            if ($entry !== '' && str_starts_with($entry, '-')) {
                return JsonResponse::getFailResponse('Repository URL cannot start with "-"');
            }
        }
        elseif ($name === 'course_repo_branch') {
            $entry = trim($entry);
            if ($entry === '') {
                $entry = 'main';
            }
            if (!preg_match('/^[A-Za-z0-9._\/-]+$/', $entry) || str_contains($entry, '..') || str_starts_with($entry, '/') || str_starts_with($entry, '-')) {
                return JsonResponse::getFailResponse('Invalid repository branch name');
            }
        }
        elseif ($name === 'course_repo_subdirectory') {
            $entry = trim($entry, " \t\n\r\0\x0B/");
            if ($entry === '.') {
                $entry = '';
            }
            if (str_contains($entry, '..')) {
                return JsonResponse::getFailResponse('Repository subdirectory cannot contain ".."');
            }
            if ($entry !== '' && !preg_match('/^[A-Za-z0-9._\/-]+$/', $entry)) {
                return JsonResponse::getFailResponse('Invalid repository subdirectory');
            }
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
        $optional_course_detail_names = ['course_repo_url', 'course_repo_branch', 'course_repo_subdirectory'];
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
            return JsonResponse::getSuccessResponse(['queue_status' => 'queued']);
        }

        $save_response = $this->savePostedCourseRepositorySettings();
        if ($save_response !== null) {
            return $save_response;
        }

        $repo_url = trim($this->core->getConfig()->getCourseRepoUrl());
        if ($repo_url === '') {
            return JsonResponse::getFailResponse('Set a Course Repository URL before pulling');
        }
        if (str_starts_with($repo_url, '-')) {
            return JsonResponse::getFailResponse('Repository URL cannot start with "-"');
        }
        if (!self::isAllowedRepositoryUrl($repo_url)) {
            return JsonResponse::getFailResponse('Repository URL must start with https://, http://, ssh:// or git://, or use the git@host:path form');
        }

        $job_data = [
            'job' => 'SyncCourseRepo',
            'semester' => $this->core->getConfig()->getTerm(),
            'course' => $this->core->getConfig()->getCourse(),
            'triggered_by' => $this->core->getUser()->getId(),
        ];

        if (!FileUtils::writeJsonFile($queue_file, $job_data)) {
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

    private function savePostedCourseRepositorySettings(): ?JsonResponse {
        $repo_fields = [
            'course_repo_url',
            'course_repo_branch',
            'course_repo_subdirectory',
        ];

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
            $normalized = $this->normalizeCourseRepositorySetting($field, $_POST[$field]);
            if (array_key_exists('message', $normalized)) {
                return JsonResponse::getFailResponse($normalized['message']);
            }
            $course_details[$field] = $normalized['value'];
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

    private static function isAllowedRepositoryUrl(string $url): bool {
        $lowered = strtolower($url);
        if (preg_match(self::URL_CREDENTIALS_PATTERN, $url) === 1 && !str_starts_with($lowered, 'https://')) {
            return false;
        }
        foreach (self::ALLOWED_REPO_SCHEMES as $scheme) {
            if (str_starts_with($lowered, $scheme)) {
                return true;
            }
        }
        return preg_match(self::SCP_LIKE_REPO_PATTERN, $url) === 1;
    }

    private function normalizeCourseRepositorySetting(string $name, string $entry): array {
        if ($name === 'course_repo_url') {
            if (preg_match('/\s/', $entry)) {
                return ['message' => 'Repository URL cannot contain whitespace'];
            }
            if ($entry !== '' && str_starts_with($entry, '-')) {
                return ['message' => 'Repository URL cannot start with "-"'];
            }
            if ($entry !== '' && !self::isAllowedRepositoryUrl($entry)) {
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
