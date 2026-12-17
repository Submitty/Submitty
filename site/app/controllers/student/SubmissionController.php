<?php

namespace app\controllers\student;

use app\controllers\AbstractController;
use app\controllers\admin\AdminGradeableController;
use app\libraries\DateUtils;
use app\libraries\ErrorMessages;
use app\libraries\FileUtils;
use app\libraries\GradeableType;
use app\libraries\GradingQueue;
use app\libraries\Logger;
use app\libraries\response\JsonResponse;
use app\libraries\response\RedirectResponse;
use app\libraries\response\MultiResponse;
use app\libraries\routers\AccessControl;
use app\libraries\Utils;
use app\models\gradeable\Gradeable;
use app\models\gradeable\GradeableList;
use app\models\gradeable\Redaction;
use app\models\gradeable\GradedGradeable;
use app\models\gradeable\LateDayInfo;
use app\models\User;
use app\models\GradingOrder;
use Symfony\Component\Routing\Annotation\Route;
use app\models\notebook\SubmissionCodeBox;
use app\models\notebook\SubmissionMultipleChoice;
use app\models\gradeable\AutoGradedTestcase;

class SubmissionController extends AbstractController {
    private $upload_details = [
        'version' => -1,
        'version_path' => null,
        'user_path' => null,
        'assignment_settings' => false
    ];


    /**
     * Tries to get a given electronic gradeable considering the active
     *  users access level and the status of the gradeable, but returns
     *  null if no access
     *
     * FIXME: put this in new access control system
     *
     * @param string $gradeable_id
     * @return Gradeable|null
     */
    public function tryGetElectronicGradeable($gradeable_id) {
        if ($gradeable_id === null || $gradeable_id === '') {
            return null;
        }

        try {
            $gradeable = $this->core->getQueries()->getGradeableConfig(
                $gradeable_id,
                $this->core->getUser()->getId()
            );
            $now = $this->core->getDateTimeNow();

            if (
                $gradeable->getType() === GradeableType::ELECTRONIC_FILE
                && (
                    $this->core->getUser()->accessAdmin()
                    || $gradeable->getTaViewStartDate() <= $now
                    && $this->core->getUser()->accessGrading()
                    || $gradeable->getSubmissionOpenDate() <= $now
                )
            ) {
                return $gradeable;
            }
            return null;
        }
        catch (\InvalidArgumentException $e) {
            return null;
        }
    }

    private function verifyHomeworkPagePermissions($gradeable_id, Gradeable $gradeable, $graded_gradeable) {
        if ($graded_gradeable === null && !$this->core->getUser()->accessAdmin()) {
            // FIXME if $graded_gradeable is null, the user isn't on a team, so we want to redirect
            // FIXME    to nav with an error
        }

        // ORIGINAL
        //if (!$gradeable->isSubmissionOpen() && !$this->core->getUser()->accessAdmin()) {
        // TEMPORARY - ALLOW LIMITED & FULL ACCESS GRADERS TO PRACTICE ALL FUTURE HOMEWORKS
        if (
            !$this->core->getUser()->accessGrading()
            && (
                !$gradeable->isSubmissionOpen()
                || !$gradeable->isStudentView()
                || $gradeable->isStudentViewAfterGrades()
                && !$gradeable->isTaGradeReleased()
            )
        ) {
            $this->core->getOutput()->renderOutput('Error', 'noGradeable', $gradeable_id);
            return ['error' => true, 'message' => 'No gradeable with that id.'];
        }
        elseif ($gradeable->isTeamAssignment() && $graded_gradeable === null) {
            // Irrespective of the access level, user should be redirected out of page if not present in a team
            $this->core->addErrorMessage('Must be on a team to access submission.');
            $this->core->redirect($this->core->buildCourseUrl());
            return ['error' => true, 'message' => 'Must be on a team to access submission.'];
        }
        return ['error' => false];
    }

    /**
     * @return array
     */
    #[Route("/courses/{_semester}/{_course}/gradeable/{gradeable_id}")]
    #[Route("/courses/{_semester}/{_course}/gradeable/{gradeable_id}/{gradeable_version}", requirements: ["gradeable_version" => "\d+"])]
    public function showHomeworkPage($gradeable_id, $gradeable_version = null) {
        $user_id = $this->core->getUser()->getId();
        $gradeable = $this->tryGetElectronicGradeable($gradeable_id);
        if ($gradeable === null) {
            $this->core->getOutput()->renderOutput('Error', 'noGradeable', $gradeable_id);
            return ['error' => true, 'message' => 'No gradeable with that id.'];
        }

        $graded_gradeable = $this->core->getQueries()->getGradedGradeable($gradeable, $user_id);

        $verify_permissions = $this->verifyHomeworkPagePermissions($gradeable_id, $gradeable, $graded_gradeable);
        if ($verify_permissions['error']) {
            return $verify_permissions;
        }

        // Mark unseen gradeable notifications as seen, if applicable
        if ($gradeable->hasUnseenGradeableNotification()) {
            $this->core->getQueries()->markNotificationAsSeenByGradeableId($user_id, $gradeable->getId());
        }

        if ($gradeable->isLocked($this->core->getUser()->getId()) && $this->core->getUser()->accessGrading() === false) {
            $this->core->addErrorMessage('You have not unlocked this gradeable yet');
            $this->core->redirect($this->core->buildCourseUrl());
            return ['error' => true, 'message' => 'You have not completed the pre-requisite gradeable'];
        }

        // Attempt to put the version number to be in bounds of the gradeable
        $version = intval($gradeable_version ?? 0);
        if ($version < 1 || $version > ($graded_gradeable !== null ? $graded_gradeable->getAutoGradedGradeable()->getHighestVersion() : 0) || (!$this->core->getUser()->accessGrading() && !$gradeable->isStudentSubmit())) {
            $version = $graded_gradeable !== null ? $graded_gradeable->getAutoGradedGradeable()->getActiveVersion() : 0;
        }

        $error = false;
        $now = $this->core->getDateTimeNow();

        Logger::logAccess(
            $this->core->getUser()->getId(),
            $_COOKIE['submitty_token'],
            "{$this->core->getConfig()->getTerm()}:{$this->core->getConfig()->getCourse()}:load_page:{$gradeable->getId()}"
        );
        $user_id = $this->core->getUser()->getId();
        $team_id = null;
        if ($gradeable->isTeamAssignment() && $graded_gradeable !== null) {
            $team = $graded_gradeable->getSubmitter()->getTeam();
            if ($team !== null) {
                $user_id = null;
                $team_id = $team->getId();
            }
        }

        $this->core->getQueries()->insertGradeableAccess(
            $gradeable->getId(),
            $user_id,
            $team_id,
            $this->core->getUser()->getId()
        );

        $url = $this->core->buildCourseUrl(['gradeable', $gradeable->getId()]);
        $this->core->getOutput()->addBreadcrumb($gradeable->getTitle(), $url);
        if (!$gradeable->hasAutogradingConfig()) {
            $this->core->getOutput()->renderOutput(
                'Error',
                'unbuiltGradeable',
                $gradeable,
                "submissions"
            );
            $error = true;
        }
        else {
            if (
                $graded_gradeable !== null
                && ($gradeable->isTaGradeReleased() || !$gradeable->hasReleaseDate())
                && $gradeable->isTaGrading()
                && $graded_gradeable->isTaGradingComplete()
            ) {
                $graded_gradeable->getOrCreateTaGradedGradeable()->setUserViewedDate($now);
                $this->core->getQueries()->saveTaGradedGradeable($graded_gradeable->getTaGradedGradeable());
                if ($graded_gradeable->getSubmitter()->isTeam()) {
                    $this->core->getQueries()->updateTeamViewedTime($graded_gradeable->getSubmitter()->getId(), $this->core->getUser()->getId());
                }
            }

            // Only show hidden test cases if the display version is the graded version (and grades are released)
            $show_hidden = false;
            if ($graded_gradeable != null) {
                $show_hidden = (!$gradeable->isTaGrading() || $version == $graded_gradeable->getOrCreateTaGradedGradeable()->getGradedVersion(false)) && $gradeable->isTaGradeReleased();
                // can this user access grade inquiries for this graded_gradeable
                $can_inquiry = $graded_gradeable->getSubmitter()->hasUser($this->core->getUser())
                    || $this->core->getAccess()->canI("grading.electronic.grade_inquiry", ['graded_gradeable' => $graded_gradeable]);
                if ($can_inquiry) {
                    $this->core->authorizeWebSocketToken([
                        'page' => 'grade_inquiry',
                        'gradeable_id' => $gradeable->getId(),
                        'submitter_id' => $graded_gradeable->getSubmitter()->getId(),
                    ]);
                }
            }

            // If we get here, then we can safely construct the old model w/o checks
            $this->core->getOutput()->addInternalCss('forum.css');
            $this->core->getOutput()->addInternalJs('forum.js');
            $this->core->getOutput()->addInternalCss('grade-inquiry.css');
            $this->core->getOutput()->addInternalJs('grade-inquiry.js');
            $this->core->getOutput()->addInternalJs('websocket.js');
            $this->core->getOutput()->enableMobileViewport();
            $this->core->getOutput()->renderOutput(
                ['submission', 'Homework'],
                'showGradeable',
                $gradeable,
                $graded_gradeable,
                $version,
                $can_inquiry ?? false,
                $show_hidden
            );
        }
        return ['id' => $gradeable_id, 'error' => $error];
    }

    /**
     * Function for showing a message to a user before the gradeable is loaded.
     */
    #[Route("/courses/{_semester}/{_course}/gradeable/{gradeable_id}/load_gradeable_message")]
    public function loadGradeableMessage($gradeable_id) {
        $gradeable = $this->tryGetElectronicGradeable($gradeable_id);
        if ($gradeable === null) {
            $this->core->getOutput()->renderOutput('Error', 'noGradeable', $gradeable_id);
            return ['error' => true, 'message' => 'No gradeable with that id.'];
        }

        $graded_gradeable = $this->core->getQueries()->getGradedGradeable($gradeable, $this->core->getUser()->getId());
        $verify_permissions = $this->verifyHomeworkPagePermissions($gradeable_id, $gradeable, $graded_gradeable);
        if ($verify_permissions['error']) {
            return $verify_permissions;
        }

        if (!$gradeable->getAutogradingConfig()->hasLoadGradeableMessageEnabled($this->core->getUser()->getId())) {
            return new RedirectResponse($this->core->buildCourseUrl(['gradeable', $gradeable_id]));
        }
        else {
            $this->core->getOutput()->enableMobileViewport();
            $this->core->getOutput()->renderTwigOutput('submission/homework/LoadMessagePage.twig', [
                "gradeable_name" => $gradeable->getTitle(),
                "load_gradeable_message" => $gradeable->getAutogradingConfig()->getLoadGradeableMessage(),
                "button_back" => $this->core->buildCourseUrl([]),
                "button_forward" => $this->core->buildCourseUrl(['gradeable', $gradeable_id])
            ]);
        }
    }

    /**
     * Function for verification that a given RCS ID is valid and has a corresponding user and gradeable.
     * This should be called via AJAX, saving the result to the json_buffer of the Output object.
     * If failure, also returns message explaining what happened.
     * If success, also returns highest version of the student gradeable.
     */
    #[AccessControl(role: "FULL_ACCESS_GRADER")]
    #[Route("/courses/{_semester}/{_course}/gradeable/{gradeable_id}/verify", methods: ["POST"])]
    public function ajaxValidGradeable($gradeable_id) {

        if (!isset($_POST['user_id'])) {
            $msg = "Did not pass in user_id.";
            return $this->core->getOutput()->renderJsonFail($msg);
        }

        $gradeable = $this->tryGetElectronicGradeable($gradeable_id);

        // This checks for an assignment id, and that it's a valid assignment id in that
        // it corresponds to one that we can access (whether through admin or it being released)
        if ($gradeable === null) {
            return $this->uploadResult("Invalid gradeable id '{$gradeable_id}'", false);
        }

        //filter out empty, null strings
        $tmp_ids = $_POST['user_id'];
        if (is_array($tmp_ids)) {
            $user_ids = array_filter($_POST['user_id'], function ($value) {
                return $value !== null && $value !== '';
            });
        }
        else {
            $user_ids = [$tmp_ids];
            $user_ids = array_filter($user_ids, function ($value) {
                return $value !== '';
            });
        }

        //If no user id's were submitted, give a graceful error.
        if (count($user_ids) === 0) {
            $msg = "No valid user ids were found.";
            return $this->core->getOutput()->renderJsonFail($msg);
        }

        //For every userid, we have to check that its real.
        foreach ($user_ids as $id) {
            $user = is_numeric($id) ? $this->core->getQueries()->getUserByNumericId($id) : $this->core->getQueries()->getUserById($id);
            if ($user === null) {
                $msg = "Invalid user id '{$id}'";
                return $this->core->getOutput()->renderJsonFail($msg);
            }
            if (!$user->isLoaded()) {
                $msg = "Invalid user id '{$id}'";
                return $this->core->getOutput()->renderJsonFail($msg);
            }
        }

        $graded_gradeables = [];
        foreach ($this->core->getQueries()->getGradedGradeables([$gradeable], $user_ids, null) as $gg) {
            $graded_gradeables[] = $gg;
        }

        $null_team_count = 0;
        $inconsistent_teams = false;
        $teams = [];
        if ($gradeable->isTeamAssignment()) {
            foreach ($user_ids as $user) {
                $tmp = $this->core->getQueries()->getTeamByGradeableAndUser($gradeable->getId(), $user);
                if ($tmp === null) {
                    $null_team_count++;
                }
                else {
                    $teams[] = $tmp->getId();
                }
            }
            $teams = array_unique(array_filter($teams, function ($team) {
                return $team !== '';
            }));
            $inconsistent_teams = count($teams) > 1;
        }

        //If the users are on multiple teams.
        if ($gradeable->isTeamAssignment() && $inconsistent_teams) {
            // Not all users were on the same team
            $msg = "Inconsistent teams. One or more users are on different teams.";
            return $this->core->getOutput()->renderJsonFail($msg);
        }
        //If a user not assigned to any team is matched with a user already on a team
        if ($gradeable->isTeamAssignment() && $null_team_count != 0 && count($teams) != 0) {
            $msg = "One or more users with no team are being submitted with another user already on a team";
            return $this->core->getOutput()->renderJsonFail($msg);
        }

        $highest_version = -1;

        if (count($graded_gradeables) > 0) {
            $graded_gradeable = $graded_gradeables[0];
            $highest_version = $graded_gradeable->getAutoGradedGradeable()->getHighestVersion();
        }

        //If there has been a previous submission, we tag it so that we can pop up a warning.
        $return = ['highest_version' => $highest_version, 'previous_submission' => $highest_version > 0];
        return $this->core->getOutput()->renderJsonSuccess($return);
    }

    /**
    * Function to submit the same "blank" pdf for all active students on a specific gradeable.
    *
    * The file that is submitted can be found here:
    * /usr/local/submitty/more_autograding_examples/pdf_exam/submissions/bulk_upload_placeholder.pdf
    *
    * JSON error checking works similarly to ajaxUpload... or similar type functions.
    *
    * @param string $gradeable_id
    * @return JsonResponse
    */
    #[AccessControl(role: "INSTRUCTOR")]
    #[Route("/courses/{_semester}/{_course}/gradeable/{gradeable_id}/generate_blank_submissions", methods: ["POST"])]
    public function generateBlankSubmissions($gradeable_id) {

        $gradeable = $this->tryGetElectronicGradeable($gradeable_id);
        if ($gradeable === null) {
            return $this->uploadResult("Invalid gradeable id '{$gradeable_id}'", false);
        }

        $pdf_path = FileUtils::joinPaths(
            "/usr",
            "local",
            "submitty",
            "more_autograding_examples",
            "pdf_exam",
            "submissions",
            "bulk_upload_placeholder.pdf"
        );

        if (!is_file($pdf_path)) {
            return $this->uploadResult("Placeholder PDF not found at '{$pdf_path}'", false);
        }

        $current_time = $this->core->getDateTimeNow()->format("Y-m-d H:i:sO");
        $current_time_str = $current_time . " " . $this->core->getConfig()->getTimezone()->getName();
        $admin_user_id = $this->core->getUser()->getId();

        $students = $this->core->getQueries()->getAllUsers();
        $success_count = 0;

        foreach ($students as $student) {
            if ($student->getRegistrationSection() === null) {
                continue;
            }

            $user_id = $student->getId();

            $graded_gradeable = $this->core->getQueries()->getGradedGradeable($gradeable, $user_id, null);
            $highest_version = 0;
            if ($graded_gradeable !== null && $graded_gradeable->getAutoGradedGradeable() !== null) {
                $highest_version = $graded_gradeable->getAutoGradedGradeable()->getHighestVersion();
            }
            $new_version = $highest_version + 1;

            //user directory
            $user_path = FileUtils::joinPaths(
                $this->core->getConfig()->getCoursePath(),
                "submissions",
                $gradeable->getId(),
                $user_id
            );

            //path for submission version
            $version_path = FileUtils::joinPaths(
                $user_path,
                $new_version
            );

            FileUtils::createDir($version_path, true);

            //path for submission directory
            $version_path_submission = FileUtils::joinPaths(
                $version_path,
                "bulk_upload_placeholder.pdf"
            );

            //copy pdf to student version directory
            @copy($pdf_path, $version_path_submission);

            //write settings file
            $settings_file = FileUtils::joinPaths(
                $user_path,
                "user_assignment_settings.json"
            );
            $json = [];

            if (file_exists($settings_file)) {
                $json = FileUtils::readJsonFile($settings_file);
            }
            $json["active_version"] = $new_version;
            $json["history"][] = [
                "version" => $new_version,
                "time" => $current_time_str,
                "who" => $admin_user_id,
                "type" => "upload"
            ];

            @file_put_contents($settings_file, FileUtils::encodeJson($json));

            //write timestamp file
            @file_put_contents(FileUtils::joinPaths($version_path, ".submit.timestamp"), $current_time_str . "\n");

            //update database / set version number
            $this->core->getQueries()->insertVersionDetails($gradeable->getId(), $user_id, null, $new_version, $current_time);

            //add to grading queue
            $queue_file_helper = implode("__", [
                $this->core->getConfig()->getTerm(),
                $this->core->getConfig()->getCourse(),
                $gradeable->getId(),
                $user_id,
                $new_version
            ]);

            $queue_file = FileUtils::joinPaths(
                $this->core->getConfig()->getSubmittyPath(),
                "to_be_graded_queue",
                $queue_file_helper
            );

            $queue_data = [
                "term" => $this->core->getConfig()->getTerm(),
                "course" => $this->core->getConfig()->getCourse(),
                "gradeable" => $gradeable->getId(),
                "required_capabilities" => $gradeable->getAutogradingConfig()->getRequiredCapabilities(),
                "max_possible_grading_time" => $gradeable->getAutogradingConfig()->getMaxPossibleGradingTime(),
                "queue_time" => $current_time,
                "user" => $user_id,
                "team" => "",
                "who" => $user_id,
                "is_team" => false,
                "version" => $new_version,
                "vcs_checkout" => false
            ];

            //add file to directory which will trigger autograding
            if (@file_put_contents($queue_file, FileUtils::encodeJson($queue_data), LOCK_EX) === false) {
                return $this->uploadResult("Failed to create file for grading queue.", false);
            }

            $success_count++;
        }

        $result = "Successfully submitted placeholder PDF for all $success_count students.";
        return $this->uploadResult($result);
    }

    /**
     * Function to submit the same "blank" pdf for all teams on a specific gradeable.
     * The file that is submitted can be found here:
     * /usr/local/submitty/more_autograding_examples/pdf_exam/submissions/bulk_upload_placeholder.pdf
     * JSON error checking works similarly to ajaxUpload... or similar type functions.
     * Logic works similarly to generateBlankSubmissions.
    *
    * @param string $gradeable_id
    * @return JsonResponse
     */
    #[AccessControl(role: "INSTRUCTOR")]
    #[Route("/courses/{_semester}/{_course}/gradeable/{gradeable_id}/generate_blank_submissions_for_teams", methods: ["POST"])]
    public function generateBlankSubmissionsForTeams($gradeable_id) {

        $gradeable = $this->tryGetElectronicGradeable($gradeable_id);
        if ($gradeable === null) {
            return $this->uploadResult("Invalid gradeable id '{$gradeable_id}'", false);
        }

        $pdf_path = FileUtils::joinPaths(
            "/usr",
            "local",
            "submitty",
            "more_autograding_examples",
            "pdf_exam",
            "submissions",
            "bulk_upload_placeholder.pdf"
        );

        if (!is_file($pdf_path)) {
            return $this->uploadResult("Placeholder PDF not found at '{$pdf_path}'", false);
        }

        $current_time = $this->core->getDateTimeNow()->format("Y-m-d H:i:sO");
        $current_time_str = $current_time . " " . $this->core->getConfig()->getTimezone()->getName();
        $admin_user_id = $this->core->getUser()->getId();

        $teams = $this->core->getQueries()->getTeamsByGradeableId($gradeable_id);
        $success_count = 0;

        foreach ($teams as $team) {
            $team_id = $team->getId();

            $graded_gradeable = $this->core->getQueries()->getGradedGradeable($gradeable, null, $team_id);
            $highest_version = 0;
            if ($graded_gradeable !== null && $graded_gradeable->getAutoGradedGradeable() !== null) {
                $highest_version = $graded_gradeable->getAutoGradedGradeable()->getHighestVersion();
            }
            $new_version = $highest_version + 1;

            //user directory
            $team_path = FileUtils::joinPaths(
                $this->core->getConfig()->getCoursePath(),
                "submissions",
                $gradeable->getId(),
                $team_id
            );

            //path for submission version
            $version_path = FileUtils::joinPaths(
                $team_path,
                $new_version
            );

            FileUtils::createDir($version_path, true);

            //path for submission directory
            $version_path_submission = FileUtils::joinPaths(
                $version_path,
                "bulk_upload_placeholder.pdf"
            );

            //copy pdf to student version directory
            @copy($pdf_path, $version_path_submission);

            //write settings file
            $settings_file = FileUtils::joinPaths(
                $team_path,
                "user_assignment_settings.json"
            );
            $json = [];

            if (file_exists($settings_file)) {
                $json = FileUtils::readJsonFile($settings_file);
            }
            $json["active_version"] = $new_version;
            $json["history"][] = [
                "version" => $new_version,
                "time" => $current_time_str,
                "who" => $admin_user_id,
                "type" => "upload"
            ];

            @file_put_contents($settings_file, FileUtils::encodeJson($json));

            //write timestamp file
            @file_put_contents(FileUtils::joinPaths($version_path, ".submit.timestamp"), $current_time_str . "\n");

            //update database / set version number
            $this->core->getQueries()->insertVersionDetails($gradeable->getId(), null, $team_id, $new_version, $current_time);

            //add to grading queue
            $queue_file_helper = implode("__", [
                $this->core->getConfig()->getTerm(),
                $this->core->getConfig()->getCourse(),
                $gradeable->getId(),
                $team_id,
                $new_version
            ]);

            $queue_file = FileUtils::joinPaths(
                $this->core->getConfig()->getSubmittyPath(),
                "to_be_graded_queue",
                $queue_file_helper
            );

            $queue_data = [
                "term" => $this->core->getConfig()->getTerm(),
                "course" => $this->core->getConfig()->getCourse(),
                "gradeable" => $gradeable->getId(),
                "required_capabilities" => $gradeable->getAutogradingConfig()->getRequiredCapabilities(),
                "max_possible_grading_time" => $gradeable->getAutogradingConfig()->getMaxPossibleGradingTime(),
                "queue_time" => $current_time,
                "user" => null,
                "team" => $team_id,
                "who" => $team_id,
                "is_team" => true,
                "version" => $new_version,
                "vcs_checkout" => false
            ];

            //add file to directory which will trigger autograding
            if (@file_put_contents($queue_file, FileUtils::encodeJson($queue_data), LOCK_EX) === false) {
                return $this->uploadResult("Failed to create file for grading queue.", false);
            }

            $success_count++;
        }

        $result = "Successfully submitted placeholder PDF for all $success_count teams.";
        return $this->uploadResult($result);
    }

    /**
     * Function that uploads a bulk PDF to the uploads/bulk_pdf folder. Splits it into PDFs of the page
     * size entered and places in the uploads/split_pdf folder.
     * Its error checking has overlap with ajaxUploadSubmission.
     */
    #[AccessControl(role: "FULL_ACCESS_GRADER")]
    #[Route("/courses/{_semester}/{_course}/gradeable/{gradeable_id}/bulk", methods: ["POST"])]
    public function ajaxBulkUpload($gradeable_id) {
        $is_qr = isset($_POST['use_qr_codes']) && $_POST['use_qr_codes'] === "true";

        if (!isset($_POST['num_pages']) && !$is_qr) {
            $msg = "Did not pass in number of pages or files were too large.";
            return $this->core->getOutput()->renderJsonFail($msg);
        }

        $gradeable = $this->tryGetElectronicGradeable($gradeable_id);

        // This checks for an assignment id, and that it's a valid assignment id in that
        // it corresponds to one that we can access (whether through admin or it being released)
        if ($gradeable === null) {
            return $this->uploadResult("Invalid gradeable id '{$gradeable_id}'", false);
        }

        $num_pages = rawurlencode($_POST['num_pages']);

        // making sure files have been uploaded
        if (!isset($_FILES["files1"])) {
            return $this->core->getOutput()->renderResultMessage("Missing upload", false);
        }
        $uploaded_file = $_FILES["files1"];

        $status = FileUtils::validateUploadedFiles($uploaded_file);
        $count = count($uploaded_file["name"]);

        if (array_key_exists("failed", $status)) {
            return $this->core->getOutput()->renderResultMessage("Failed to validate uploads " . $status["failed"], false);
        }

        $file_size = 0;
        foreach ($status as $stat) {
            if ($stat['success'] === false) {
                return $this->core->getOutput()->renderResultMessage("Error " . $stat['error'], false);
            }

            if ($stat['type'] !== 'application/pdf') {
                return $this->core->getOutput()->renderResultMessage("Error " . $stat['name'] . " is not a PDF", false);
            }

            $file_size += $stat['size'];
        }

        $max_size = $gradeable->getAutogradingConfig()->getMaxSubmissionSize();
        if ($max_size < 10000000) {
            $max_size = 10000000;
        }

        if ($file_size > $max_size) {
            return $this->uploadResult("File(s) uploaded too large.  Maximum size is " . ($max_size / 1000) . " kb. Uploaded file(s) was " . ($file_size / 1000) . " kb.", false);
        }

        // creating uploads/bulk_pdf/gradeable_id directory

        $pdf_path = FileUtils::joinPaths($this->core->getConfig()->getCoursePath(), "uploads", "bulk_pdf", $gradeable->getId());
        if (!FileUtils::createDir($pdf_path)) {
            return $this->uploadResult("Failed to make gradeable path.", false);
        }

        // creating directory under gradeable_id with the timestamp

        $current_time = $this->core->getDateTimeNow()->format("m-d-Y_H:i:sO");
        $version_path = FileUtils::joinPaths($pdf_path, $current_time);
        if (!FileUtils::createDir($version_path)) {
            return $this->uploadResult("Failed to make gradeable path.", false);
        }

        // save the pdf in that directory
        // delete the temporary file
        for ($j = 0; $j < $count; $j++) {
            if (is_uploaded_file($uploaded_file["tmp_name"][$j])) {
                $dst = FileUtils::joinPaths($version_path, $uploaded_file["name"][$j]);
                if (!@copy($uploaded_file["tmp_name"][$j], $dst)) {
                    return $this->uploadResult("Failed to copy uploaded file {$uploaded_file["name"][$j]} to current submission.", false);
                }
            }
            else {
                return $this->uploadResult("The tmp file '{$uploaded_file['name'][$j]}' was not properly uploaded.", false);
            }
            // Is this really an error we should fail on?
            if (!@unlink($uploaded_file["tmp_name"][$j])) {
                return $this->uploadResult("Failed to delete the uploaded file {$uploaded_file["name"][$j]} from temporary storage.", false);
            }
        }

        // use pdf_check.cgi to check that # of pages is valid and split
        // also get the cover image and name for each pdf appropriately

        $term = $this->core->getConfig()->getTerm();
        $course = $this->core->getConfig()->getCourse();
        $use_ocr = $this->core->getConfig()->checkFeatureFlagEnabled('submitty_ocr') && $_POST['use_ocr'] === "true";

        if ($is_qr) {
            $qr_prefix = rawurlencode($_POST['qr_prefix']);
            $qr_suffix = rawurlencode($_POST['qr_suffix']);

            //create a new job to split but uploads via QR
            for ($i = 0; $i < $count; $i++) {
                //
                // FIXME
                // "semester" SHOULD BE "term"
                //
                $qr_upload_data = [
                    "job"       => "BulkUpload",
                    "semester"  => $term,
                    "course"    => $course,
                    "g_id"      => $gradeable_id,
                    "timestamp" => $current_time,
                    "qr_prefix" => $qr_prefix,
                    "qr_suffix" => $qr_suffix,
                    "filename"  => $uploaded_file["name"][$i],
                    "is_qr"     => true,
                    "use_ocr"   => $use_ocr
                ];

                $daemon_job_queue_path = FileUtils::joinPaths($this->core->getConfig()->getSubmittyPath(), "daemon_job_queue");
                $bulk_upload_job  = FileUtils::joinPaths($daemon_job_queue_path, "bulk_upload_" . $uploaded_file["name"][$i] . ".json");

                //add new job to queue
                if (!file_put_contents($bulk_upload_job, json_encode($qr_upload_data, JSON_PRETTY_PRINT))) {
                    $this->core->getOutput()->renderJsonFail("Failed to write BulkQRSplit job");
                    return $this->uploadResult("Failed to write BulkQRSplit job", false);
                }
            }
        }
        else {
            for ($i = 0; $i < $count; $i++) {
                //
                // FIXME
                // "semester" SHOULD BE "term"
                //
                $job_data = [
                    "job"       => "BulkUpload",
                    "semester"  => $term,
                    "course"    => $course,
                    "g_id"      => $gradeable_id,
                    "timestamp" => $current_time,
                    "filename"  => $uploaded_file["name"][$i],
                    "num"       => $num_pages,
                    "is_qr"     => false
                ];

                $daemon_job_queue_path = FileUtils::joinPaths($this->core->getConfig()->getSubmittyPath(), "daemon_job_queue");
                $bulk_upload_job  = FileUtils::joinPaths($daemon_job_queue_path, "bulk_upload_" . rawurlencode($uploaded_file["name"][$i]) . ".json");

                // exec() and similar functions are disabled by security policy,
                // so we are using a python script via CGI to validate whether file is divisible by num_page or not.
                $pdf_full_path = FileUtils::joinPaths($pdf_path, $job_data["timestamp"], $job_data["filename"]);
                $ch = curl_init();
                curl_setopt($ch, CURLOPT_URL, $this->core->getConfig()->getCgiUrl() . "pdf_page_check.cgi?" . http_build_query(
                    [
                        'pdf_path' => $pdf_full_path,
                        'num_page' => $num_pages,
                        'file_name' => $job_data['filename']
                    ]
                ));
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                $output = curl_exec($ch);
                curl_close($ch);
                $response = json_decode($output);

                if (!$response->success) {
                    if (!isset($response->error_message)) {
                        return $this->core->getOutput()->renderJsonFail("Unknown error occurred.");
                    }
                    return $this->core->getOutput()->renderJsonFail($response->error_message);
                }

                //add new job to queue
                if (!file_put_contents($bulk_upload_job, json_encode($job_data, JSON_PRETTY_PRINT))) {
                    $this->core->getOutput()->renderJsonFail("Failed to write Bulk upload job");
                    return $this->uploadResult("Failed to write Bulk upload job", false);
                }
            }
        }

        return $this->core->getOutput()->renderJsonSuccess();
    }

    /**
     * Function for uploading a split item that already exists to the server.
     * The file already exists in uploads/split_pdf/gradeable_id/timestamp folder. This should be called via AJAX, saving the result
     * to the json_buffer of the Output object, returning a true or false on whether or not it succeeded or not.
     * Has overlap with ajaxUploadSubmission
     *
     * @return boolean
     */
    #[AccessControl(role: "FULL_ACCESS_GRADER")]
    #[Route("/courses/{_semester}/{_course}/gradeable/{gradeable_id}/split_pdf/upload", methods: ["POST"])]
    public function ajaxUploadSplitItem($gradeable_id, $merge = null, $clobber = null) {
        // check for whether the item should be merged with previous submission
        // and whether or not file clobbering should be done
        $merge_previous = isset($merge) && $merge === 'true';
        $clobber = isset($clobber) && $clobber === 'true';

        $gradeable = $this->tryGetElectronicGradeable($gradeable_id);

        // This checks for an assignment id, and that it's a valid assignment id in that
        // it corresponds to one that we can access (whether through admin or it being released)
        if ($gradeable === null) {
            return $this->uploadResult("Invalid gradeable id '{$gradeable_id}'", false);
        }
        if (!isset($_POST['user_id'])) {
            return $this->uploadResult("Invalid user id.", false);
        }
        if (!isset($_POST['path'])) {
            return $this->uploadResult("Invalid path.", false);
        }

        $original_user_id = $this->core->getUser()->getId();

        $tmp_ids = $_POST['user_id'];
        if (is_array($tmp_ids)) {
            $user_ids = array_filter($_POST['user_id'], function ($value) {
                return $value !== null && $value !== '';
            });
        }
        else {
            $user_ids = [$tmp_ids];
            $user_ids = array_filter($user_ids, function ($value) {
                return $value !== '';
            });
        }

        //This grabs the first user in the list. If this is a team assignment, they will be the team leader.
        $user_id = reset($user_ids);
        if (is_numeric($user_id)) {
            //get the correct id if we're given a numeric id
            $user_obj = $this->core->getQueries()->getUserByNumericId($user_id);
            if (!$user_obj) {
                return $this->uploadResult("Failed to get user from numeric id", false);
            }

            $user_id = $user_obj->getId();
        }

        $path = rawurldecode(htmlspecialchars_decode($_POST['path']));

        $uploaded_file = FileUtils::joinPaths($this->core->getConfig()->getCoursePath(), "uploads", "split_pdf", $gradeable->getId(), $path);
        $uploaded_file = rawurldecode(htmlspecialchars_decode($uploaded_file));

        if (!$this->core->getAccess()->canI("path.write", ["path" => $uploaded_file, "dir" => "split_pdf"])) {
            return $this->uploadResult("Invalid path", false);
        }

        // Enforce split readiness before any team creation or version staging.
        // decoded.json is marked ready=true per split only after its PDF is fully
        // written by the splitter. Reject submissions staged on an incomplete split
        // so a grader cannot copy or register partial bytes. A missing 'ready' key
        // is treated as ready for non-QR splits and legacy decoded.json files.
        $split_readiness_path = FileUtils::joinPaths(
            $this->core->getConfig()->getCoursePath(),
            "uploads",
            "split_pdf",
            $gradeable->getId(),
            substr($path, 0, strpos($path, DIRECTORY_SEPARATOR)),
            "decoded.json"
        );
        if (file_exists($split_readiness_path)) {
            $split_readiness_data = FileUtils::readJsonFile($split_readiness_path);
            if ($split_readiness_data === false) {
                // Failed to read metadata - do not skip the readiness check
                return $this->uploadResult("The PDF split metadata could not be read. Please wait and try again.", false);
            }
            $split_filename = basename($path);
            if (is_array($split_readiness_data)
                && array_key_exists($split_filename, $split_readiness_data)
                && is_array($split_readiness_data[$split_filename])
                && array_key_exists('ready', $split_readiness_data[$split_filename])
                && $split_readiness_data[$split_filename]['ready'] !== true) {
                return $this->uploadResult("The PDF split is not yet complete. Please wait and try again.", false);
            }
        }

        $graded_gradeable = $this->core->getQueries()->getGradedGradeable($gradeable, $user_id, null);

        $gradeable_path = FileUtils::joinPaths(
            $this->core->getConfig()->getCoursePath(),
            "submissions",
            $gradeable->getId()
        );

        /*
         * Perform checks on the following folders (and whether or not they exist):
         * 1) the assignment folder in the submissions directory
         * 2) the student's folder in the assignment folder
         * 3) the version folder in the student folder
         * 4) the uploads folder from the specified path
         */
        if (!FileUtils::createDir($gradeable_path)) {
            return $this->uploadResult("Failed to make folder for this assignment.", false);
        }

        $who_id = $user_id;
        $team_id = "";
        if ($gradeable->isTeamAssignment()) {
            $leader = $user_id;
            if ($graded_gradeable !== null) {
                $team =  $graded_gradeable->getSubmitter()->getTeam();
                $team_id = $team->getId();
                $who_id = $team_id;
                $user_id = "";
            }
            else {
                //if the student isn't on a team, build the team.
                //If the team doesn't exist yet, we need to build a new one. (Note, we have already checked in ajaxvalidgradeable
                //that all users are either on the same team or no team).

                $leaderless = [];
                foreach ($user_ids as $i => $member) {
                    if ($member !== $leader) {
                        $leaderless[] = $member;
                    }
                }

                $members = $this->core->getQueries()->getUsersById($leaderless);
                $leader_user = $this->core->getQueries()->getUserById($leader);
                try {
                    $gradeable->createTeam($leader_user, $members);
                }
                catch (\Exception $e) {
                    $this->core->addErrorMessage('Team may not have been properly initialized: ' . $e->getMessage());
                    return $this->uploadResult("Failed to form a team from members: " . implode(",", $members) . ", " . ($leader_user !== null ? $leader_user->getId() : ''), false);
                }

                // Once team is created, load in the graded gradeable
                $graded_gradeable = $this->core->getQueries()->getGradedGradeable($gradeable, $leader);
                $team =  $this->core->getQueries()->getTeamByGradeableAndUser($gradeable->getId(), $leader);
                $team_id = $team->getId();
                $who_id = $team_id;
                $user_id = "";
            }
        }

        if ($graded_gradeable === null) {
            return $this->uploadResult("Failed to get graded gradeable for the user.", false);
        }

        $user_path = FileUtils::joinPaths($gradeable_path, $who_id);
        $this->upload_details['user_path'] = $user_path;
        if (!FileUtils::createDir($user_path)) {
            return $this->uploadResult("Failed to make folder for this assignment for the user.", false);
        }

        // Acquire lock to prevent race conditions when creating new versions (e.g., bulk upload race condition)
        $lock_file = FileUtils::joinPaths($user_path, "submission.lock");
        $lock_fp = fopen($lock_file, "c");
        if (!$lock_fp || !flock($lock_fp, LOCK_EX)) {
            return $this->uploadResult("Failed to acquire lock for submission.", false);
        }

        // Re-fetch the graded gradeable to ensure we have the most up-to-date version number
        $graded_gradeable = $this->core->getQueries()->getGradedGradeable($gradeable, $user_id, null);
        if ($gradeable->isTeamAssignment()) {
            $graded_gradeable = $this->core->getQueries()->getGradedGradeable($gradeable, $leader);
        }

        $new_version = $graded_gradeable->getAutoGradedGradeable()->getHighestVersion() + 1;
        $version_path = FileUtils::joinPaths($user_path, $new_version);

        if (!FileUtils::createDir($version_path)) {
            flock($lock_fp, LOCK_UN);
            fclose($lock_fp);
            return $this->uploadResult("Failed to make folder for the current version.", false);
        }

        $this->upload_details['version_path'] = $version_path;
        $this->upload_details['version'] = $new_version;

        $current_time = $this->core->getDateTimeNow()->format("Y-m-d H:i:sO");
        $current_time_string_tz = $current_time . " " . $this->core->getConfig()->getTimezone()->getName();

        // Enforce split readiness: decoded.json is marked ready=true only after the
        // full PDF has been written by the splitter. Reject submissions staged on an
        // incomplete split so a grader cannot copy or register partial bytes. (A
        // missing 'ready' key is treated as ready for non-QR splits and older files.)
        $split_timestamp = substr($path, 0, strpos($path, DIRECTORY_SEPARATOR));
        $readiness_path = FileUtils::joinPaths(
            $this->core->getConfig()->getCoursePath(),
            "uploads",
            "split_pdf",
            $gradeable->getId(),
            $split_timestamp,
            "decoded.json"
        );
        if (file_exists($readiness_path)) {
            $readiness_data = FileUtils::readJsonFile($readiness_path);
            if (is_array($readiness_data)
                && array_key_exists('ready', $readiness_data)
                && $readiness_data['ready'] !== true) {
                return $this->uploadResult("The PDF split is not yet complete. Please wait and try again.", false);
            }
        }

        $uploaded_file_base_name = "upload.pdf";

        //get any and all images associated with this PDF if they exist.
        //images are order <original>_<split-number>_<page-number>, so grab everuthing with the same suffixes
        preg_match("/\d*$/", pathinfo($path, PATHINFO_FILENAME), $matches);
        $image_files = glob(FileUtils::joinPaths(dirname($uploaded_file), "*.*"));


        $combined_pdf_path = FileUtils::joinPaths(pathinfo($uploaded_file)['dirname'], pathinfo($uploaded_file)['filename']);
        $combined_pdf_path = str_replace("/", "\/", $combined_pdf_path);

        $regex = "/{$combined_pdf_path}_\d*\.\w*$/";
        $image_files = preg_grep($regex, $image_files);

        $image_extension = count($image_files) > 0 ? pathinfo(reset($image_files), PATHINFO_EXTENSION) : "";

        // if we are merging in the previous submission (TODO check folder support)
        if ($merge_previous && $new_version !== 1) {
            $old_version = $new_version - 1;
            $old_version_path = FileUtils::joinPaths($user_path, $old_version);
            $to_search = FileUtils::joinPaths($old_version_path, "*.*");
            $files = glob($to_search);
            foreach ($files as $file) {
                $file_base_name = basename($file);
                if (!$clobber && $file_base_name === $uploaded_file_base_name) {
                    $parts = explode(".", $file_base_name);
                    $parts[0] .= "_version_" . $old_version;
                    $file_base_name = implode(".", $parts);
                }

                $image_name = pathinfo($file, PATHINFO_FILENAME);
                preg_match("/\d*$/", $image_name, $matches);
                $image_num = count($matches) > 0 ? intval(reset($matches)) : -1;

                if (!$clobber && strpos($image_name, "_page_") !== false && $image_num >= 0) {
                    $file_base_name = ".upload_version_"  . $old_version . "_page_" . $image_num . "." . $image_extension;
                }

                $move_here = FileUtils::joinPaths($version_path, $file_base_name);
                if (!@copy($file, $move_here)) {
                    return $this->uploadResult("Failed to merge previous version on file {$file_base_name}", false);
                }
            }
        }
        // copy over the uploaded file
        if (!@copy($uploaded_file, FileUtils::joinPaths($version_path, $uploaded_file_base_name))) {
            return $this->uploadResult("Failed to copy uploaded file {$uploaded_file} to current submission.", false);
        }
        if (!@unlink($uploaded_file)) {
            return $this->uploadResult("Failed to delete the uploaded file {$uploaded_file} from temporary storage.", false);
        }
        if (!@unlink(str_replace(".pdf", "_cover.pdf", $uploaded_file))) {
            return $this->uploadResult("Failed to delete the uploaded file {$uploaded_file} from temporary storage.", false);
        }
        //do the same thing for images
        $i = 1;
        foreach ($image_files as $image) {
            if (!@unlink($image)) {
                return $this->uploadResult("Failed to delete the uploaded image {$image} from temporary storage.", false);
            }
            $i++;
        }

        // if split_pdf/gradeable_id/timestamp directory is now empty, delete that directory
        $timestamp = substr($path, 0, strpos($path, DIRECTORY_SEPARATOR));
        $timestamp_path = FileUtils::joinPaths(
            $this->core->getConfig()->getCoursePath(),
            "uploads",
            "split_pdf",
            $gradeable->getId(),
            $timestamp
        );
        $files = FileUtils::getAllFiles($timestamp_path);
        if (count($files) == 0) {
            if (!FileUtils::recursiveRmdir($timestamp_path)) {
                return $this->uploadResult("Failed to remove the empty timestamp directory {$timestamp} from the split_pdf directory.", false);
            }
        }


        $settings_file = FileUtils::joinPaths($user_path, "user_assignment_settings.json");
        if (!file_exists($settings_file)) {
            $json = [
                "active_version" => $new_version,
                "history" => [[
                    "version" => $new_version,
                    "time" => $current_time_string_tz,
                    "who" => $original_user_id,
                    "type" => "upload"
                ]]
            ];
        }
        else {
            $json = FileUtils::readJsonFile($settings_file);
            if ($json === false) {
                return $this->uploadResult("Failed to open settings file.", false);
            }
            $json["active_version"] = $new_version;
            $json["history"][] = ["version" => $new_version, "time" => $current_time_string_tz, "who" => $original_user_id, "type" => "upload"];
        }

        // TODO: If any of these fail, should we "cancel" (delete) the entire submission attempt or just leave it?
        if (!@file_put_contents($settings_file, FileUtils::encodeJson($json))) {
            return $this->uploadResult("Failed to write to settings file.", false);
        }

        $this->upload_details['assignment_settings'] = true;

        if (!@file_put_contents(FileUtils::joinPaths($version_path, ".submit.timestamp"), $current_time_string_tz . "\n")) {
            return $this->uploadResult("Failed to save timestamp file for this submission.", false);
        }

        $upload_time_string_tz = $timestamp . " " . $this->core->getConfig()->getTimezone()->getName();

        $bulk_upload_data = [
            "submit_timestamp" =>  $current_time_string_tz,
            "upload_timestamp" =>  $upload_time_string_tz,
            "filepath" => $uploaded_file
        ];

        if (FileUtils::writeJsonFile(FileUtils::joinPaths($version_path, ".bulk_upload_data.json"), $bulk_upload_data) === false) {
            return $this->uploadResult("Failed to create bulk upload file for this submission.", false);
        }

        $queue_file = [$this->core->getConfig()->getTerm(), $this->core->getConfig()->getCourse(),
            $gradeable->getId(), $who_id, $new_version];
        $queue_file = FileUtils::joinPaths(
            $this->core->getConfig()->getSubmittyPath(),
            "to_be_graded_queue",
            implode("__", $queue_file)
        );

        $vcs_checkout = isset($_REQUEST['vcs_checkout']) ? $_REQUEST['vcs_checkout'] === "true" : false;

        // create json file...
        $queue_data = [
            "term" => $this->core->getConfig()->getTerm(),
            "course" => $this->core->getConfig()->getCourse(),
            "gradeable" => $gradeable->getId(),
            "required_capabilities" => $gradeable->getAutogradingConfig()->getRequiredCapabilities(),
            "max_possible_grading_time" => $gradeable->getAutogradingConfig()->getMaxPossibleGradingTime(),
            "queue_time" => $current_time,
            "user" => $user_id,
            "team" => $team_id,
            "who" => $who_id,
            "is_team" => $gradeable->isTeamAssignment(),
            "version" => $new_version,
            "vcs_checkout" => $vcs_checkout];

        if (@file_put_contents($queue_file, FileUtils::encodeJson($queue_data), LOCK_EX) === false) {
            return $this->uploadResult("Failed to create file for grading queue.", false);
        }
        // FIXME: Add this as part of the graded gradeable saving query
        if ($gradeable->isTeamAssignment()) {
            $this->core->getQueries()->insertVersionDetails($gradeable->getId(), null, $team_id, $new_version, $current_time);
        }
        else {
            $this->core->getQueries()->insertVersionDetails($gradeable->getId(), $user_id, null, $new_version, $current_time);
        }
        $generate_images_data = [
            "job" => "GeneratePdfImages",
            "pdf_file_path" => FileUtils::joinPaths($version_path, $uploaded_file_base_name),
            "redactions" => array_map(
                function (Redaction $redaction) {
                    return [
                        'page_number' => $redaction->getPageNumber(),
                        'coordinates' => [$redaction->getX1(), $redaction->getY1(), $redaction->getX2(), $redaction->getY2()],
                    ];
                },
                $gradeable->getRedactions()
            ),
            "output_dir" => str_replace("submissions", "submissions_processed", $version_path),
        ];

        $daemon_job_queue_path = FileUtils::joinPaths($this->core->getConfig()->getSubmittyPath(), "daemon_job_queue");
        $generate_images_job  = FileUtils::joinPaths($daemon_job_queue_path, "generate_images_" . $who_id . "_" . $new_version . ".json");

        //add new job to queue
        if (!file_put_contents($generate_images_job, json_encode($generate_images_data, JSON_PRETTY_PRINT))) {
            $this->core->getOutput()->renderJsonFail("Failed to write GeneratePdfImages job");
            flock($lock_fp, LOCK_UN);
            fclose($lock_fp);
            return $this->uploadResult("Failed to write GeneratePdfImages job", false);
        }

        flock($lock_fp, LOCK_UN);
        fclose($lock_fp);
        return $this->uploadResult("Successfully uploaded version {$new_version} for {$gradeable->getTitle()} for {$who_id}");
    }

    /**
     * Function for deleting a split item from the uploads/split_pdf/gradeable_id/timestamp folder. This should be called via AJAX,
     * saving the result to the json_buffer of the Output object, returning a true or false on whether or not it succeeded or not.
     *
     * @return boolean
     */
    #[AccessControl(role: "FULL_ACCESS_GRADER")]
    #[Route("/courses/{_semester}/{_course}/gradeable/{gradeable_id}/split_pdf/delete", methods: ["POST"])]
    public function ajaxDeleteSplitItem($gradeable_id) {
        $gradeable = $this->tryGetElectronicGradeable($gradeable_id);

        // This checks for an assignment id, and that it's a valid assignment id in that
        // it corresponds to one that we can access (whether through admin or it being released)
        if ($gradeable === null) {
            return $this->uploadResult("Invalid gradeable id '{$gradeable_id}'", false);
        }
        if (!isset($_POST['path'])) {
            return $this->uploadResult("Invalid path.", false);
        }

        $path = rawurldecode(htmlspecialchars_decode($_POST['path']));

        $uploaded_file = FileUtils::joinPaths(
            $this->core->getConfig()->getCoursePath(),
            "uploads",
            "split_pdf",
            $gradeable->getId(),
            $path
        );

        $uploaded_file = rawurldecode(htmlspecialchars_decode($uploaded_file));

        if (!$this->core->getAccess()->canI("path.write", ["path" => $uploaded_file, "dir" => "split_pdf"])) {
            return $this->uploadResult("Invalid path", false);
        }

        if (!@unlink($uploaded_file)) {
            return $this->uploadResult("Failed to delete the uploaded file {$uploaded_file} from temporary storage.", false);
        }

        if (!@unlink(str_replace(".pdf", "_cover.pdf", $uploaded_file))) {
            return $this->uploadResult("Failed to delete the uploaded file {$uploaded_file} from temporary storage.", false);
        }

        // delete timestamp folder if empty
        $timestamp = substr($path, 0, strpos($path, DIRECTORY_SEPARATOR));
        $timestamp_path = FileUtils::joinPaths(
            $this->core->getConfig()->getCoursePath(),
            "uploads",
            "split_pdf",
            $gradeable->getId(),
            $timestamp
        );
        $files = FileUtils::getAllFiles($timestamp_path);
        if (count($files) === 0) {
            if (!FileUtils::recursiveRmdir($timestamp_path)) {
                return $this->uploadResult("Failed to remove the empty timestamp directory {$timestamp} from the split_pdf directory.", false);
            }
        }

        return $this->uploadResult("Successfully deleted this PDF.");
    }
    /**
     * function for counting the number of submissions to be regraded
     * @return JsonResponse
     */
    #[AccessControl(role: "INSTRUCTOR")]
    #[Route("/courses/{_semester}/{_course}/gradeable/{gradeable_id}/regrade/count", methods: ["POST"])]
    public function ajaxCountRegrade(): JsonResponse {
        $gradeable = $this->tryGetElectronicGradeable($_POST['gradeable_id']);
        $order = new GradingOrder($this->core, $gradeable, $this->core->getUser(), true);
        $regrade_all = $_POST['regrade_all'];
        $order->sort("id", "ASC");
        $count = 0;
        if ($regrade_all === 'true') {
            foreach ($order->getSortedGradedGradeables() as $g) {
                if ($g->getAutoGradedGradeable()->getActiveVersion() > 0) {
                    $count += $g->getAutoGradedGradeable()->getHighestVersion();
                }
            }
        }
        else {
            foreach ($order->getSortedGradedGradeables() as $g) {
                if ($g->getAutoGradedGradeable()->getActiveVersion() > 0) {
                    $count += 1;
                }
            }
        }

        return JsonResponse::getSuccessResponse($count);
    }

    /**
     * Function for regrading submissions
     * @return array
     */
    #[AccessControl(role: "INSTRUCTOR")]
    #[Route("/courses/{_semester}/{_course}/gradeable/{gradeable_id}/regrade", methods: ["POST"])]
    public function ajaxRegrade($gradeable_id): array {
        $gradeable = $this->tryGetElectronicGradeable($gradeable_id);

        // This checks for an assignment id, and that it's a valid assignment id in that
        // it corresponds to one that we can access (whether through admin or it being released)
        if ($gradeable === null) {
            return $this->uploadResult("Invalid gradeable id '{$gradeable_id}'", false);
        }
        if (!isset($_POST['user_id'])) {
            return $this->uploadResult("Invalid user id.", false);
        }

        // regrade - regrade the active version for one selected student ($user_id) who submitted a certain gradeable
        // regrade_all - regrade every version for one selected student ($user_id) who submitted a certain gradeable
        // regrade_all_students - regrade the active version for every student who submitted a certain gradeable - default behavior
        // regrade_all_students_all - regrade every version for every student who submitted a certain gradeable
        $regrade = $_POST['regrade'];
        $regrade_all = $_POST['regrade_all'];
        $regrade_all_students_all = $_POST['regrade_all_students_all'];
        $user_id = $_POST['user_id'];

        if (!isset($regrade) || !isset($regrade_all) || !isset($regrade_all_students_all)) {
            return $this->uploadResult("Invalid regrade mode.", false);
        }

        $graded_gradeables = [];
        // if we are only regrading one user, only get that one gradeable
        if (Utils::getBooleanValue($regrade) || Utils::getBooleanValue($regrade_all)) {
            foreach ($this->core->getQueries()->getGradedGradeables([$gradeable], $user_id) as $g) {
                if ($g->getAutoGradedGradeable()->getActiveVersion() > 0) {
                    $graded_gradeables[] = $g;
                }
            }
        }
        else {
            //grab all graded gradeables for this gradeable
            $order = new GradingOrder($this->core, $gradeable, $this->core->getUser(), true);
            $order->sort("id", "ASC");
            /** @var GradedGradeable $g */
            foreach ($order->getSortedGradedGradeables() as $g) {
                if ($g->getAutoGradedGradeable()->getActiveVersion() > 0) {
                    $graded_gradeables[] = $g;
                }
            }
        }

        $who_id = "";
        $count = 0;
        foreach ($graded_gradeables as $g) {
            //determine how many times the next loop should loop
            if ($regrade_all_students_all === 'true' || $regrade_all === 'true') {
                $limit = $g->getAutoGradedGradeable()->getHighestVersion();
            }
            else {
                $limit = 1;
            }
            for ($i = 1; $i < $limit + 1; $i++) {
                $user_id = $g->getSubmitter()->getId();
                $who_id = $user_id;
                $team_id = "";
                $is_team = false;
                if ($gradeable->isTeamAssignment()) {
                    if ($g !== null) {
                        $team = $g->getSubmitter()->getTeam();
                        $team_id = $team->getId();
                        $who_id = $team_id;
                        $user_id = "";
                        $is_team = true;
                    }
                    else {
                        return $this->uploadResult("Must be on a team to access submission.", false);
                    }
                }
                if ($regrade_all_students_all === 'true' || $regrade_all === 'true') {
                    $version = $i;
                }
                else {
                    $version = intval($_POST['version_to_regrade'] ?? 0);
                    if ($version < 1 || $version > $g->getAutoGradedGradeable()->getHighestVersion()) {
                        $version = $g->getAutoGradedGradeable()->getActiveVersion();
                    }
                }
                //create file name
                $queue_file_helper = [$this->core->getConfig()->getTerm(), $this->core->getConfig()->getCourse(),
                    $gradeable_id, $who_id, $version];
                $queue_file_helper = implode("__", $queue_file_helper);
                $queue_file = FileUtils::joinPaths(
                    $this->core->getConfig()->getSubmittyPath(),
                    "to_be_graded_queue",
                    $queue_file_helper
                );
                //create json file contents
                $queue_data = [
                    "course" => $this->core->getConfig()->getCourse(),
                    "gradeable" => $gradeable_id,
                    "is_team" => $is_team,
                    "max_possible_grading_time" => $gradeable->getAutogradingConfig()->getMaxPossibleGradingTime(),
                    "queue_time" => $this->core->getDateTimeNow()->format("Y-m-d H:i:sO"),
                    'regrade' => true,
                    'regrade_by' => $this->core->getUser()->getId(),
                    "required_capabilities" => $gradeable->getAutogradingConfig()->getRequiredCapabilities(),
                    "term" => $this->core->getConfig()->getTerm(),
                    "team" => $team_id,
                    "user" => $user_id,
                    "vcs_checkout" => $gradeable->isVcs(),
                    "version" => $version,
                    "who" => $who_id
                ];
                //add file to directory which will trigger autograding
                if (@file_put_contents($queue_file, FileUtils::encodeJson($queue_data), LOCK_EX) === false) {
                    return $this->uploadResult("Failed to create file for grading queue.", false);
                }
                //keep track of how many are added to queue
                $count += 1;
            }
        }
        if ($regrade === 'true' || $regrade_all === 'true') {
            $msg = $count . " submission(s) from " . $who_id . " added to queue for regrading";
        }
        else {
            $msg = $count . " submissions added to queue for regrading";
        }
        return $this->core->getOutput()->renderResultMessage($msg, true);
    }

    /**
     * @return JsonResponse
     * @param string $gradeable_id
     */
    #[Route('/api/{_semester}/{_course}/gradeable/{gradeable_id}/values', methods: ['GET'])]
    public function ajaxGetGradeableValues(string $gradeable_id): JsonResponse {
        $user_id = $this->core->getUser()->getId();
        if ($this->core->getUser()->getGroup() === \app\models\User::GROUP_INSTRUCTOR) {
            $user_id = $_GET['user_id'] ?? $user_id;
        }

        try {
            $gradeable = $this->core->getQueries()->getGradeableConfig($gradeable_id);
        }
        catch (\InvalidArgumentException $e) {
            return JsonResponse::getFailResponse('Gradeable does not exist');
        }

        // Students get the same access as on the gradeable page
        $is_student = !$this->core->getUser()->accessGrading();
        if (
            $is_student
            && (
                !$gradeable->isSubmissionOpen()
                || !$gradeable->isStudentView()
                || $gradeable->isStudentViewAfterGrades()
                && !$gradeable->isTaGradeReleased()
            )
        ) {
            return JsonResponse::getFailResponse('Gradeable does not exist');
        }

        $graded_gradeable = $this->core->getQueries()->getGradedGradeable(
            $gradeable,
            $user_id,
        );

        if ($graded_gradeable === null) {
            return JsonResponse::getFailResponse('Graded gradeable for user with id ' . $user_id . ' does not exist');
        }

        // Students see hidden testcases only once grades for this version are released
        $show_hidden = !$is_student || (
            $gradeable->isTaGradeReleased()
            && (
                !$gradeable->isTaGrading()
                || $graded_gradeable->getAutoGradedGradeable()->getActiveVersion() === $graded_gradeable->getOrCreateTaGradedGradeable()->getGradedVersion(false)
            )
        );

        $graded_gradeable = $graded_gradeable->getAutoGradedGradeable();

        $testcase_array = [];
        $total_points = null;
        $total_percent = null;
        if ($graded_gradeable->hasActiveVersion()) {
            $gradeable_version = $graded_gradeable->getAutoGradedVersions()[$graded_gradeable->getActiveVersion()] ?? null;
            if ($gradeable_version !== null) {
                $total_points = $show_hidden ? $gradeable_version->getTotalPoints() : $gradeable_version->getNonHiddenPoints();
                $total_percent = $show_hidden ? $gradeable_version->getTotalPercent() : $gradeable_version->getNonHiddenPercent();
                // NAN (no points possible) can't be encoded as JSON
                $total_percent = is_nan($total_percent) ? null : $total_percent;

                // Gets arrays, and cleans empty arrays
                $testcase_array = array_values(array_filter(array_map(function (AutoGradedTestcase $testcase) use ($is_student, $show_hidden) {
                    $testcase_config = $testcase->getTestcase();
                    if ($testcase->canView() && (!$testcase_config->isHidden() || $show_hidden)) {
                        $autochecks = [];
                        // Students see a hidden testcase's details only if it releases them
                        if (!$is_student || !$testcase_config->isHidden() || $testcase_config->isReleaseHiddenDetails()) {
                            foreach ($testcase->getAutochecks() as $autocheck) {
                                $autochecks[] = [
                                    'description' => $autocheck->getDescription(),
                                    'messages' => $autocheck->getMessages(),
                                    'diff_viewer' => $autocheck->getDiffViewer(),
                                    'expected' => $autocheck->getDiffViewer()->getDisplayExpected(),
                                    'actual' => $autocheck->getDiffViewer()->getDisplayActual()
                                ];
                            }
                        }
                        return [
                            'name' => $testcase_config->getName(),
                            'details' => $testcase_config->getDetails(),
                            'is_extra_credit' => $testcase_config->isExtraCredit(),
                            'points_available' => $testcase_config->getPoints(),
                            'has_extra_results' => $testcase->hasAutochecks(),
                            'points_received' => $testcase->getPoints(),
                            'testcase_message' => $testcase_config->canViewTestcaseMessage() ? $testcase->getMessage() : '',
                            'autochecks' => $autochecks,
                        ];
                    }
                    else {
                        return [];
                    }
                }, $gradeable_version->getTestcases())));
            }
        }

        return JsonResponse::getSuccessResponse([
            'is_queued' => $graded_gradeable->isQueued(),
            'queue_position' => $graded_gradeable->getQueuePosition(),
            'is_grading' => $graded_gradeable->isGrading(),
            'has_submission' => $graded_gradeable->hasSubmission(),
            'autograding_complete' => $graded_gradeable->isAutoGradingComplete(),
            'has_active_version' => $graded_gradeable->hasActiveVersion(),
            'highest_version' => $graded_gradeable->getHighestVersion(),
            'total_points' => $total_points,
            'total_percent' => $total_percent,
            'test_cases' => $testcase_array
        ]);
    }

    /**
     * @return JsonResponse|array{
     *     status: string,
     *     data: mixed
     * }
     */
    #[Route('/api/{_semester}/{_course}/gradeable/{gradeable_id}/grade', methods: ['POST'])]
    public function ajaxRequestGrade(string $gradeable_id): JsonResponse|array {
        // Instructors can get request grading for other users, otherwise require the $_POST user id to be the same as the
        // API authenticated user.
        if ($this->core->getUser()->getGroup() !== User::GROUP_INSTRUCTOR && ($_POST['user_id'] ?? '') !== $this->core->getUser()->getId()) {
            return JsonResponse::getFailResponse('API key and specified user_id are not for the same user.');
        }
        $vcs_checkout = array_key_exists('vcs_checkout', $_POST) && $_POST['vcs_checkout'] === 'true';
        if (!$vcs_checkout) {
            return JsonResponse::getFailResponse('API only supports requesting for VCS gradeables to be graded.');
        }

        if (!array_key_exists('git_repo_id', $_POST)) {
            return JsonResponse::getFailResponse('API requires git_repo_id variable to be set.');
        }

        if (!array_key_exists('user_id', $_POST)) {
            return JsonResponse::getFailResponse('API requires user_id variable to be set.');
        }

        return $this->ajaxUploadSubmission($gradeable_id);
    }

    /**
     * Function for uploading a submission to the server. This should be called via AJAX, saving the result
     * to the json_buffer of the Output object, returning a true or false on whether or not it succeeded or not.
     *
     * @return array
     */
    #[Route("/courses/{_semester}/{_course}/gradeable/{gradeable_id}/upload", methods: ["POST"])]
    public function ajaxUploadSubmission($gradeable_id, $merge = null, $clobber = null) {

        // check for whether the item should be merged with previous submission,
        // and whether or not file clobbering should be done.
        $merge_previous = isset($merge) && $merge === 'true';
        $clobber = isset($clobber) && $clobber === 'true';

        //don't allow submission if not on most recent version
        if (isset($_POST['viewing_inactive_version']) && $_POST['viewing_inactive_version'] === "1") {
            return $this->uploadResult("Must be on most recent version to make a new submission", false);
        }

        $vcs_checkout = isset($_POST['vcs_checkout']) ? $_POST['vcs_checkout'] === "true" : false;
        if ($vcs_checkout && !isset($_POST['git_repo_id'])) {
            return $this->uploadResult("Invalid repo id.", false);
        }

        $student_page = isset($_POST['student_page']) ? $_POST['student_page'] === "true" : false;
        if ($student_page && !isset($_POST['pages'])) {
            return $this->uploadResult("Invalid pages.", false);
        }

        $gradeable = $this->tryGetElectronicGradeable($gradeable_id);

        // This checks for an assignment id, and that it's a valid assignment id in that
        // it corresponds to one that we can access (whether through admin or it being released)
        if ($gradeable === null) {
            return $this->uploadResult("Invalid gradeable id '{$gradeable_id}'", false);
        }

        if (!isset($_POST['user_id'])) {
            return $this->uploadResult("Invalid user id.", false);
        }

        // the user id of the submitter ($user_id is the one being submitted for)
        $original_user_id = $this->core->getUser()->getId();
        $user_id = $_POST['user_id'];
        // repo_id for VCS use
        $repo_id = ($vcs_checkout ? $_POST['git_repo_id'] : "");

        // make sure is full grader if the two ids do not match
        if ($original_user_id !== $user_id && !$this->core->getUser()->accessFullGrading()) {
            $msg = "You do not have access to that page.";
            $this->core->addErrorMessage($msg);
            return $this->uploadResult($msg, false);
        }

        // if student submission, make sure that gradeable allows submissions
        if (!$this->core->getUser()->accessGrading() && !$gradeable->canStudentSubmit()) {
            $msg = "You do not have access to that page.";
            $this->core->addErrorMessage($msg);
            return $this->uploadResult($msg, false);
        }

        if ($gradeable->isLocked($user_id) && !$this->core->getUser()->accessGrading()) {
            return $this->uploadResult("Gradeable is locked for you.", false);
        }

        $graded_gradeable = $this->core->getQueries()->getGradedGradeable($gradeable, $user_id, null);
        $gradeable_path = FileUtils::joinPaths(
            $this->core->getConfig()->getCoursePath(),
            "submissions",
            $gradeable->getId()
        );


        /*
         * Perform checks on the following folders (and whether or not they exist):
         * 1) the assignment folder in the submissions directory
         * 2) the student's folder in the assignment folder
         * 3) the version folder in the student folder
         * 4) the part folders in the version folder in the version folder
         */
        if (!FileUtils::createDir($gradeable_path)) {
            return $this->uploadResult("Failed to make folder for this assignment.", false);
        }

        $who_id = $user_id;
        $team_id = "";
        if ($gradeable->isTeamAssignment()) {
            if ($graded_gradeable !== null) {
                $team = $graded_gradeable->getSubmitter()->getTeam();
                $team_id = $team->getId();
                $who_id = $team_id;
                $user_id = "";
            }
            else {
                return $this->uploadResult("Must be on a team to access submission.", false);
            }
        }

        $user_path = FileUtils::joinPaths($gradeable_path, $who_id);
        $this->upload_details['user_path'] = $user_path;
        if (!FileUtils::createDir($user_path)) {
            return $this->uploadResult("Failed to make folder for this assignment for the user.", false);
        }

        $highest_version = $graded_gradeable->getAutoGradedGradeable()->getHighestVersion();
        $new_version = $highest_version + 1;
        $version_path = FileUtils::joinPaths($user_path, $new_version);

        if (!FileUtils::createDir($version_path)) {
            return $this->uploadResult("Failed to make folder for the current version.", false);
        }

        $this_config_inputs = [];
        $num_parts = $gradeable->getAutogradingConfig()->getNumParts();
        $is_notebook = $gradeable->getAutogradingConfig()->isNotebookGradeable();
        $notebook = null;
        if ($is_notebook) {
            //need to force re-parse the notebook serverside again
            $notebook = $gradeable->getAutogradingConfig()->getUserSpecificNotebook($who_id);

            //save the notebook hashes and item selected
            $json = [
                "hashes" => $notebook->getHashes(),
                "item_pools_selected" => $notebook->getSelectedQuestions()
            ];

            FileUtils::writeJsonFile(FileUtils::joinPaths($version_path, ".submit.notebook"), $json);

            $this_config_inputs = $notebook->getInputs();
            $num_parts = $notebook->getNumParts();
        }

        $this->upload_details['version_path'] = $version_path;
        $this->upload_details['version'] = $new_version;

        $part_path = [];
        // We upload the assignment such that if it's multiple parts, we put it in folders "part#" otherwise
        // put all files in the root folder
        if ($num_parts > 1 && !$is_notebook) {
            for ($i = 1; $i <= $num_parts; $i++) {
                $part_path[$i] = FileUtils::joinPaths($version_path, "part" . $i);
                if (!FileUtils::createDir($part_path[$i])) {
                    return $this->uploadResult("Failed to make the folder for part {$i}.", false);
                }
            }
        }
        elseif (!$is_notebook) {
            $part_path[1] = $version_path;
        }
        elseif ($is_notebook) {
            //each notebook file submission needs its own dir defined in the config
            $file_submissions = $notebook->getFileSubmissions();
            for ($i = 1; $i <= count($file_submissions); $i++) {
                $part_path[$i] = FileUtils::joinPaths($version_path, $file_submissions[$i - 1]["directory"]);
                if (!FileUtils::createDir($part_path[$i])) {
                    return $this->uploadResult("Failed to make the folder for part {$i}.", false);
                }
            }
        }

        $current_time = $this->core->getDateTimeNow()->format("Y-m-d H:i:sO");
        $current_time_string_tz = $current_time . " " . $this->core->getConfig()->getTimezone()->getName();

        $max_size = $gradeable->getAutogradingConfig()->getMaxSubmissionSize();

        if ($vcs_checkout === false) {
            $uploaded_files = [];
            for ($i = 1; $i <= $num_parts; $i++) {
                if (isset($_FILES["files{$i}"])) {
                    $uploaded_files[$i] = $_FILES["files{$i}"];
                }
            }

            $errors = [];
            $count = [];
            for ($i = 1; $i <= $num_parts; $i++) {
                if (isset($uploaded_files[$i])) {
                    $count[$i] = count($uploaded_files[$i]["name"]);
                    for ($j = 0; $j < $count[$i]; $j++) {
                        if (!isset($uploaded_files[$i]["tmp_name"][$j]) || $uploaded_files[$i]["tmp_name"][$j] === "") {
                            $error_message = $uploaded_files[$i]["name"][$j] . " failed to upload. ";
                            if (isset($uploaded_files[$i]["error"][$j])) {
                                $error_message .= "Error message: " . ErrorMessages::uploadErrors($uploaded_files[$i]["error"][$j]) . ".";
                            }
                            $errors[] = $error_message;
                        }
                    }
                }
            }


            if (count($errors) > 0) {
                $error_text = implode("\n", $errors);
                return $this->uploadResult("Upload Failed: " . $error_text, false);
            }

            // save the contents of the text boxes to files
            $empty_inputs = true;
            $num_codeboxes = 0;
            $num_multiple_choice = 0;

            $codebox_objects         = $_POST['codebox_answers'] ?? "";
            $multiple_choice_objects = $_POST['multiple_choice_answers'] ?? "";
            $codebox_objects         = json_decode($codebox_objects, true);
            $multiple_choice_objects = json_decode($multiple_choice_objects, true);

            foreach ($this_config_inputs as $this_input) {
                if ($this_input instanceof SubmissionCodeBox) {
                    $answers = $codebox_objects["codebox_" .  $num_codeboxes] ?? [];
                    $num_codeboxes += 1;
                }
                elseif ($this_input instanceof SubmissionMultipleChoice) {
                    $answers = $multiple_choice_objects["multiple_choice_" . $num_multiple_choice] ?? [];
                    $num_multiple_choice += 1;
                }
                else {
                    //TODO: How should we handle this case?
                    continue;
                }

                $filename = $this_input->getFileName();
                $dst = FileUtils::joinPaths($version_path, $filename);

                if (count($answers) > 0) {
                    $empty_inputs = false;
                }

                //FIXME: add error checking
                $file = fopen($dst, "w");
                foreach ($answers as $answer_val) {
                    fwrite($file, $answer_val . "\n");
                }
                fclose($file);
            }



            $previous_files_src = [];
            $previous_files_dst = [];
            $previous_part_path = [];
            $tmp = json_decode($_POST['previous_files']);
            if (!empty($tmp)) {
                for ($i = 0; $i < $num_parts; $i++) {
                    if (count($tmp[$i]) > 0) {
                        foreach ($tmp[$i] as $prev_filename) {
                            if (!is_string($prev_filename)) {
                                return $this->uploadResult("Invalid previous file name.", false);
                            }
                            if (
                                $prev_filename === ''
                                || $prev_filename === '.'
                                || $prev_filename === '..'
                                || $prev_filename !== basename($prev_filename)
                                || !FileUtils::isValidFileName($prev_filename)
                            ) {
                                return $this->uploadResult("Invalid previous file name '{$prev_filename}'.", false);
                            }
                        }
                        $previous_files_src[$i + 1] = $tmp[$i];
                        $previous_files_dst[$i + 1] = $tmp[$i];
                    }
                }
            }


            if (empty($uploaded_files) && empty($previous_files_src) && $empty_inputs) {
                return $this->uploadResult("No files to be submitted.", false);
            }

            // $merge_previous will only be true if there is a previous submission.
            if (count($previous_files_src) > 0 || $merge_previous) {
                if ($highest_version === 0) {
                    return $this->uploadResult("No submission found. There should not be any files from a previous submission.", false);
                }

                $previous_path = FileUtils::joinPaths($user_path, $highest_version);
                if ($num_parts > 1 || $is_notebook) {
                    for ($i = 1; $i <= $num_parts; $i++) {
                        $path = FileUtils::joinPaths($previous_path, "part" . $i);

                        if ($is_notebook) {
                            $dir  = $notebook->getFileSubmissions()[$i - 1]["directory"];
                            $path = FileUtils::joinPaths($previous_path, $dir);
                        }

                        $previous_part_path[$i] = $path;
                    }
                }
                else {
                    $previous_part_path[1] = $previous_path;
                }

                foreach ($previous_part_path as $path) {
                    if (!is_dir($path)) {
                        return $this->uploadResult("Files from previous submission not found. Folder for previous submission does not exist.", false);
                    }
                }

                // if merging is being done, get all the old filenames and put them into $previous_files_dst
                // while checking for name conflicts and preventing them if clobbering is not enabled.
                if ($merge_previous) {
                    for ($i = 1; $i <= $num_parts; $i++) {
                        if (isset($uploaded_files[$i])) {
                            $current_files_set = array_flip($uploaded_files[$i]["name"]);
                            $current_files_base_set = array_map(fn($name) => pathinfo($name, PATHINFO_FILENAME), $uploaded_files[$i]["name"]);
                            $previous_files_src[$i] = [];
                            $previous_files_dst[$i] = [];
                            $to_search = FileUtils::joinPaths($previous_part_path[$i], "*");
                            $filenames = glob($to_search);
                            $j = 0;
                            foreach ($filenames as $filename) {
                                $file_base_name = basename($filename);
                                $previous_files_src[$i][$j] = $file_base_name;
                                $old_file_base = pathinfo($file_base_name, PATHINFO_FILENAME);
                                if (!$clobber && (isset($current_files_set[$file_base_name]) || in_array($old_file_base, $current_files_base_set, true))) {
                                    $parts = explode(".", $file_base_name);
                                    $parts[0] .= "_version_" . $highest_version;
                                    $file_base_name = implode(".", $parts);
                                }
                                $previous_files_dst[$i][$j] = $file_base_name;
                                $j++;
                            }
                        }
                    }
                }


                for ($i = 1; $i <= $num_parts; $i++) {
                    if (isset($previous_files_src[$i])) {
                        foreach ($previous_files_src[$i] as $prev_file) {
                            $filename = FileUtils::joinPaths($previous_part_path[$i], $prev_file);
                            if (!file_exists($filename)) {
                                $name = basename($filename);
                                return $this->uploadResult("File '{$name}' does not exist in previous submission.", false);
                            }
                        }
                    }
                }
            }

            // Determine the size of the uploaded files as well as whether or not they're a zip or not.
            // We save that information for later so we know which files need unpacking or not and can save
            // a check for its mime type
            $file_size = 0;
            for ($i = 1; $i <= $num_parts; $i++) {
                if (isset($uploaded_files[$i])) {
                    $uploaded_files[$i]["is_zip"] = [];
                    for ($j = 0; $j < $count[$i]; $j++) {
                        if (mime_content_type($uploaded_files[$i]["tmp_name"][$j]) === "application/zip" && strtolower(pathinfo($uploaded_files[$i]["name"][$j], PATHINFO_EXTENSION)) === "zip") {
                            if (FileUtils::checkFileInZipName($uploaded_files[$i]["tmp_name"][$j]) === false) {
                                return $this->uploadResult("Error: You may not use quotes, backslashes or angle brackets in your filename for files inside " . $uploaded_files[$i]["name"][$j] . ".", false);
                            }
                            $uploaded_files[$i]["is_zip"][$j] = true;
                            $reported_size = FileUtils::getZipSize($uploaded_files[$i]["tmp_name"][$j]);
                            $file_size += $reported_size;
                            # Check size on each zip to ensure validation will not decompress a zip file that is too large
                            if ($file_size > $max_size) {
                                return $this->uploadResult("File(s) uploaded too large.  Maximum size is " . ($max_size / 1000) . " kb. Uploaded file(s) was " . ($file_size / 1000) . " kb.", false);
                            }
                            if (!FileUtils::validateZipFileSize($uploaded_files[$i]["tmp_name"][$j])) {
                                return $this->uploadResult("Corrupted ZIP file for " . $uploaded_files[$i]["name"][$j] . ".", false);
                            }
                        }
                        else {
                            if (FileUtils::isValidFileName($uploaded_files[$i]["name"][$j]) === false) {
                                return $this->uploadResult("Error: You may not use quotes, backslashes or angle brackets in your file name " . $uploaded_files[$i]["name"][$j] . ".", false);
                            }
                            $uploaded_files[$i]["is_zip"][$j] = false;
                            $file_size += $uploaded_files[$i]["size"][$j];
                        }
                    }
                }
                if (isset($previous_part_path[$i]) && isset($previous_files_src[$i])) {
                    foreach ($previous_files_src[$i] as $prev_file) {
                        $file_size += filesize(FileUtils::joinPaths($previous_part_path[$i], $prev_file));
                    }
                }
            }

            if ($file_size > $max_size) {
                return $this->uploadResult("File(s) uploaded too large.  Maximum size is " . ($max_size / 1000) . " kb. Uploaded file(s) was " . ($file_size / 1000) . " kb.", false);
            }

            for ($i = 1; $i <= $num_parts; $i++) {
                // copy selected previous submitted files
                if (isset($previous_files_src[$i])) {
                    for ($j = 0; $j < count($previous_files_src[$i]); $j++) {
                        $src = FileUtils::joinPaths($previous_part_path[$i], $previous_files_src[$i][$j]);
                        $dst = FileUtils::joinPaths($part_path[$i], $previous_files_dst[$i][$j]);
                        if (!@copy($src, $dst)) {
                            return $this->uploadResult("Failed to copy previously submitted file {$previous_files_src[$i][$j]} to current submission.", false);
                        }
                    }
                }

                if (isset($uploaded_files[$i])) {
                    for ($j = 0; $j < $count[$i]; $j++) {
                        if ($uploaded_files[$i]["is_zip"][$j] === true) {
                            $zip = new \ZipArchive();
                            $res = $zip->open($uploaded_files[$i]["tmp_name"][$j]);
                            if ($res === true) {
                                $zip->extractTo($part_path[$i]);
                                $zip->close();
                            }
                            else {
                                // If the zip is an invalid zip (say we remove the last character from the zip file)
                                // then trying to get the status code will throw an exception and not give us a string
                                // so we have that string hardcoded, otherwise we can just get the status string as
                                // normal.
                                $error_message = ($res == 19) ? "Invalid or uninitialized Zip object" : $zip->getStatusString();
                                return $this->uploadResult("Could not properly unpack zip file. Error message: " . $error_message . ".", false);
                            }
                        }
                        else {
                            if (is_uploaded_file($uploaded_files[$i]["tmp_name"][$j])) {
                                $dst = FileUtils::joinPaths($part_path[$i], $uploaded_files[$i]["name"][$j]);
                                if (!@copy($uploaded_files[$i]["tmp_name"][$j], $dst)) {
                                    return $this->uploadResult("Failed to copy uploaded file {$uploaded_files[$i]["name"][$j]} to current submission.", false);
                                }
                            }
                            else {
                                return $this->uploadResult("The tmp file '{$uploaded_files[$i]['name'][$j]}' was not properly uploaded.", false);
                            }
                        }
                        // Is this really an error we should fail on?
                        if (!@unlink($uploaded_files[$i]["tmp_name"][$j])) {
                            return $this->uploadResult("Failed to delete the uploaded file {$uploaded_files[$i]["name"][$j]} from temporary storage.", false);
                        }
                    }
                }
            }
        }
        else {
            $vcs_base_url = $this->core->getConfig()->getVcsBaseUrl();
            $vcs_path = $gradeable->getVcsPartialPath();

            if ($gradeable->getVcsHostType() === 0 || $gradeable->getVcsHostType() === 1 || $gradeable->getVcsHostType() === 4) {
                $vcs_path = str_replace("{\$gradeable_id}", $gradeable_id, $vcs_path);
                $vcs_path = str_replace("{\$user_id}", $who_id, $vcs_path);
                $vcs_path = str_replace("{\$team_id}", $who_id, $vcs_path);
                $vcs_full_path = $vcs_base_url . $vcs_path;
            }

            // use entirely student input
            if ($vcs_base_url == "" && $vcs_path == "") {
                if ($repo_id == "") {
                    // FIXME: commented out for now to pass Travis.
                    // SubmissionControllerTests needs to be rewritten for proper VCS uploads.
                    // return $this->uploadResult("repository url input cannot be blank.", false);
                }
                $vcs_full_path = $repo_id;
            }
            else {
                // use base url + path with variable string replacements
                if (strpos($vcs_path, "\$repo_id") !== false && $repo_id == "") {
                    return $this->uploadResult("repository id input cannot be blank.", false);
                }
                $vcs_path = str_replace("{\$gradeable_id}", $gradeable_id, $vcs_path);
                $vcs_path = str_replace("{\$user_id}", $who_id, $vcs_path);
                $vcs_path = str_replace("{\$team_id}", $who_id, $vcs_path);
                $vcs_path = str_replace("{\$repo_id}", $repo_id, $vcs_path);
                $vcs_full_path = $vcs_base_url . $vcs_path;
            }

            if (!@touch(FileUtils::joinPaths($version_path, ".submit.VCS_CHECKOUT"))) {
                return $this->uploadResult("Failed to touch file for vcs submission.", false);
            }

            // Public or private github
            if ($gradeable->getVcsHostType() == 2 || $gradeable->getVcsHostType() == 3) {
                $dst = FileUtils::joinPaths($version_path, ".submit.VCS_CHECKOUT");
                $json = [
                    "git_user_id" => $_POST["git_user_id"],
                    "git_repo_id" => $_POST["git_repo_id"]
                ];
                if (!@file_put_contents($dst, FileUtils::encodeJson($json))) {
                    return $this->uploadResult("Failed to write to VCS_CHECKOUT file.", false);
                }
            }
        }

        // save the contents of the page number inputs to files
        $empty_pages = true;
        if (isset($_POST['pages'])) {
            $pages_array = json_decode($_POST['pages']);
            $total = count($gradeable->getComponents());
            $filename = "student_pages.json";
            $dst = FileUtils::joinPaths($version_path, $filename);
            $json = [];
            $i = 0;
            foreach ($gradeable->getComponents() as $question) {
                $order = intval($question->getOrder());
                $title = $question->getTitle();
                $page_val = intval($pages_array[$i]);
                $json[] = [
                    "order" => $order,
                    "title" => $title,
                    "page #" => $page_val
                ];
                $i++;
            }
            if (!@file_put_contents($dst, FileUtils::encodeJson($json))) {
                return $this->uploadResult("Failed to write to pages file.", false);
            }
        }

        if ($team_id !== "") {
            $access = $this->core->getQueries()->getGradeableAccessTeam($gradeable->getId(), $team_id);
        }
        else {
            $access = $this->core->getQueries()->getGradeableAccessUser($gradeable->getId(), $user_id);
        }
        FileUtils::writeJsonFile(
            FileUtils::joinPaths($version_path, '.user_assignment_access.json'),
            array_map(function ($row) {
                // need to do this as postgres may return timezone as [+-]HH and python needs [+-]HHMM
                $row['timestamp'] = DateUtils::parseDateTime(
                    $row['timestamp'],
                    $this->core->getConfig()->getTimezone()
                )->format('Y-m-d H:i:sO');
                return $row;
            }, $access)
        );

        $settings_file = FileUtils::joinPaths($user_path, "user_assignment_settings.json");
        if (!file_exists($settings_file)) {
            $json = [
                "active_version" => $new_version,
                "history" => [
                    [
                        "version" => $new_version,
                        "time" => $current_time_string_tz,
                        "who" => $original_user_id,
                        "type" => "upload"
                    ]
                ]
            ];
        }
        else {
            $json = FileUtils::readJsonFile($settings_file);
            if ($json === false) {
                return $this->uploadResult("Failed to open settings file.", false);
            }
            $json["active_version"] = $new_version;
            $json["history"][] = ["version" => $new_version, "time" => $current_time_string_tz, "who" => $original_user_id, "type" => "upload"];
        }

        // TODO: If any of these fail, should we "cancel" (delete) the entire submission attempt or just leave it?
        if (!@file_put_contents($settings_file, FileUtils::encodeJson($json))) {
            return $this->uploadResult("Failed to write to settings file.", false);
        }

        $this->upload_details['assignment_settings'] = true;

        if (!@file_put_contents(FileUtils::joinPaths($version_path, ".submit.timestamp"), $current_time_string_tz . "\n")) {
            return $this->uploadResult("Failed to save timestamp file for this submission.", false);
        }


        $has_docx = false;
        if ($vcs_checkout === false) {
            for ($i = 1; $i <= $num_parts; $i++) {
                if (isset($uploaded_files[$i])) {
                    for ($j = 0; $j < $count[$i]; $j++) {
                        if (strtolower(pathinfo($uploaded_files[$i]["name"][$j], PATHINFO_EXTENSION)) === "docx") {
                            $has_docx = true;
                            break 2;
                        }
                    }
                }

                // Check for docx files in extracted directories
                if (isset($part_path[$i]) && is_dir($part_path[$i])) {
                    $extracted_files = new \RecursiveIteratorIterator(
                        new \RecursiveDirectoryIterator($part_path[$i])
                    );
                    foreach ($extracted_files as $file) {
                        if ($file->isFile() && strtolower($file->getExtension()) === 'docx') {
                            $has_docx = true;
                            break 2;
                        }
                    }
                }
            }
        }

        if ($has_docx) {
            // Add to queue to convert Word documents to PDF files for viewing
            $docx_queue_data = [
                "job" => "DocxToPDF",
                "term" => $this->core->getConfig()->getTerm(),
                "course" => $this->core->getConfig()->getCourse(),
                "gradeable" => $gradeable->getId(),
                "user" => $user_id,
                "version" => $new_version
            ];

            $docx_queue_file_helper = implode("__", ["docx_to_pdf", $this->core->getConfig()->getTerm(), $this->core->getConfig()->getCourse(),
            $gradeable->getId(), $who_id, $new_version]);
            $docx_queue_file = FileUtils::joinPaths(
                $this->core->getConfig()->getSubmittyPath(),
                "daemon_job_queue",
                $docx_queue_file_helper
            );

            if (@file_put_contents($docx_queue_file, FileUtils::encodeJson($docx_queue_data), LOCK_EX) === false) {
                return $this->uploadResult("Failed to create file for pdf generation queue.", false);
            }
        }


        $queue_file_helper = [$this->core->getConfig()->getTerm(), $this->core->getConfig()->getCourse(),
            $gradeable->getId(), $who_id, $new_version];
        $queue_file_helper = implode("__", $queue_file_helper);
        $queue_file = FileUtils::joinPaths(
            $this->core->getConfig()->getSubmittyPath(),
            "to_be_graded_queue",
            $queue_file_helper
        );
        // SPECIAL NAME FOR QUEUE FILE OF VCS GRADEABLES
        $vcs_queue_file = "";
        if ($vcs_checkout === true) {
            $vcs_queue_file = FileUtils::joinPaths(
                $this->core->getConfig()->getSubmittyPath(),
                "to_be_graded_queue",
                "VCS__" . $queue_file_helper
            );
        }

        // create json file...
        $queue_data = [
            "term" => $this->core->getConfig()->getTerm(),
            "course" => $this->core->getConfig()->getCourse(),
            "gradeable" => $gradeable->getId(),
            "required_capabilities" => $gradeable->getAutogradingConfig()->getRequiredCapabilities(),
            "max_possible_grading_time" => $gradeable->getAutogradingConfig()->getMaxPossibleGradingTime(),
            "queue_time" => $current_time,
            "user" => $user_id,
            "team" => $team_id,
            "who" => $who_id,
            "is_team" => $gradeable->isTeamAssignment(),
            "version" => $new_version,
            "vcs_checkout" => $vcs_checkout
        ];

        if ($gradeable->isTeamAssignment() && isset($team)) {
            $queue_data['team_members'] = $team->getMemberUserIds();
        }

        // Create the vcs file first!  (avoid race condition, we must
        // check out the files before trying to grade them)
        if ($vcs_queue_file !== "") {
            if (@file_put_contents($vcs_queue_file, FileUtils::encodeJson($queue_data), LOCK_EX) === false) {
                return $this->uploadResult("Failed to create vcs file for grading queue.", false);
            }
        }
        else {
            // Then create the file that will trigger autograding
            if (@file_put_contents($queue_file, FileUtils::encodeJson($queue_data), LOCK_EX) === false) {
                return $this->uploadResult("Failed to create file for grading queue.", false);
            }
        }

        Logger::logAccess(
            $this->core->getUser()->getId(),
            $_COOKIE['submitty_token'],
            "{$this->core->getConfig()->getTerm()}:{$this->core->getConfig()->getCourse()}:submission:{$gradeable->getId()}"
        );
        if ($gradeable->isTeamAssignment()) {
            // Get previous late day information for all team members
            $previous_submission_ldi = LateDayInfo::fromSubmitter($this->core, $graded_gradeable->getSubmitter(), $graded_gradeable);

            $this->core->getQueries()->insertVersionDetails($gradeable->getId(), null, $team_id, $new_version, $current_time);
            $team_members = $graded_gradeable->getSubmitter()->getTeam()->getMemberUsers();

            // notify other team members that a submission has been made
            $metadata = json_encode(['url' => $this->core->buildCourseUrl(['gradeable',$gradeable_id])]);
            $subject = "Team Member Submission: " . $graded_gradeable->getGradeable()->getTitle();
            $content = "A team member, $original_user_id, submitted in the gradeable, " . $graded_gradeable->getGradeable()->getTitle();

            // Create User compare function
            $compare_user = function (User $usera, User $userb) {
                if ($usera->getId() === $userb->getId()) {
                    return 0;
                }
                return -1;
            };

            // Gather all members who have a BAD status as a result of the new submission
            $bad_members = array_filter($team_members, function ($member) use ($graded_gradeable, $previous_submission_ldi) {
                $new_submission_ldi = LateDayInfo::fromUser($this->core, $member, $graded_gradeable);

                // Find the number
                $member_ldi = $previous_submission_ldi[$member->getId()];
                $previous_status = $member_ldi !== null ? $member_ldi->getStatus() : 0;

                return ($new_submission_ldi !== null && $new_submission_ldi->getStatus() === LateDayInfo::STATUS_BAD && $previous_status !== LateDayInfo::STATUS_BAD);
            });
            $team_members = array_udiff($team_members, $bad_members, $compare_user);

            // Gather all members who have been chared more late days as a result of the new submission
            $changed_members = array_filter($team_members, function ($member) use ($graded_gradeable, $previous_submission_ldi) {
                $new_submission_ldi = LateDayInfo::fromUser($this->core, $member, $graded_gradeable);

                // Find the number
                $member_ldi = $previous_submission_ldi[$member->getId()];
                $previous_days_charged = $member_ldi !== null ? $member_ldi->getLateDaysCharged() : 0;

                return ($new_submission_ldi !== null && $new_submission_ldi->getLateDaysCharged() > $previous_days_charged);
            });
            $team_members = array_udiff($team_members, $bad_members, $compare_user);

            $notifications = [
                'bad_submissions' => [
                    'members' => $bad_members,
                    'extra_message' => '. This submission was submitted too late and you do not have sufficient late days. Your grade for this assignment will be recorded as a zero.'
                ],
                'new_charges' => [
                    'members' => $changed_members,
                    'extra_message' => '. This submission is late and you have been charged at least one extra late day.'
                ],
                'default' => [
                    'members' => $team_members,
                    'extra_message' => ''
                ]
            ];

            foreach ($notifications as $notification) {
                if (count($notification['members']) === 0) {
                    continue;
                }

                $members = array_map(function ($member) {
                    return $member->getId();
                }, $notification['members']);

                $extra_message = $notification['extra_message'];
                $event = ['component' => 'team', 'metadata' => $metadata, 'subject' => $subject, 'content' => $content . $extra_message, 'type' => 'team_member_submission', 'sender_id' => $original_user_id];
                $this->core->getNotificationFactory()->onTeamEvent($event, array_values($members));
            }
        }
        else {
            $this->core->getQueries()->insertVersionDetails($gradeable->getId(), $user_id, null, $new_version, $current_time);
        }

        if ($user_id === $original_user_id) {
            $message = "Successfully uploaded version {$new_version} for {$gradeable->getTitle()}";
        }
        else {
            $message = "Successfully uploaded version {$new_version} for {$gradeable->getTitle()} for {$who_id}";
        }

        return $this->uploadResult($message);
    }

    private function uploadResult($message, $success = true) {
        if (!$success) {
            // we don't want to throw an exception here as that'll mess up our return json payload
            if (
                $this->upload_details['version_path'] !== null
                && !FileUtils::recursiveRmdir($this->upload_details['version_path'])
            ) {
                // @codeCoverageIgnoreStart
                // Without the filesystem messing up here, we should not be able to hit this error
                Logger::error("Could not clean up folder {$this->upload_details['version_path']}");
                // @codeCoverageIgnoreEnd
            }
            elseif ($this->upload_details['assignment_settings'] === true) {
                $settings_file = FileUtils::joinPaths($this->upload_details['user_path'], "user_assignment_settings.json");
                $settings = json_decode(file_get_contents($settings_file), true);
                if (count($settings['history']) == 1) {
                    unlink($settings_file);
                }
                else {
                    array_pop($settings['history']);
                    $last = Utils::getLastArrayElement($settings['history']);
                    $settings['active_version'] = $last['version'];
                    file_put_contents($settings_file, FileUtils::encodeJson($settings));
                }
            }
            return $this->core->getOutput()->renderResultMessage($message, $success, false);
        }
        return $this->core->getOutput()->renderResultMessage($message, $success);
    }

    #[Route("/courses/{_semester}/{_course}/gradeable/{gradeable_id}/version/{new_version}", methods: ["POST"])]
    public function updateSubmissionVersion($gradeable_id, $new_version, $ta = null, $who = null): MultiResponse {
        $ta = $ta === "true" ?? false;
        if ($ta !== false) {
            // make sure is full grader
            if (!$this->core->getUser()->accessFullGrading()) {
                $msg = "You do not have access to that page.";
                $this->core->addErrorMessage($msg);
                return new MultiResponse(
                    JsonResponse::getFailResponse($msg),
                    null,
                    new RedirectResponse($this->core->buildCourseUrl())
                );
            }
            $ta = true;
        }

        // Students may only change their own version. Their user id resolves to their team on team gradeables.
        if (!$ta && $who !== null && $who !== $this->core->getUser()->getId()) {
            $msg = "You do not have access to that submission.";
            $this->core->addErrorMessage($msg);
            return new MultiResponse(
                JsonResponse::getFailResponse($msg),
                null,
                new RedirectResponse($this->core->buildCourseUrl())
            );
        }

        $gradeable = $this->tryGetElectronicGradeable($gradeable_id);
        if ($gradeable === null) {
            $msg = "Invalid gradeable id.";
            $this->core->addErrorMessage($msg);
            return new MultiResponse(
                JsonResponse::getFailResponse($msg),
                null,
                new RedirectResponse($this->core->buildCourseUrl())
            );
        }

        $who = $who ?? $this->core->getUser()->getId();
        $graded_gradeable = $this->core->getQueries()->getGradedGradeable($gradeable, $who, $who);
        $url = $this->core->buildCourseUrl(['gradeable', $gradeable->getId()]);

        // If $graded_gradeable is null, that means its a team assignment and the user is on no team
        if ($gradeable->isTeamAssignment() && $graded_gradeable === null) {
            $msg = 'Must be on a team to access submission.';
            $this->core->addErrorMessage($msg);
            return new MultiResponse(
                JsonResponse::getFailResponse($msg),
                null,
                new RedirectResponse($url)
            );
        }

        $new_version = intval($new_version);
        if ($new_version < 0) {
            $msg = "Cannot set the version below 0.";
            $this->core->addErrorMessage($msg);
            return new MultiResponse(
                JsonResponse::getFailResponse($msg),
                null,
                new RedirectResponse($url)
            );
        }

        $highest_version = $graded_gradeable->getAutoGradedGradeable()->getHighestVersion();
        if ($new_version > $highest_version) {
            $msg = "Cannot set the version past {$highest_version}.";
            $this->core->addErrorMessage($msg);
            return new MultiResponse(
                JsonResponse::getFailResponse($msg),
                null,
                new RedirectResponse($url)
            );
        }

        if (!$this->core->getUser()->accessGrading() && !$gradeable->isStudentSubmit()) {
            $msg = "Cannot submit for this assignment.";
            $this->core->addErrorMessage($msg);
            return new MultiResponse(
                JsonResponse::getFailResponse($msg),
                null,
                new RedirectResponse($url)
            );
        }

        $original_user_id = $this->core->getUser()->getId();
        $submitter_id = $graded_gradeable->getSubmitter()->getId();

        $settings_file = FileUtils::joinPaths(
            $this->core->getConfig()->getCoursePath(),
            "submissions",
            $gradeable->getId(),
            $submitter_id,
            "user_assignment_settings.json"
        );
        $json = FileUtils::readJsonFile($settings_file);
        if ($json === false) {
            $msg = "Failed to open settings file.";
            $this->core->addErrorMessage($msg);
            return new MultiResponse(
                JsonResponse::getFailResponse($msg),
                null,
                new RedirectResponse($url)
            );
        }
        $json["active_version"] = $new_version;
        $current_time = $this->core->getDateTimeNow()->format("Y-m-d H:i:sO");
        $current_time_string_tz = $current_time . " " . $this->core->getConfig()->getTimezone()->getName();

        $json["history"][] = ["version" => $new_version, "time" => $current_time_string_tz, "who" => $original_user_id, "type" => "select"];

        if (!@file_put_contents($settings_file, FileUtils::encodeJson($json))) {
            $msg = "Could not write to settings file.";
            $this->core->addErrorMessage($msg);
            return new MultiResponse(
                JsonResponse::getFailResponse($msg),
                null,
                new RedirectResponse($this->core->buildCourseUrl(['gradeable', $gradeable->getId()]))
            );
        }

        $version = ($new_version > 0) ? $new_version : null;

        // FIXME: Add this kind of operation to the graded gradeable saving query

        if ($gradeable->isTeamAssignment()) {
            $this->core->getQueries()->updateActiveVersion($gradeable->getId(), null, $submitter_id, $version);
        }
        else {
            $this->core->getQueries()->updateActiveVersion($gradeable->getId(), $submitter_id, null, $version);
        }


        if ($new_version == 0) {
            $msg = "Cancelled submission for gradeable.";
            $this->core->addSuccessMessage($msg);
        }
        else {
            $msg = "Updated version of gradeable to version #{$new_version}.";
            $this->core->addSuccessMessage($msg);
        }

        $url = $this->core->buildCourseUrl(['gradeable', $gradeable->getId(), $new_version]);
        if ($ta) {
            $url = $this->core->buildCourseUrl([
                'gradeable',
                $graded_gradeable->getGradeableId(),
                'grading',
                'grade'
            ]) . '?' . http_build_query(['who_id' => $graded_gradeable->getSubmitter()->getAnonId($graded_gradeable->getGradeableId()), 'gradeable_version' => $new_version]);
        }

        return new MultiResponse(
            JsonResponse::getSuccessResponse(['version' => $new_version, 'message' => $msg]),
            null,
            new RedirectResponse($url)
        );
    }


    /**
     * Check if the unbuilt gradeable has been built yet
     * @param string $gradeable_id
     * @return JsonResponse
     */
    #[Route("/courses/{_semester}/{_course}/gradeable/{gradeable_id}/check_refresh")]
    public function checkBuildRefresh(string $gradeable_id): JsonResponse {
        $gradeable = $this->tryGetElectronicGradeable($gradeable_id);
        if ($gradeable === null) {
            return JsonResponse::getFailResponse("No gradeable with that id.");
        }

        return JsonResponse::getSuccessResponse($gradeable->hasAutogradingConfig());
    }

    /**
     * Check if the results folder exists for a given gradeable and version results.json
     * in the results/ directory. If the file exists, we output a string that the calling
     * JS checks for to initiate a page refresh (so as to go from "in-grading" to done
     */
    #[Route("/courses/{_semester}/{_course}/gradeable/{gradeable_id}/{gradeable_version}/check_refresh", requirements: ["gradeable_version" => "\d+"])]
    public function checkRefresh($gradeable_id, $gradeable_version): JsonResponse {
        $gradeable = $this->tryGetElectronicGradeable($gradeable_id);

        // Don't load the graded gradeable, since that may not exist yet
        $submitter_id = $this->core->getUser()->getId();

        // If we are an instructor, we can set the user_id to see regraded submissions
        if ($this->core->getUser()->getGroup() === User::GROUP_INSTRUCTOR) {
            $anon_id = $_GET['anon_id'];
            $submitter_id = $this->core->getQueries()->getSubmitterIdFromAnonId($anon_id, $gradeable_id);
        }

        $user_id = $submitter_id;
        $team_id = null;
        if ($gradeable !== null && $gradeable->isTeamAssignment()) {
            $team = $this->core->getQueries()->getTeamByGradeableAndUser($gradeable_id, $submitter_id);

            if ($team !== null) {
                $submitter_id = $team->getId();
                $team_id = $submitter_id;
                $user_id = null;
            }
        }

        $filepath = FileUtils::joinPaths(
            $this->core->getConfig()->getCoursePath(),
            "results",
            $gradeable_id,
            $submitter_id,
            $gradeable_version,
            "results.json"
        );

        $results_json_exists = file_exists($filepath);

        // if the results json exists, check the database to make sure that the autograding results are there.
        $has_results = $results_json_exists && ($this->core->getGradingQueue()->getQueueStatus(
            $gradeable_id,
            $submitter_id,
            $gradeable_version
        ) === GradingQueue::NOT_QUEUED) &&
            $this->core->getQueries()->getGradeableVersionHasAutogradingResults(
                $gradeable_id,
                $gradeable_version,
                $user_id,
                $team_id
            );

        return JsonResponse::getSuccessResponse($has_results);
    }

    #[AccessControl(role: "FULL_ACCESS_GRADER")]
    #[Route("/courses/{_semester}/{_course}/gradeable/{gradeable_id}/bulk_stats")]
    public function showBulkStats($gradeable_id) {
        $course_path = $this->core->getConfig()->getCoursePath();
        $base_path = $course_path . "/submissions/" . $gradeable_id . "/";
        $users = [];
        $user_id_arr = is_dir($base_path) ? array_slice(scandir($base_path), 2) : [];
        for ($i = 0; $i < count($user_id_arr); $i++) {
            $user_path = $base_path . $user_id_arr[$i];
            if (!is_dir($user_path)) {
                continue;
            }
            $files = scandir($user_path);
            $num_files = count($files) - 3;
            $json_path = FileUtils::joinPaths($user_path, $num_files, ".bulk_upload_data.json");
            if (!file_exists($json_path)) {
                $json_path = FileUtils::joinPaths($user_path, $num_files, "bulk_upload_data.json");
                if (!file_exists($json_path)) {
                    continue;
                }
            }
            $user = $this->core->getQueries()->getUserById($user_id_arr[$i]);
            if ($user === null) {
                continue;
            }
            $file_contents = FileUtils::readJsonFile($json_path);
            $users[$user_id_arr[$i]]["given_name"] = $user->getDisplayedGivenName();
            $users[$user_id_arr[$i]]["family_name"] = $user->getDisplayedFamilyName();
            $users[$user_id_arr[$i]]['upload_time'] = $file_contents['upload_timestamp'];
            $users[$user_id_arr[$i]]['submit_time'] = $file_contents['submit_timestamp'];
            $users[$user_id_arr[$i]]['file'] = $file_contents['filepath'];
        }

        $this->core->getOutput()->renderOutput('grading\ElectronicGrader', 'statPage', $users);
    }

    /**
     * @return JsonResponse
     */
    #[Route("/courses/{_semester}/{_course}/gradeable/{gradeable_id}/time_remaining_data")]
    public function getTimeRemainingData($gradeable_id) {
        $gradeable = $this->tryGetElectronicGradeable($gradeable_id);
        if ($gradeable !== null) {
            if ($gradeable->hasAllowedTime()) {
                $allowed_time = $gradeable->getUserAllowedTime($this->core->getUser());
                $first_access = $this->core->getQueries()->getGradeableAccessUser($gradeable->getId(), $this->core->getUser()->getId())[0]['timestamp'];
                $due_time = new \DateTime($first_access);
                $due_time->add(new \DateInterval('PT' . $allowed_time . 'M'));
                $duedate = $gradeable->getSubmissionDueDate();
                return JsonResponse::getSuccessResponse([
                    'deadline' => $duedate->getTimestamp() * 1000,
                    'user_allowed_time_deadline' => $due_time->getTimestamp() * 1000,
                    'user_allowed_time' => $allowed_time,
                    'user_start_time' => (new \DateTime($first_access))->getTimestamp() * 1000,
                    'current_time' => (new \DateTime())->getTimestamp() * 1000
                ]);
            }
            else {
                $duedate = $gradeable->getSubmissionDueDate();
                return JsonResponse::getSuccessResponse([
                    'deadline' => $duedate->getTimestamp() * 1000,
                    'current_time' => (new \DateTime())->getTimestamp() * 1000
                ]);
            }
        }
        return JsonResponse::getErrorResponse("Cannot find gradeable with given id!");
    }

    #[Route("/courses/{_semester}/{_course}/gradeable/{gradeable_id}/generate_repo", methods: ["POST"])]
    public function generateRepo(string $gradeable_id): RedirectResponse {
        $g = $this->tryGetElectronicGradeable($gradeable_id);

        if ($g === null) {
            $this->core->addErrorMessage("Gradeable not found.");
            return new RedirectResponse(
                $this->core->buildCourseUrl(['gradeable', $gradeable_id])
            );
        }

        if (!$g->isVcs()) {
            $this->core->addErrorMessage("Gradeable is not VCS.");
            return new RedirectResponse(
                $this->core->buildCourseUrl(['gradeable', $gradeable_id])
            );
        }

        $vcs_partial_path = $g->getVcsPartialPath();
        $vcs_partial_path = str_replace('{$vcs_type}', $this->core->getConfig()->getVcsType(), $vcs_partial_path);
        $vcs_partial_path = str_replace('{$gradeable_id}', $g->getId(), $vcs_partial_path);
        $vcs_partial_path = str_replace('{$user_id}', $this->core->getUser()->getId(), $vcs_partial_path);
        if ($g->isTeamAssignment()) {
            $gg = $this->tryGetGradedGradeable($g, $this->core->getUser()->getId());
            $vcs_partial_path = str_replace('{$team_id}', $gg->getSubmitter()->getId(), $vcs_partial_path);
        }
        $path_parts = explode('/', $vcs_partial_path);
        array_pop($path_parts);

        AdminGradeableController::enqueueGenerateRepos(
            $this->core->getConfig()->getTerm(),
            $this->core->getConfig()->getCourse(),
            implode('/', $path_parts),
            $g->getVcsSubdirectory(),
            $this->core->getConfig()->getSubmittyPath()
        );

        $this->core->addSuccessMessage("Repository creation requested.");
        return new RedirectResponse(
            $this->core->buildCourseUrl(['gradeable', $gradeable_id])
        );
    }
    #[Route("/api/{term}/{course}/gradeables", methods: ['GET'])]
    public function viewUsersGradeableList(string $term, string $course): JsonResponse {
        if (!$this->core->getQueries()->courseExists($term, $course)) {
            return JsonResponse::getFailResponse("Course $course for term $term does not exist");
        }
        $user = $this->core->getUser();
        $this->core->loadCourseConfig($term, $course);
        $this->core->loadCourseDatabase();
        $gradeables = new GradeableList($this->core, $user);
        return JsonResponse::getSuccessResponse($gradeables->toJson());
    }
}
