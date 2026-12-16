<?php

declare(strict_types=1);

namespace app\controllers\admin;

use app\controllers\AbstractController;
use app\libraries\FileUtils;
use app\libraries\response\RedirectResponse;
use app\libraries\response\WebResponse;
use app\libraries\routers\AccessControl;
use app\models\Email;
use app\models\Notification;
use app\views\admin\EmailRoomSeatingView;
use Symfony\Component\Routing\Annotation\Route;

/**
 * Class EmailRoomSeatingController
 * @package app\controllers\admin
 */
#[AccessControl(role: "INSTRUCTOR")]
class EmailRoomSeatingController extends AbstractController {
    const DEFAULT_EMAIL_SUBJECT = 'Seating Assignment for {$gradeable_id}';
    const DEFAULT_EMAIL_BODY = 'Hello,

Listed below is your seating assignment for the upcoming exam {$gradeable_id} on {$exam_date} at {$exam_time}.

Location: {$exam_building}
Exam Room: {$exam_room}
Zone: {$exam_zone}
Row: {$exam_row}
Seat: {$exam_seat}

Please email your instructor with any questions or concerns.';

    #[Route("/courses/{_semester}/{_course}/email_room_seating")]
    public function renderEmailTemplate(): WebResponse {
        return new WebResponse(
            EmailRoomSeatingView::class,
            'displayPage',
            EmailRoomSeatingController::DEFAULT_EMAIL_SUBJECT,
            EmailRoomSeatingController::DEFAULT_EMAIL_BODY
        );
    }

    #[Route("/courses/{_semester}/{_course}/email_room_seating/send", methods: ["POST"])]
    public function emailSeatingAssignments(): RedirectResponse {
        $seating_assignment_subject = $_POST["room_seating_email_subject"];
        $seating_assignment_body = $_POST["room_seating_email_body"];

        $gradeable_id = $this->core->getConfig()->getRoomSeatingGradeableId();
        $seating_assignments_path = FileUtils::joinPaths($this->core->getConfig()->getCoursePath(), "reports", "seating", $gradeable_id);

        $class_list = $this->core->getQueries()->getEmailListWithIds();

        $metadata = json_encode(['url' => $this->core->buildCourseUrl()]);

        $seating_assignment_emails = [];
        $seating_assignment_notifications = [];
        foreach ($class_list as $user) {
            $user_id = $user['user_id'];

            $room_seating_file = FileUtils::joinPaths($seating_assignments_path, "$user_id.json");
            $room_seating_json = FileUtils::readJsonFile($room_seating_file);

            if ($room_seating_json === false) {
                continue;
            }

            $email_data = [
                "subject" => $this->replacePlaceholders($seating_assignment_subject, $room_seating_json, $user),
                "body" => $this->replacePlaceholders($seating_assignment_body, $room_seating_json, $user),
                "to_user_id" => $user_id
            ];

            $seating_assignment_emails[] = new Email($this->core, $email_data);

            $notification_data = [
                'component' => 'grading',
                'metadata' => $metadata,
                'subject' => $email_data['subject'],
                'sender_id' => $this->core->getUser()->getId(),
                'to_user_id' => $user_id,
                'gradeable_id' => $gradeable_id
            ];
            $seating_assignment_notifications[] = Notification::createNotification($this->core, $notification_data);
        }
        $this->core->getNotificationFactory()->sendNotifications($seating_assignment_notifications);
        $this->core->getNotificationFactory()->sendEmails($seating_assignment_emails);
        $this->core->addSuccessMessage("Seating assignments have been successfully emailed!");
        return new RedirectResponse($this->core->buildCourseUrl());
    }

    /**
     * Fill in all placeholders in a single pass, so that text inside a substituted
     * value (such as a student's name) is never expanded a second time.
     *
     * @param array<string, mixed> $seating_data
     * @param array<string, mixed> $user
     */
    private function replacePlaceholders(string $message, array $seating_data, array $user): string {
        $values = [
            'gradeable_id' => $seating_data['gradeable'] ?? null,
            'exam_date' => $seating_data['date'] ?? null,
            'exam_time' => $seating_data['time'] ?? null,
            'exam_building' => $seating_data['building'] ?? null,
            'exam_room' => $seating_data['room'] ?? null,
            'exam_zone' => $seating_data['zone'] ?? null,
            'exam_row' => $seating_data['row'] ?? null,
            'exam_seat' => $seating_data['seat'] ?? null,
            'course_name' => $this->core->getConfig()->getCourse(),
            'user_id' => $user['user_id'],
            'user_rin' => $user['user_numeric_id'] ?? null,
            'user_display_first_name' => $user['user_display_first_name'] ?? null,
            'user_display_last_name' => $user['user_display_last_name'] ?? null,
        ];

        $replacements = [];
        foreach ($values as $variable => $value) {
            $replacements['{$' . $variable . '}'] = strval($value ?? 'SEE INSTRUCTOR');
        }

        return strtr($message, $replacements);
    }
}
