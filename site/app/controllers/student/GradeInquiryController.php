<?php

namespace app\controllers\student;

use app\controllers\AbstractController;
use app\models\gradeable\GradedGradeable;
use app\models\Notification;
use app\models\Email;
use app\libraries\Logger;
use app\libraries\Utils;
use app\libraries\response\MultiResponse;
use app\libraries\response\JsonResponse;
use app\libraries\response\WebResponse;
use app\libraries\socket\Client;
use WebSocket;
use RuntimeException;
use Symfony\Component\Routing\Annotation\Route;

class GradeInquiryController extends AbstractController {
    /**
     * @param string $gradeable_id
     */
    #[Route("/courses/{_semester}/{_course}/gradeable/{gradeable_id}/grade_inquiry/new", methods: ["POST"])]
    public function requestGradeInquiry($gradeable_id) {
        $content = $_POST['replyTextArea'] ?? '';
        $submitter_id = $_POST['submitter_id'] ?? '';
        $gc_id = $_POST['gc_id'] == 0 ? null : intval($_POST['gc_id']);

        $user = $this->core->getUser();
        $submitter = $this->core->getQueries()->getSubmitterById($submitter_id);

        if ($submitter === null) {
            return JsonResponse::getFailResponse("Failed to get submitter");
        }

        $gradeable = $this->tryGetGradeable($gradeable_id);
        if ($gradeable === false) {
            return JsonResponse::getFailResponse("Could not find gradeable associated with " . $gradeable_id);
        }

        if (!$gradeable->isGradeInquiryOpen()) {
            return MultiResponse::JsonOnlyResponse(
                JsonResponse::getFailResponse('Grade inquiries are not enabled for this gradeable')
            );
        }

        $graded_gradeable = $this->tryGetGradedGradeable($gradeable, $submitter_id);
        if ($graded_gradeable === false) {
            return JsonResponse::getFailResponse("No graded gradeable found for submitter");
        }

        $can_inquiry = $this->core->getAccess()->canI("grading.electronic.grade_inquiry", ['graded_gradeable' => $graded_gradeable]);
        if (!($graded_gradeable->getSubmitter()->hasUser($user) || $can_inquiry)) {
            return MultiResponse::JsonOnlyResponse(
                JsonResponse::getFailResponse('Insufficient permissions to create grade inquiry')
            );
        }

        try {
            $this->core->getQueries()->insertNewGradeInquiry($graded_gradeable, $user, $content, $gc_id);
            try {
                $this->notifyGradeInquiryEvent($graded_gradeable, $gradeable_id, $content, 'new', $gc_id);
            }
            catch (\Throwable $e) {
                Logger::error("Failed to deliver grade inquiry notification ({$gradeable_id}, new): " . $e->getMessage());
            }
            $this->sendSocketMessage(['type' => 'open_grade_inquiry', 'submitter_id' => $submitter_id, 'g_id' => $gradeable_id]);

            return MultiResponse::JsonOnlyResponse(JsonResponse::getSuccessResponse(['type' => 'open_grade_inquiry']));
        }
        catch (\InvalidArgumentException $e) {
            return MultiResponse::JsonOnlyResponse(
                JsonResponse::getFailResponse($e->getMessage())
            );
        }
        catch (\Exception $e) {
            return MultiResponse::JsonOnlyResponse(
                JsonResponse::getErrorResponse($e->getMessage())
            );
        }
    }

    /**
     * @param string $gradeable_id
     * @return MultiResponse|JsonResponse|null null is for tryGetGradeable and tryGetGradedGradeable
     */
    #[Route("/courses/{_semester}/{_course}/gradeable/{gradeable_id}/grade_inquiry/post", methods: ["POST"])]
    public function makeGradeInquiryPost($gradeable_id) {
        $content = str_replace("\r", "", $_POST['replyTextArea']);
        $submitter_id = $_POST['submitter_id'] ?? '';
        $gc_id = $_POST['gc_id'] == 0 ? null : intval($_POST['gc_id']);
        $submitter = $this->core->getQueries()->getSubmitterById($submitter_id);

        if ($submitter === null) {
            return JsonResponse::getFailResponse("Failed to get submitter");
        }

        $user = $this->core->getUser();

        $gradeable = $this->tryGetGradeable($gradeable_id);
        if ($gradeable === false) {
            return null;
        }

        $graded_gradeable = $this->tryGetGradedGradeable($gradeable, $submitter_id);
        if ($graded_gradeable === false) {
            return null;
        }

        if (!$graded_gradeable->hasGradeInquiry()) {
            return MultiResponse::JsonOnlyResponse(
                JsonResponse::getFailResponse('Submitter has not made a grade inquiry')
            );
        }

        $can_inquiry = $this->core->getAccess()->canI(
            "grading.electronic.grade_inquiry",
            ['graded_gradeable' => $graded_gradeable]
        );
        if (!($graded_gradeable->getSubmitter()->hasUser($user) || $can_inquiry)) {
            return MultiResponse::JsonOnlyResponse(
                JsonResponse::getFailResponse('Insufficient permissions to make grade inquiry post')
            );
        }

        $grade_inquiry = $graded_gradeable->getGradeInquiryByGcId($gc_id);
        if (is_null($grade_inquiry)) {
            return MultiResponse::JsonOnlyResponse(
                JsonResponse::getFailResponse('Cannot find grade inquiry')
            );
        }
        $grade_inquiry_id = $grade_inquiry->getId();

        try {
            $grade_inquiry_post_id = $this->core->getQueries()->insertNewGradeInquiryPost($grade_inquiry_id, $user->getId(), $content, $gc_id);

            try {
                $this->notifyGradeInquiryEvent($graded_gradeable, $gradeable_id, $content, 'reply', $gc_id);
            }
            catch (\Throwable $e) {
                Logger::error("Failed to deliver grade inquiry notification ({$gradeable_id}, reply): " . $e->getMessage());
            }
            $this->sendSocketMessage(['type' => 'new_post', 'submitter_id' => $submitter_id,'post_id' => $grade_inquiry_post_id, 'gc_id' => $gc_id, 'g_id' => $gradeable_id]);

            return MultiResponse::JsonOnlyResponse(JsonResponse::getSuccessResponse(['type' => 'new_post']));
        }
        catch (\InvalidArgumentException $e) {
            return MultiResponse::JsonOnlyResponse(
                JsonResponse::getFailResponse($e->getMessage())
            );
        }
        catch (\Exception $e) {
            return MultiResponse::JsonOnlyResponse(
                JsonResponse::getErrorResponse($e->getMessage())
            );
        }
    }

    /**
     * @param string $gradeable_id
     */
    #[Route("/courses/{_semester}/{_course}/gradeable/{gradeable_id}/grade_inquiry/single", methods: ["POST"])]
    public function getSingleGradeInquiryPost($gradeable_id) {
        $this->core->getOutput()->useHeader(false);
        $this->core->getOutput()->useFooter(false);
        //TODO: look into why these aren't getting sent by websockets
        if (!isset($_POST['submitter_id']) || !isset($_POST['post_id']) || !isset($_POST['gc_id'])) {
            return "";
        }

        $gc_id = intval($_POST['gc_id']);
        $submitter_id = $_POST['submitter_id'];
        $post_id = $_POST['post_id'];

        $gradeable = $this->tryGetGradeable($gradeable_id);
        if (!$gradeable) {
            return "";
        }

        $graded_gradeable = $this->tryGetGradedGradeable($gradeable, $submitter_id);
        if (!$graded_gradeable) {
            return "";
        }

        if (!$graded_gradeable->hasGradeInquiry()) {
            return "";
        }

        $submitter = $this->core->getQueries()->getSubmitterById($submitter_id);
        if ($submitter === null) {
            return "";
        }

        $user = $this->core->getUser();
        $can_inquiry = $this->core->getAccess()->canI(
            "grading.electronic.grade_inquiry",
            ['graded_gradeable' => $graded_gradeable]
        );
        if (!($graded_gradeable->getSubmitter()->hasUser($user) || $can_inquiry)) {
            return "";
        }

        $grade_inquiry = $graded_gradeable->getGradeInquiryByGcId($gc_id);
        if (is_null($grade_inquiry)) {
            return "";
        }

        $new_post = $this->core->getQueries()->getGradeInquiryPost($post_id);
        if ($new_post === null || $new_post['grade_inquiry_id'] !== $grade_inquiry->getId()) {
            return "";
        }

        return new WebResponse(
            ['submission', 'Homework'],
            'renderSingleGradeInquiryPost',
            $new_post,
            $graded_gradeable
        );
    }

    /**
     * @param string $gradeable_id
     * @return JsonResponse|null null is for tryGetGradeable and tryGetGradedGradeable
     */
    #[Route("/courses/{_semester}/{_course}/gradeable/{gradeable_id}/grade_inquiry/toggle_status", methods: ["POST"])]
    public function changeGradeInquiryStatus($gradeable_id) {
        $content = str_replace("\r", "", $_POST['replyTextArea']);
        $submitter_id = $_POST['submitter_id'] ?? '';
        $gc_id = $_POST['gc_id'] == 0 ? null : intval($_POST['gc_id']);

        $user = $this->core->getUser();

        $gradeable = $this->tryGetGradeable($gradeable_id);
        if ($gradeable === false) {
            return null;
        }

        $graded_gradeable = $this->tryGetGradedGradeable($gradeable, $submitter_id);
        if ($graded_gradeable === false) {
            return null;
        }

        if (!$graded_gradeable->hasGradeInquiry()) {
            return JsonResponse::getFailResponse('Submitter has not made a grade inquiry');
        }

        $submitter = $this->core->getQueries()->getSubmitterById($submitter_id);
        if ($submitter === null) {
            return JsonResponse::getFailResponse("Failed to get submitter");
        }

        $can_inquiry = $this->core->getAccess()->canI("grading.electronic.grade_inquiry", ['graded_gradeable' => $graded_gradeable]);
        if (!($graded_gradeable->getSubmitter()->hasUser($user) || $can_inquiry)) {
            return JsonResponse::getFailResponse('Insufficient permissions to change grade inquiry status');
        }

        $grade_inquiry = $graded_gradeable->getGradeInquiryByGcId($gc_id);
        if (is_null($grade_inquiry)) {
            JsonResponse::getFailResponse('Cannot find grade inquiry');
        }
        // toggle status
        $status = $grade_inquiry->getStatus();
        if ($status == -1) {
            $status = 0;
            $type = 'resolve';
        }
        else {
            $status = -1;
            $type = 'reopen';
        }

        try {
            $grade_inquiry->setStatus($status);
            $this->core->getQueries()->saveGradeInquiry($grade_inquiry);
            if ($content != "") {
                $this->core->getQueries()->insertNewGradeInquiryPost($grade_inquiry->getId(), $user->getId(), $content, $gc_id);
            }

            try {
                $this->notifyGradeInquiryEvent($graded_gradeable, $gradeable_id, $content, $type, $gc_id);
            }
            catch (\Throwable $e) {
                Logger::error("Failed to deliver grade inquiry notification ({$gradeable_id}, {$type}): " . $e->getMessage());
            }
            $this->sendSocketMessage(['type' => 'toggle_status', 'submitter_id' => $submitter_id, 'g_id' => $gradeable_id]);

            return JsonResponse::getSuccessResponse(['type' => 'toggle_status']);
        }
        catch (\InvalidArgumentException $e) {
            return JsonResponse::getFailResponse($e->getMessage());
        }
        catch (\Exception $e) {
            return JsonResponse::getErrorResponse($e->getMessage());
        }
    }

    /**
     * @param string $gradeable_id
     * @return MultiResponse|JsonResponse
     */
    #[Route("/courses/{_semester}/{_course}/gradeable/{gradeable_id}/grade_inquiry/discussion", methods: ["POST"])]
    public function getGradeInquiryDiscussion($gradeable_id) {
        $submitter_id = $_POST['submitter_id'] ?? '';

        $gradeable = $this->tryGetGradeable($gradeable_id, false);
        if ($gradeable === false) {
            return JsonResponse::getFailResponse('Could not find gradeable');
        }

        $graded_gradeable = $this->tryGetGradedGradeable($gradeable, $submitter_id, false);
        if ($graded_gradeable === false) {
            return JsonResponse::getFailResponse('No graded gradeable found for submitter');
        }

        $user = $this->core->getUser();
        $can_view = $graded_gradeable->getSubmitter()->hasUser($user)
            || $this->core->getAccess()->canI("grading.electronic.grade_inquiry", ['graded_gradeable' => $graded_gradeable]);
        if (!$can_view) {
            return JsonResponse::getFailResponse('Insufficient permissions to view grade inquiry');
        }

        $this->core->getOutput()->useHeader(false);
        $this->core->getOutput()->useFooter(false);
        return MultiResponse::webOnlyResponse(
            new WebResponse(
                ['submission', 'Homework'],
                'showGradeInquiryDiscussion',
                $graded_gradeable,
                true
            )
        );
    }

    /**
     * Helper function to create notification/email content and aggregate recipients
     *
     * @param GradedGradeable $graded_gradeable
     * @param string          $gradeable_id
     * @param string          $content
     * @param string          $type
     * @param int|null        $gc_id
     */
    private function notifyGradeInquiryEvent(GradedGradeable $graded_gradeable, $gradeable_id, $content, $type, $gc_id) {
        $component = "";
        $component_title = "";
        $component_string = "";
        if ($graded_gradeable->hasTaGradingInfo()) {
            $ta_graded_gradeable = $graded_gradeable->getOrCreateTaGradedGradeable();
            $graders = $ta_graded_gradeable->getVisibleGraders();
            $submitter = $graded_gradeable->getSubmitter();
            $user_id = $this->core->getUser()->getId();
            $anon_id = '';
            try {
                $resolved_anon_id = $submitter->getAnonId($gradeable_id);
                if (is_string($resolved_anon_id)) {
                    $anon_id = trim($resolved_anon_id);
                }
            }
            catch (\Throwable $e) {
                Logger::error("Failed to resolve anonymous ID for grade inquiry notification ({$gradeable_id}): " . $e->getMessage());
            }
            $has_anon_id = $anon_id !== '';
            $acting_as_grader = $this->core->getUser()->accessGrading();
            $actor_label = $acting_as_grader
                ? 'Instructor/TA/Mentor'
                : ($has_anon_id ? $anon_id : 'student');
            $student_actor_label = $acting_as_grader
                ? 'Instructor/TA/Mentor'
                : $actor_label;
            $gradeable_title = $graded_gradeable->getGradeable()->getTitle();
            $graders = [];
            if (!is_null($gc_id)) {
                try {
                    $component = $graded_gradeable->getGradeable()->getComponent($gc_id);
                    $component_title = $component->getTitle();
                    $component_string = " and for component, $component_title";
                }
                catch (\InvalidArgumentException $e) {
                    Logger::error("Failed to resolve component {$gc_id} for grade inquiry notification ({$gradeable_id}): " . $e->getMessage());
                }

                $graded_component_containers = $graded_gradeable->getTaGradedGradeable()->getGradedComponentContainers();
                foreach ($graded_component_containers as $graded_component_container) {
                    if ($graded_component_container->getComponent()->getId() == $gc_id) {
                        $graders = $graded_component_container->getVisibleGraders();
                    }
                }
            }
            else {
                $graders = $ta_graded_gradeable->getGraders();
            }

            $build_message = function (string $label) use ($type, $acting_as_grader, $gradeable_title, $component_string, $content): array {
                if ($type == 'new') {
                    if ($acting_as_grader) {
                        return [
                            "New Grade Inquiry: $gradeable_title - $label",
                            "An Instructor/TA/Mentor submitted a grade inquiry for gradeable, $gradeable_title$component_string.\n\n$label writes:\n$content",
                        ];
                    }
                    return [
                        "New Grade Inquiry: $gradeable_title - $label",
                        "A student has submitted a grade inquiry for gradeable, $gradeable_title$component_string.\n\n$label writes:\n$content",
                    ];
                }
                elseif ($type == 'reply') {
                    if ($acting_as_grader) {
                        return [
                            "New Grade Inquiry Reply: $gradeable_title - $label",
                            "An Instructor/TA/Mentor made a post in a grade inquiry for gradeable, $gradeable_title$component_string.\n\n$label writes:\n$content",
                        ];
                    }
                    return [
                        "New Grade Inquiry Reply: $gradeable_title - $label",
                        "A student has made a post in a grade inquiry for gradeable, $gradeable_title$component_string.\n\n$label writes:\n$content",
                    ];
                }
                elseif ($type == 'resolve') {
                    $included_post_content = !empty($content) ? "$label writes:\n$content" : "";
                    if ($acting_as_grader) {
                        return [
                            "Grade Inquiry Resolved: $gradeable_title - $label",
                            "An Instructor/TA/Mentor has resolved your grade inquiry for gradeable, $gradeable_title$component_string.\n\n$included_post_content",
                        ];
                    }
                    return [
                        "Grade Inquiry Resolved: $gradeable_title - $label",
                        "A student has cancelled a grade inquiry for gradeable, $gradeable_title$component_string.\n\n$included_post_content",
                    ];
                }
                elseif ($type == 'reopen') {
                    $included_post_content = !empty($content) ? "$label writes:\n$content" : "";
                    if ($acting_as_grader) {
                        return [
                            "Grade Inquiry Reopened: $gradeable_title - $label",
                            "An Instructor/TA/Mentor has reopened your grade inquiry for gradeable, $gradeable_title$component_string.\n\n$included_post_content",
                        ];
                    }
                    return [
                        "Grade Inquiry Reopened: $gradeable_title - $label",
                        "A student has reopened a grade inquiry for gradeable, $gradeable_title$component_string.\n\n$included_post_content",
                    ];
                }
                throw new RuntimeException("Invalid grade inquiry event type: {$type}");
            };
            [$subject, $body] = $build_message($actor_label);
            [$student_subject, $student_body] = $build_message($student_actor_label);

            $notifications = [];
            $emails = [];
            $add_recipients = function (string $component_name, string $url, array $recipient_ids, string $recipient_subject, string $recipient_body) use (&$notifications, &$emails, $user_id): void {
                $metadata = json_encode(['url' => $url]);
                foreach ($recipient_ids as $recipient_id) {
                    $details = [
                        'component' => $component_name,
                        'metadata' => $metadata,
                        'relevant_url' => $url,
                        'body' => $recipient_body,
                        'subject' => $recipient_subject,
                        'sender_id' => $user_id,
                        'to_user_id' => $recipient_id,
                    ];
                    $notifications[] = Notification::createNotification($this->core, $details);
                    $emails[] = new Email($this->core, $details);
                }
            };

            // make graders' notifications and emails
            $grader_url = $has_anon_id
                ? $this->core->buildCourseUrl(['gradeable', $gradeable_id, 'grading', 'grade']) . '?' . http_build_query(['who_id' => $anon_id, 'anon_mode' => 'true'])
                : $this->core->buildCourseUrl(['gradeable', $gradeable_id, 'grading', 'details']);
            $grader_body = $has_anon_id
                ? $body
                : $body . "\n\nNote: Direct submission link is unavailable; please locate this inquiry on the grading details page.";
            $min_grading_group = $graded_gradeable->getGradeable()->getMinGradingGroup();
            $filter_eligible_graders = function (array $candidates) use ($min_grading_group): array {
                $eligible_ids = [];
                foreach ($candidates as $grader) {
                    if (
                        $grader->accessFullGrading()
                        && $this->core->getAccess()->checkGroupPrivilege($grader->getGroup(), $min_grading_group)
                    ) {
                        $eligible_ids[] = $grader->getId();
                    }
                }
                return array_values(array_unique($eligible_ids));
            };
            $full_grader_ids = $filter_eligible_graders($graders);
            if (empty($full_grader_ids)) {
                $full_grader_ids = $filter_eligible_graders($this->core->getQueries()->getAllGraders());
            }
            $add_recipients('grading', $grader_url, $full_grader_ids, $subject, $grader_body);

            // make students' notifications and emails
            $student_url = $this->core->buildCourseUrl(['gradeable', $gradeable_id]);
            $team = $submitter->getTeam();
            $raw_student_ids = $team !== null
                ? $team->getMemberUserIds()
                : [$submitter->getId()];
            $student_ids = array_values(array_unique(array_filter(
                $raw_student_ids,
                fn ($id): bool => is_string($id) && $id !== ''
            )));
            $add_recipients('student', $student_url, $student_ids, $student_subject, $student_body);
            try {
                $this->core->getNotificationFactory()->sendNotifications($notifications);
            }
            catch (\Throwable $e) {
                Logger::error("Failed to send grade inquiry notifications ({$gradeable_id}): " . $e->getMessage());
            }
            if ($this->core->getConfig()->isEmailEnabled()) {
                try {
                    $this->core->getNotificationFactory()->sendEmails($emails);
                }
                catch (\Throwable $e) {
                    Logger::error("Failed to send grade inquiry emails ({$gradeable_id}): " . $e->getMessage());
                }
            }
        }
    }

    /**
     * this function opens a WebSocket client and sends a message with the corresponding update
     * @param array<mixed> $msg_array
     */
    private function sendSocketMessage(array $msg_array): void {
        $msg_array['user_id'] = $this->core->getUser()->getId();
        $params = [
            'page' => 'grade_inquiry',
            'term' => $this->core->getConfig()->getTerm(),
            'course' => $this->core->getConfig()->getCourse(),
            'gradeable_id' => isset($msg_array['g_id']) ? strval($msg_array['g_id']) : null,
            'submitter_id' => isset($msg_array['submitter_id']) ? strval($msg_array['submitter_id']) : null,
        ];
        $msg_array['page'] = Utils::buildWebSocketPageIdentifier($params);

        try {
            $client = new Client($this->core);
            $client->json_send($msg_array);
        }
        catch (WebSocket\ConnectionException $e) {
            $this->core->addNoticeMessage("WebSocket Server is down, page won't load dynamically.");
        }
    }
}
