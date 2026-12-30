<?php

namespace app\models\gradeable;

use app\entities\calendar\CalendarItem;
use app\libraries\Core;
use app\models\Button;
use app\models\User;
use app\views\NavigationView;

class GradeableUtils {
    const VCS_TYPE_NONE = -1;
    const VCS_TYPE_SUBMITTY_HOSTED = 0;
    const VCS_TYPE_SUBMITTY_HOSTED_URL = 1;
    const VCS_TYPE_PUBLIC_GITHUB = 2;
    const VCS_TYPE_PRIVATE_GITHUB = 3;
    const VCS_TYPE_SELF_HOSTED = 4;

    /**
     * Get the gradeables of a specified course that the user is allowed to view.
     *
     * @param User $user the user to filter gradeables by, with the group they have in this course
     * @return array<string, array<string, Gradeable>|array<string, GradedGradeable>|array<string, Button>>
     * @throws \Exception
     */
    public static function getGradeablesFromCourse(Core $core, User $user, string $semester, string $title, array &$calendar_messages, bool $global = true): array {
        /** @var array<string, Gradeable> $gradeables */
        $gradeables = [];
        /** @var Gradeable[] $visible_gradeables */
        $visible_gradeables = [];
        /** @var array<string, GradedGradeable> $graded_gradeables */
        $graded_gradeables = [];
        /** @var array<string, Button> $submit_btns */
        $submit_btns = [];

        if ($global) {
            // Load the database and configuration of a course
            $core->loadCourseConfig($semester, $title);
            $core->loadCourseDatabase();
        }

        $calendar_messages[$title] = $core->getCourseEntityManager()->getRepository(CalendarItem::class)->findAll();

        // Load all Gradeable objects of the current course that the user can view
        foreach ($core->getQueries()->getGradeableConfigs(null) as $gradeable) {
            /** @var Gradeable $gradeable */
            if (!$gradeable->canView($user)) {
                continue;
            }
            // The course page also hides its future and beta sections from students, even if canView allows the gradeable
            if (!$user->accessGrading() && in_array(GradeableList::getGradeableSection($core, $gradeable), [GradeableList::FUTURE, GradeableList::BETA], true)) {
                continue;
            }
            $gradeables[serialize([$semester, $title, $gradeable->getId()])] = $gradeable;
            $visible_gradeables[] = $gradeable;
        }

        // Load all GradedGradable objects of the current course
        foreach ($core->getQueries()->getGradedGradeables($visible_gradeables, $core->getUser()->getId()) as $gg) {
            /** @var GradedGradeable $gg */
            $graded_gradeables[serialize([$semester, $title, $gg->getGradeableId()])] = $gg;
        }

        // Create submit buttons for all gradeables
        foreach ($gradeables as $key => $gradeable) {
            $can_submit_everyone = $core->getAccess()->canI('gradeable.submit.everyone', ['gradeable' => $gradeable]);
            $graded_gradeable = array_key_exists($key, $graded_gradeables) ? $graded_gradeables[$key] : null;
            $section = GradeableList::getGradeableSection($core, $gradeable);
            if ($section === -1) {
                $submit_btns[$key] = null;
            }
            else {
                $submit_btns[$key] = NavigationView::getSubmitButton($core, $gradeable, $graded_gradeable, $section, $can_submit_everyone);
            }
        }

        if ($global) {
            // Disconnect from the course database
            $core->getCourseDB()->disconnect();
        }

        return ["gradeables" => $gradeables, "graded_gradeables" => $graded_gradeables, "submit_btns" => $submit_btns];
    }

    /**
     * A static factory method to create an array that contains information for all
     * gradeables in all courses of a single user.
     * The method loads from the database of all courses and get all gradeables information.
     * Only load once unless the user refreshes the page.
     * NOTE: Calendar Messages is passed by reference in order to be changed in "getGradeablesFromCourse"
     *
     * @return array<string, array<string, Gradeable>|array<string, GradedGradeable>|array<string, Button>>
     * @throws \Exception if a Gradeable failed to load from the database
     */
    public static function getAllGradeableListFromUserId(Core $core, User $user, array $courses, array &$calendar_messages): array {
        $gradeables = [];
        $graded_gradeables = [];
        $submit_btns = [];

        // Load the gradeable information for each course
        foreach ($courses as $course) {
            // The user is loaded outside of any course here, so use the group they have in this one
            $course_user = clone $user;
            $course_user->setGroup($course->getUserGroup());
            $gradeables_of_course = self::getGradeablesFromCourse($core, $course_user, $course->getTerm(), $course->getTitle(), $calendar_messages);
            $gradeables = array_merge($gradeables, $gradeables_of_course["gradeables"]);
            $graded_gradeables = array_merge($graded_gradeables, $gradeables_of_course["graded_gradeables"]);
            $submit_btns = array_merge($submit_btns, $gradeables_of_course["submit_btns"]);
        }

        $core->getConfig()->setCourseLoaded(false);
        return ["gradeables" => $gradeables, "graded_gradeables" => $graded_gradeables, "submit_btns" => $submit_btns];
    }

    /**
     * This function assumes that you are calling it where Core has a defined course
     *
     * @return \app\models\Button[][]|Gradeable[][]|GradedGradeable[][]|array[]
     */
    public static function getGradeablesFromUserAndCourse(Core $core, array &$calendar_messages): array {
        $gradeables_of_course = self::getGradeablesFromCourse(
            $core,
            $core->getUser(),
            $core->getConfig()->getTerm(),
            $core->getConfig()->getCourse(),
            $calendar_messages,
            false
        );

        $gradeables = $gradeables_of_course["gradeables"];
        $graded_gradeables = $gradeables_of_course["graded_gradeables"];
        $submit_btns = $gradeables_of_course["submit_btns"];

        return ["gradeables" => $gradeables,
            "graded_gradeables" => $graded_gradeables,
            "submit_btns" => $submit_btns];
    }

    /**
     * Work out how far each peer grader has gotten with their assigned students.
     * A student is "complete" when every peer component is graded, "started" when some are, and "none"
     * when none are. A grader is "complete" when all their students are complete, "none" when none are
     * started, and "started" otherwise. Graders with no assigned students are left out.
     *
     * @param array<string, string[]> $peer_grader_pairs grader id => assigned student ids
     * @param array<string, array<string, int>> $graded_counts grader id => student id => peer components graded
     * @return array<string, array{grader: string, students: array<string, string>}>
     */
    public static function getPeerGradingStatus(array $peer_grader_pairs, array $graded_counts, int $peer_component_count): array {
        $status = [];
        foreach ($peer_grader_pairs as $grader_id => $student_ids) {
            if ($student_ids === []) {
                continue;
            }
            $student_status = [];
            foreach ($student_ids as $student_id) {
                $graded = $graded_counts[$grader_id][$student_id] ?? 0;
                if ($graded === 0) {
                    $student_status[$student_id] = 'none';
                }
                elseif ($graded >= $peer_component_count) {
                    $student_status[$student_id] = 'complete';
                }
                else {
                    $student_status[$student_id] = 'started';
                }
            }
            $distinct = array_values(array_unique($student_status));
            $status[$grader_id] = [
                'grader' => count($distinct) === 1 && $distinct[0] !== 'started' ? $distinct[0] : 'started',
                'students' => $student_status,
            ];
        }
        return $status;
    }
}
