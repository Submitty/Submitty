<?php

namespace app\controllers;

use app\libraries\FileUtils;
use app\libraries\response\RedirectResponse;
use app\models\Course;
use app\models\User;
use app\libraries\Core;
use app\entities\Term;
use app\libraries\response\MultiResponse;
use app\libraries\response\WebResponse;
use app\libraries\response\JsonResponse;
use app\models\Notification;
use Symfony\Component\Routing\Annotation\Route;
use app\controllers\SelfRejoinController;

/**
 * Class HomePageController
 *
 * Controller to deal with the submitty home page. Once the user has been authenticated, but before they have
 * selected which course they want to access, they are forwarded to the home page.
 */
class HomePageController extends AbstractController {
    /** @var array<Course> */
    private array $courses = [];

    /**
     * HomePageController constructor.
     *
     * @param Core $core Core Submitty application object
     */
    public function __construct(Core $core) {
        parent::__construct($core);
        $user = $this->core->getUser();
        if ($user !== null) {
            $this->courses = $this->core->getQueries()->getCourseForUserId($user->getId());
        }
    }

    /**
     * @param string|null $user_id
     * @param bool|string $as_instructor
     * @return MultiResponse
     */
    #[Route("/api/courses", methods: ["GET"])]
    #[Route("/home/courses", methods: ["GET"])]
    public function getCourses($user_id = null, $as_instructor = false) {
        if ($as_instructor === 'true') {
            $as_instructor = true;
        }

        $user = $this->core->getUser();
        if (is_null($user_id) || $user->getAccessLevel() !== User::LEVEL_SUPERUSER) {
            $user_id = $user->getId();
        }

        $unarchived_courses = $this->courses;
        $archived_courses = $this->core->getQueries()->getCourseForUserId($user_id, true);
        $dropped_courses = $this->core->getQueries()->getCourseForUserId($user_id, false, true);
        $self_registration_courses = $this->core->getQueries()->getSelfRegistrationCourses($user_id);
        if ($as_instructor) {
            $archived_courses = array_filter($archived_courses, function (Course $course) use ($user_id) {
                return $this->core->getQueries()->checkIsInstructorInCourse($user_id, $course->getTitle(), $course->getTerm());
            });

            $unarchived_courses = array_filter($unarchived_courses, function (Course $course) use ($user_id) {
                return $this->core->getQueries()->checkIsInstructorInCourse($user_id, $course->getTitle(), $course->getTerm());
            });
        }

        $self_rejoin_tester = new SelfRejoinController($this->core);
        $dropped_courses = array_filter(
            $dropped_courses,
            function (Course $course) use ($self_rejoin_tester, $user_id) {
                return $self_rejoin_tester->canRejoinCourse($user_id, $course->getTitle(), $course->getTerm());
            }
        );

        $callback = function (Course $course) {
            return $course->getCourseInfo();
        };

        return MultiResponse::JsonOnlyResponse(
            JsonResponse::getSuccessResponse([
                "unarchived_courses" => array_map($callback, $unarchived_courses),
                "archived_courses" => array_map($callback, $archived_courses),
                "dropped_courses" => array_map($callback, $dropped_courses),
                "self_registration_courses" => array_map($callback, $self_registration_courses)
            ])
        );
    }

    /**
     * @param null $user_id
     * @return MultiResponse
     */
    #[Route("/home/groups")]
    public function getGroups($user_id = null): MultiResponse {
        $user = $this->core->getUser();
        if (is_null($user) || !$user->accessFaculty()) {
            return new MultiResponse(
                JsonResponse::getFailResponse("You don't have access to this endpoint."),
                new WebResponse("Error", "errorPage", "You don't have access to this page.")
            );
        }

        if (is_null($user_id) || $user->getAccessLevel() !== User::LEVEL_SUPERUSER) {
            $user_id = $user->getId();
        }

        $groups = $this->core->getQueries()->getUserGroups($user_id);

        return new MultiResponse(
            JsonResponse::getSuccessResponse($groups)
        );
    }

    #[Route("/home/go_to_course_notifications", methods: ["POST"])]
    public function goToCourseNotifications(): void {
        $courses = $this->courses;
        $course_title = $_POST['course'];
        foreach ($courses as $course) {
            if ($course->getTitle() === $course_title) {
                $term = $course->getTerm();
                $this->core->loadCourseConfig($term, $course_title);
                $this->core->loadCourseDatabase();
                $url = $this->core->buildCourseUrl(['notifications']);
                $this->core->redirect($url);
                return;
            }
        }
        $this->core->addErrorMessage("Course not found.");
        $this->core->redirect($this->core->buildUrl(['home']));
    }

    #[Route("/home/mark_seen", methods: ["POST"])]
    public function markNotificationAsSeen(): void {
        $courses = $this->courses;
        $user_id = $this->core->getUser()->getId();
        $original_config = clone $this->core->getConfig();
        $course_title = $_POST['course'];
        $notification_id = $_POST['notification_id'];
        foreach ($courses as $course) {
            if ($course->getTitle() === $course_title) {
                $term = $course->getTerm();
                $this->core->loadCourseConfig($term, $course_title);
                $this->core->loadCourseDatabase();
                $this->core->getQueries()->markNotificationAsSeen($user_id, $notification_id);
                break;
            }
        }
        $this->core->setConfig($original_config);
    }

    /**
     * Returns recent all recent notifications for a user,
     * and the total count of their unseen notifications.
     * @param int $unseen_count
     * @return array<Notification>
     */
    private function getHomeNotificationData(int &$unseen_count = 0): array {
        $user_id = $this->core->getUser()->getId();
        $courses = $this->courses;
        $results = [];
        $original_config = clone $this->core->getConfig();

        foreach ($courses as $course) {
            $term = $course->getTerm();
            $course_name = $course->getTitle();
            $this->core->loadCourseConfig($term, $course_name);
            $this->core->loadCourseDatabase();
            $course_db = $this->core->getCourseDB();
            $course_display_name = $course->getDisplayName();
            $results = array_merge($results, $this->core->getQueries()->getRecentUserNotifications($user_id, $term, $course_name, $course_db, $course_display_name));
            $unseen_count += (int) $this->core->getQueries()->getUnreadNotificationsCount($user_id, null);
        }

        usort($results, fn($a, $b) => $a->getElapsedTime() <=> $b->getElapsedTime());

        $this->core->setConfig($original_config);
        $this->core->loadCourseDatabase();
        $unseen_count = $unseen_count;
        return $results;
    }

    /**
     * Returns the counts of unseen notifications in each of the user's courses
     * @return JsonResponse
     */
    #[Route("/home/get_unseen_counts", methods: ["GET"])]
    public function getUnseenNotificationCounts(): JsonResponse {
        $user_id = $this->core->getUser()->getId();
        $courses = $this->courses;
        $results = [];
        $original_config = clone $this->core->getConfig();

        foreach ($courses as $course) {
            $term = $course->getTerm();
            $title = $course->getTitle();
            $this->core->loadCourseConfig($term, $title);
            $this->core->loadCourseDatabase();
            $count = $this->core->getQueries()->getUnreadNotificationsCount($user_id, null);
            $results[] = [
                "term" => $term,
                "title" => $title,
                "name" => $course->getDisplayName(),
                "count" => $count,
            ];
        }

        $this->core->setConfig($original_config);
        $this->core->loadCourseDatabase();

        return JsonResponse::getSuccessResponse($results);
    }

    /**
     * Mark notifications from 1 or multiple courses as seen
     * @return JsonResponse
     */
    #[Route("/home/mark_all_seen", methods: ["POST"])]
    public function markSeen(): JsonResponse {
        $user_id = $this->core->getUser()->getId();
        $courses = $_POST['courses'] ?? [];

        if (!is_array($courses)) {
            $courses = [];
        }
        $original_config = clone $this->core->getConfig();

        foreach ($courses as $course) {
            $term   = $course["term"];
            $course = $course["course"];
            $this->core->loadCourseConfig($term, $course);
            $this->core->loadCourseDatabase();
            $this->core->getQueries()->markNotificationAsSeen($user_id, -1);
        }

        $this->core->setConfig($original_config);
        $this->core->loadCourseDatabase();

        return JsonResponse::getSuccessResponse("Marked seen");
    }

    /**
     * Display the HomePageView to the student.
     *
     * @return MultiResponse
     */
    #[Route("/home")]
    public function showHomepage() {
        $courses = $this->getCourses()->json_response->json;
        $unseen_count = 0;
        $notifications = $this->getHomeNotificationData($unseen_count);
        return new MultiResponse(
            null,
            new WebResponse(
                ['HomePage'],
                'showHomePage',
                $this->core->getUser(),
                $courses["data"]["unarchived_courses"],
                $courses["data"]["dropped_courses"],
                $courses["data"]["archived_courses"],
                $courses["data"]["self_registration_courses"],
                $notifications,
                $unseen_count
            )
        );
    }

    #[Route("/home/courses/new", methods: ["POST"])]
    #[Route("/api/courses", methods: ["POST"])]
    public function createCourse() {
        $user = $this->core->getUser();
        if (is_null($user) || !$user->accessFaculty()) {
            return new MultiResponse(
                JsonResponse::getFailResponse("You don't have access to this endpoint."),
                new WebResponse("Error", "errorPage", "You don't have access to this page.")
            );
        }

        $add_error_message = function (string $message): void {
            if ($this->core->getOutput()->getRender()) {
                $this->core->addErrorMessage($message);
            }
        };

        if (
            !isset($_POST['course_semester'])
            || !isset($_POST['course_title'])
            || !isset($_POST['head_instructor'])
            || !isset($_POST['group_name'])
            || $_POST['group_name'] === ""
        ) {
            $error = "Semester, course title, head instructor, or group name not set.";
            $add_error_message($error);
            return new MultiResponse(
                JsonResponse::getFailResponse($error),
                null,
                new RedirectResponse($this->core->buildUrl(['home', 'courses', 'new']))
            );
        }

        $course_title = trim($_POST['course_title']);
        // course title can only contain lowercase letters, digits, and the underscore character
        // also check for "" (if only whitespace is input, it all gets trimmed)
        if (preg_match('/[^a-z0-9_]/', $course_title) || $course_title === "") {
            $error = "The course code must contain only lowercase letters (a-z), digits (0-9), and the underscore character.";
            $add_error_message($error);
            return new MultiResponse(
                JsonResponse::getFailResponse($error),
                null,
                new RedirectResponse($this->core->buildUrl(['home', 'courses', 'new']))
            );
        }
        $course_title = strtolower($course_title);

        $semester = trim($_POST['course_semester']);
        // the term is part of the course's paths and database name, so it has the same rule as the course code
        if (preg_match('/[^a-z0-9_]/', $semester) || $semester === "") {
            $error = "The term must contain only lowercase letters (a-z), digits (0-9), and the underscore character.";
            $add_error_message($error);
            return new MultiResponse(
                JsonResponse::getFailResponse($error),
                null,
                new RedirectResponse($this->core->buildUrl(['home', 'courses', 'new']))
            );
        }

        $head_instructor = $_POST['head_instructor'];

        if ($user->getAccessLevel() === User::LEVEL_FACULTY && $head_instructor !== $user->getId()) {
            $error = "You can only create course for yourself.";
            $add_error_message($error);
            return new MultiResponse(
                JsonResponse::getFailResponse($error),
                null,
                new RedirectResponse($this->core->buildUrl(['home', 'courses', 'new']))
            );
        }

        if (empty($this->core->getQueries()->getSubmittyUser($head_instructor))) {
            $error = "Head instructor doesn't exist.";
            $add_error_message($error);
            return new MultiResponse(
                JsonResponse::getFailResponse($error),
                null,
                new RedirectResponse($this->core->buildUrl(['home', 'courses', 'new']))
            );
        }

        if ($this->core->getQueries()->courseExists($_POST['course_semester'], $_POST['course_title'])) {
            $error = "Course with that semester/title already exists.";
            $add_error_message($error);
            return new MultiResponse(
                JsonResponse::getFailResponse($error),
                null,
                new RedirectResponse($this->core->buildUrl(['home', 'courses', 'new']))
            );
        }

        $group_name = $_POST['group_name'];

        try {
            $group_check = $this->core->curlRequest(
                $this->core->getConfig()->getCgiUrl() . "group_check.cgi" . "?" . http_build_query(
                    [
                        'head_instructor' => $head_instructor,
                        'group_name' => $group_name
                    ]
                )
            );

            if (empty($group_check) || empty($group_name)) {
                $error = "Invalid group name.";
                $add_error_message($error);
                return new MultiResponse(
                    JsonResponse::getFailResponse($error),
                    null,
                    new RedirectResponse($this->core->buildUrl(['home', 'courses', 'new']))
                );
            }

            if (json_decode($group_check, true)['status'] === 'fail') {
                $error = "The instructor is not in the correct Linux group.\n Please contact sysadmin for more information.";
                $add_error_message($error);
                return new MultiResponse(
                    JsonResponse::getFailResponse($error),
                    null,
                    new RedirectResponse($this->core->buildUrl(['home', 'courses', 'new']))
                );
            }

            if (json_decode($group_check, true)['status'] === 'error') {
                $error = "The Linux group does not have the correct members for submitty use";
                $add_error_message($error);
                return new MultiResponse(
                    JsonResponse::getFailResponse($error),
                    null,
                    new RedirectResponse($this->core->buildUrl(['home', 'courses', 'new']))
                );
            }
        }
        catch (\Exception $e) {
            $error = "Server error.";
            $add_error_message($error);
            return new MultiResponse(
                JsonResponse::getErrorResponse($error),
                null,
                new RedirectResponse($this->core->buildUrl(['home']))
            );
        }

        $json = [
            "job" => 'CreateCourse',
            'semester' => $semester,
            'course' => $course_title,
            'head_instructor' => $head_instructor,
            'group_name' => $group_name
        ];

        $json = json_encode($json, JSON_PRETTY_PRINT);
        $daemon_job_queue_path = FileUtils::joinPaths(
            $this->core->getConfig()->getSubmittyDataPath(),
            'daemon_job_queue'
        );
        $job_path = FileUtils::joinPaths(
            $daemon_job_queue_path,
            'create_' . $semester . '_' . $course_title . '.json'
        );
        if (file_put_contents($job_path, $json, LOCK_EX) === false) {
            $error = "Failed to queue course creation. Please contact your system administrator.";
            $add_error_message($error);
            return new MultiResponse(
                JsonResponse::getErrorResponse($error),
                null,
                new RedirectResponse($this->core->buildUrl(['home', 'courses', 'new']))
            );
        }

        if ($this->core->getOutput()->getRender()) {
            $this->core->addSuccessMessage("Course creation started.");
        }
        return new MultiResponse(
            JsonResponse::getSuccessResponse(null),
            null,
            new RedirectResponse($this->core->buildUrl(['home']))
        );
    }

    #[Route("/api/courses/status", methods: ["GET"])]
    public function getCourseCreationStatus(): JsonResponse {
        $user = $this->core->getUser();
        if (is_null($user) || !$user->accessFaculty()) {
            return JsonResponse::getFailResponse("You don't have access to this endpoint.");
        }

        $parameters = [
            'course_semester' => $_GET['course_semester'] ?? '',
            'course_title' => $_GET['course_title'] ?? '',
            'head_instructor' => $_GET['head_instructor'] ?? '',
            'group_name' => $_GET['group_name'] ?? ''
        ];
        foreach ($parameters as $value) {
            if (!is_string($value)) {
                return JsonResponse::getFailResponse("Invalid course creation status request.");
            }
        }
        $semester = trim($parameters['course_semester']);
        $course = strtolower(trim($parameters['course_title']));
        $head_instructor = trim($parameters['head_instructor']);
        $group_name = trim($parameters['group_name']);
        if (
            !preg_match('/^[a-z0-9_]+$/', $semester)
            || !preg_match('/^[a-z0-9_]+$/', $course)
            || $head_instructor === ''
            || $group_name === ''
            || $head_instructor === '.'
            || $head_instructor === '..'
            || $group_name === '.'
            || $group_name === '..'
            || basename($head_instructor) !== $head_instructor
            || basename($group_name) !== $group_name
            || str_contains($head_instructor, '\\')
            || str_contains($group_name, '\\')
        ) {
            return JsonResponse::getFailResponse("Invalid course creation status request.");
        }

        if ($user->getAccessLevel() === User::LEVEL_FACULTY && $head_instructor !== $user->getId()) {
            return JsonResponse::getFailResponse("You don't have access to this course creation request.");
        }

        $data_path = $this->core->getConfig()->getSubmittyDataPath();
        $job_name = 'create_' . $semester . '_' . $course . '.json';
        $queue_path = FileUtils::joinPaths($data_path, 'daemon_job_queue');
        if (
            is_file(FileUtils::joinPaths($queue_path, $job_name))
            || is_file(FileUtils::joinPaths($queue_path, 'PROCESSING_' . $job_name))
        ) {
            return JsonResponse::getSuccessResponse(['status' => 'pending']);
        }

        $log_path = FileUtils::joinPaths(
            $data_path,
            'logs',
            'course_creation',
            $semester . '_' . $course . '_' . $head_instructor . '_' . $group_name . '.txt'
        );
        if (!is_file($log_path)) {
            return JsonResponse::getErrorResponse(
                "Course creation status is unavailable. Please contact your system administrator."
            );
        }

        $log_size = filesize($log_path);
        $log_offset = $log_size === false ? 0 : max(0, $log_size - 65536);
        $log = file_get_contents($log_path, false, null, $log_offset, 65536);
        if ($log === false || !preg_match('/COURSE_CREATION_STATUS=(success|failed)\s*$/', $log, $matches)) {
            return JsonResponse::getErrorResponse(
                "Course creation finished without a status. Please contact your system administrator."
            );
        }

        if ($matches[1] === 'success') {
            return JsonResponse::getSuccessResponse(['status' => 'complete']);
        }

        $log = preg_replace('/^COURSE_CREATION_STATUS=failed\s*$/m', '', $log);
        if ($log_offset > 0) {
            $log = "Earlier log output omitted.\n" . $log;
        }
        return JsonResponse::getSuccessResponse([
            'status' => 'failed',
            'log' => trim($log)
        ]);
    }

    #[Route("/home/courses/new", methods: ["GET"])]
    public function createCoursePage() {
        $user = $this->core->getUser();
        if (is_null($user) || !$user->accessFaculty()) {
            return new MultiResponse(
                JsonResponse::getFailResponse("You don't have access to this endpoint."),
                new WebResponse("Error", "errorPage", "You don't have access to this page.")
            );
        }

        if ($user->getAccessLevel() === User::LEVEL_SUPERUSER) {
            $faculty = $this->core->getQueries()->getAllFaculty();
        }

        $terms = $this->core->getSubmittyEntityManager()
            ->getRepository(Term::class)
            ->findBy([], ['name' => 'DESC']);

        return new MultiResponse(
            null,
            new WebResponse(
                ['HomePage'],
                'showCourseCreationPage',
                $faculty ?? null,
                $this->core->getUser()->getId(),
                $terms,
                $this->core->getUser()->getAccessLevel() === User::LEVEL_SUPERUSER,
                $this->core->getCsrfToken(),
                $this->core->getQueries()->getAllCoursesForUserId($this->core->getUser()->getId())
            )
        );
    }

    /**
     * @return MultiResponse
     */
    #[Route("/home/group/users")]
    public function getGroupUsers($group_name = null): MultiResponse {
        if (!$this->core->getUser()->accessFaculty()) {
            return new MultiResponse(
                JsonResponse::getFailResponse("You don't have access to this endpoint."),
                new WebResponse("Error", "errorPage", "You don't have access to this page.")
            );
        }

        $group_file = fopen("/etc/group", "r");
        $group_content = fread($group_file, filesize("/etc/group"));
        fclose($group_file);

        $groups = explode("\n", $group_content);
        foreach ($groups as $group) {
            if (str_starts_with($group, $group_name)) {
                $categories = explode(":", $group);
                $members = array_pop($categories);
                return new MultiResponse(
                    JsonResponse::getSuccessResponse($members)
                );
            }
        }

        return new MultiResponse(
            JsonResponse::getErrorResponse("Group not found")
        );
    }

    /**
     * @return MultiResponse|WebResponse
     */
    #[Route("/update", methods: ["GET"])]
    public function systemUpdatePage() {
        $user = $this->core->getUser();
        if (is_null($user) || $user->getAccessLevel() !== User::LEVEL_SUPERUSER) {
            return new MultiResponse(
                JsonResponse::getFailResponse("You don't have access to this endpoint."),
                new WebResponse("Error", "errorPage", "You don't have access to this page.")
            );
        }

        $this->core->getOutput()->addInternalJs('system-update.js');
        $this->core->getOutput()->addInternalCss('system-update.css');
        return new WebResponse(
            'HomePage',
            'showSystemUpdatePage',
            $this->core->getCsrfToken()
        );
    }
}
