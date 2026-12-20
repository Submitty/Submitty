<?php

declare(strict_types=1);

namespace tests\app\controllers\student;

use app\controllers\student\GradeInquiryController;
use app\libraries\Core;
use app\libraries\NotificationFactory;
use app\models\gradeable\Component;
use app\models\gradeable\Gradeable;
use app\models\gradeable\GradedComponentContainer;
use app\models\gradeable\GradedGradeable;
use app\models\gradeable\Submitter;
use app\models\gradeable\TaGradedGradeable;
use app\models\Notification;
use app\models\Team;
use app\models\User;
use tests\BaseUnitTest;

class GradeInquiryControllerTester extends BaseUnitTest {
    /** @var Notification[] */
    private array $sent_notifications = [];

    /** @var \app\models\Email[] */
    private array $sent_emails = [];

    private function createConfiguredCore(
        bool $email_enabled = true,
        bool $acting_as_grader = false,
        string $acting_user_id = 'testUser'
    ): Core {
        $this->sent_notifications = [];
        $this->sent_emails = [];

        $core = $this->createMockCore([
            'semester' => 's26',
            'course' => 'csci1100',
            'base_url' => 'http://localhost/',
        ], [
            'no_user' => true,
        ]);

        /** @var \PHPUnit\Framework\MockObject\MockObject&User $acting_user */
        $acting_user = $this->createMockModel(User::class);
        $acting_user->method('getId')->willReturn($acting_user_id);
        $acting_user->method('accessGrading')->willReturn($acting_as_grader);
        $acting_user->method('accessFullGrading')->willReturn($acting_as_grader);

        /** @var \PHPUnit\Framework\MockObject\MockObject&Core $core */
        $core->method('getUser')->willReturn($acting_user);
        $core->method('buildCourseUrl')->willReturnCallback(
            function (array $parts = []): string {
                return 'http://localhost/courses/s26/csci1100/' . implode('/', $parts);
            }
        );

        /** @var \PHPUnit\Framework\MockObject\MockObject&\app\libraries\Access $access */
        $access = $core->getAccess();
        $access->method('checkGroupPrivilege')->willReturnCallback(
            fn (int $check, int $minimum): bool => $check <= $minimum
        );

        /** @var \PHPUnit\Framework\MockObject\MockObject&\app\models\Config $config */
        $config = $core->getConfig();
        $config->method('isEmailEnabled')->willReturn($email_enabled);

        $notification_factory = $this->createMock(NotificationFactory::class);
        $notification_factory->method('sendNotifications')->willReturnCallback(
            function (array $notifications): void {
                $this->sent_notifications = $notifications;
            }
        );
        $notification_factory->method('sendEmails')->willReturnCallback(
            function (array $emails): int {
                $this->sent_emails = $emails;
                return count($emails);
            }
        );
        $core->method('getNotificationFactory')->willReturn($notification_factory);

        return $core;
    }

    private function createMockGrader(string $id, bool $full_access, int $group = User::GROUP_FULL_ACCESS_GRADER): User {
        /** @var \PHPUnit\Framework\MockObject\MockObject&User $grader */
        $grader = $this->createMockModel(User::class);
        $grader->method('getId')->willReturn($id);
        $grader->method('accessFullGrading')->willReturn($full_access);
        $grader->method('getGroup')->willReturn($full_access ? $group : User::GROUP_LIMITED_ACCESS_GRADER);
        return $grader;
    }

    /**
     * @param User[] $graders
     * @param User[] $component_graders
     */
    private function createMockGradedGradeable(
        Submitter $submitter,
        array $graders,
        ?int $component_id = null,
        array $component_graders = [],
        int $min_grading_group = User::GROUP_LIMITED_ACCESS_GRADER
    ): GradedGradeable {
        /** @var \PHPUnit\Framework\MockObject\MockObject&Gradeable $gradeable */
        $gradeable = $this->createMockModel(Gradeable::class);
        $gradeable->method('getId')->willReturn('hw1');
        $gradeable->method('getTitle')->willReturn('Homework 1');
        $gradeable->method('getMinGradingGroup')->willReturn($min_grading_group);

        if ($component_id !== null) {
            /** @var \PHPUnit\Framework\MockObject\MockObject&Component $component */
            $component = $this->createMockModel(Component::class);
            $component->method('getId')->willReturn($component_id);
            $component->method('getTitle')->willReturn('Question 1');
            $gradeable->method('getComponent')->with($component_id)->willReturn($component);
        }

        /** @var \PHPUnit\Framework\MockObject\MockObject&TaGradedGradeable $ta_graded */
        $ta_graded = $this->createMockModel(TaGradedGradeable::class);
        $ta_graded->method('getVisibleGraders')->willReturn($graders);
        $ta_graded->method('getGraders')->willReturn($graders);

        if ($component_id !== null) {
            /** @var \PHPUnit\Framework\MockObject\MockObject&Component $container_component */
            $container_component = $this->createMockModel(Component::class);
            $container_component->method('getId')->willReturn($component_id);

            /** @var \PHPUnit\Framework\MockObject\MockObject&GradedComponentContainer $container */
            $container = $this->createMockModel(GradedComponentContainer::class);
            $container->method('getComponent')->willReturn($container_component);
            $container->method('getVisibleGraders')->willReturn($component_graders);
            $ta_graded->method('getGradedComponentContainers')->willReturn([$container]);
        }

        /** @var \PHPUnit\Framework\MockObject\MockObject&GradedGradeable $graded_gradeable */
        $graded_gradeable = $this->createMockModel(GradedGradeable::class);
        $graded_gradeable->method('hasTaGradingInfo')->willReturn(true);
        $graded_gradeable->method('getOrCreateTaGradedGradeable')->willReturn($ta_graded);
        $graded_gradeable->method('getTaGradedGradeable')->willReturn($ta_graded);
        $graded_gradeable->method('getSubmitter')->willReturn($submitter);
        $graded_gradeable->method('getGradeable')->willReturn($gradeable);

        return $graded_gradeable;
    }

    public function testNotifyGradeInquiryEventSingleStudentLinksAndAnonId(): void {
        $core = $this->createConfiguredCore(true, false, 'real_student_id');

        /** @var \PHPUnit\Framework\MockObject\MockObject&Submitter $submitter */
        $submitter = $this->createMockModel(Submitter::class);
        $submitter->method('getId')->willReturn('real_student_id');
        $submitter->method('getAnonId')->with('hw1')->willReturn('anon12345678901');
        $submitter->method('isTeam')->willReturn(false);
        $submitter->method('getTeam')->willReturn(null);

        $full_grader = $this->createMockGrader('instructor1', true);
        $duplicate_grader = $this->createMockGrader('instructor1', true);
        $limited_grader = $this->createMockGrader('limited_ta', false);
        $graded_gradeable = $this->createMockGradedGradeable($submitter, [$full_grader, $duplicate_grader, $limited_grader]);

        $controller = new GradeInquiryController($core);
        $this->invokeMethod($controller, 'notifyGradeInquiryEvent', $graded_gradeable, 'hw1', 'Please recheck', 'new', null);

        $expected_grader_url = 'http://localhost/courses/s26/csci1100/gradeable/hw1/grading/grade?who_id=anon12345678901&anon_mode=true';
        $expected_student_url = 'http://localhost/courses/s26/csci1100/gradeable/hw1';

        self::assertCount(2, $this->sent_notifications);
        self::assertSame('instructor1', $this->sent_notifications[0]->getNotifyTarget());
        self::assertSame('grading', $this->sent_notifications[0]->getComponent());
        self::assertSame($expected_grader_url, Notification::getUrl($core, $this->sent_notifications[0]->getNotifyMetadata()));
        self::assertStringNotContainsString('real_student_id', $this->sent_notifications[0]->getNotifyContent());
        self::assertStringContainsString('anon12345678901', $this->sent_notifications[0]->getNotifyContent());

        self::assertSame('real_student_id', $this->sent_notifications[1]->getNotifyTarget());
        self::assertSame('student', $this->sent_notifications[1]->getComponent());
        self::assertSame($expected_student_url, Notification::getUrl($core, $this->sent_notifications[1]->getNotifyMetadata()));

        self::assertCount(2, $this->sent_emails);
        self::assertSame('instructor1', $this->sent_emails[0]->getUserId());
        self::assertStringContainsString('Click here for more info: ' . $expected_grader_url, $this->sent_emails[0]->getBody());
        self::assertStringNotContainsString('real_student_id', $this->sent_emails[0]->getSubject());
        self::assertStringNotContainsString('real_student_id', $this->sent_emails[0]->getBody());
        self::assertStringNotContainsString('Author:', $this->sent_emails[0]->getBody());

        self::assertSame('real_student_id', $this->sent_emails[1]->getUserId());
        self::assertStringContainsString('Click here for more info: ' . $expected_student_url, $this->sent_emails[1]->getBody());
        self::assertStringNotContainsString('real_student_id', $this->sent_emails[1]->getSubject());
        self::assertStringNotContainsString('real_student_id', $this->sent_emails[1]->getBody());
        self::assertStringNotContainsString('Author:', $this->sent_emails[1]->getBody());
    }

    public function testNotifyGradeInquiryEventTeamSubmitterAndComponentFallback(): void {
        $core = $this->createConfiguredCore(true, true, 'full_ta');

        /** @var \PHPUnit\Framework\MockObject\MockObject&\app\libraries\database\DatabaseQueries $queries */
        $queries = $core->getQueries();
        $queries->method('getAllGraders')->willReturn([
            $this->createMockGrader('full_ta', true),
            $this->createMockGrader('limited_ta', false),
        ]);

        /** @var \PHPUnit\Framework\MockObject\MockObject&Team $team */
        $team = $this->createMockModel(Team::class);
        $team->method('getMemberUserIds')->willReturn(['student_a', 'student_b']);

        /** @var \PHPUnit\Framework\MockObject\MockObject&Submitter $submitter */
        $submitter = $this->createMockModel(Submitter::class);
        $submitter->method('getId')->willReturn('1_student_a');
        $submitter->method('getAnonId')->with('hw1')->willReturn('teamAnon9876543');
        $submitter->method('isTeam')->willReturn(true);
        $submitter->method('getTeam')->willReturn($team);

        $graded_gradeable = $this->createMockGradedGradeable($submitter, [], 5, []);

        $controller = new GradeInquiryController($core);
        $this->invokeMethod($controller, 'notifyGradeInquiryEvent', $graded_gradeable, 'hw1', 'Updated score', 'reply', 5);

        $expected_grader_url = 'http://localhost/courses/s26/csci1100/gradeable/hw1/grading/grade?who_id=teamAnon9876543&anon_mode=true';
        $expected_student_url = 'http://localhost/courses/s26/csci1100/gradeable/hw1';

        self::assertCount(3, $this->sent_notifications);
        self::assertSame('full_ta', $this->sent_notifications[0]->getNotifyTarget());
        self::assertSame($expected_grader_url, Notification::getUrl($core, $this->sent_notifications[0]->getNotifyMetadata()));
        self::assertSame('student_a', $this->sent_notifications[1]->getNotifyTarget());
        self::assertSame($expected_student_url, Notification::getUrl($core, $this->sent_notifications[1]->getNotifyMetadata()));
        self::assertSame('student_b', $this->sent_notifications[2]->getNotifyTarget());
        self::assertSame($expected_student_url, Notification::getUrl($core, $this->sent_notifications[2]->getNotifyMetadata()));

        self::assertCount(3, $this->sent_emails);
        self::assertStringContainsString('Click here for more info: ' . $expected_grader_url, $this->sent_emails[0]->getBody());
        self::assertStringNotContainsString('1_student_a', $this->sent_emails[0]->getBody());
        self::assertStringNotContainsString('student_a', $this->sent_emails[0]->getBody());
        self::assertStringContainsString('Click here for more info: ' . $expected_student_url, $this->sent_emails[1]->getBody());
        self::assertStringContainsString('Click here for more info: ' . $expected_student_url, $this->sent_emails[2]->getBody());
    }

    public function testNotifyGradeInquiryEventWithEmailDisabled(): void {
        $core = $this->createConfiguredCore(false, false, 'student_x');

        /** @var \PHPUnit\Framework\MockObject\MockObject&Submitter $submitter */
        $submitter = $this->createMockModel(Submitter::class);
        $submitter->method('getId')->willReturn('student_x');
        $submitter->method('getAnonId')->with('hw1')->willReturn('anonXYZ12345678');
        $submitter->method('isTeam')->willReturn(false);
        $submitter->method('getTeam')->willReturn(null);

        $full_grader = $this->createMockGrader('instructor1', true);
        $graded_gradeable = $this->createMockGradedGradeable($submitter, [$full_grader]);

        $controller = new GradeInquiryController($core);
        $this->invokeMethod($controller, 'notifyGradeInquiryEvent', $graded_gradeable, 'hw1', '', 'resolve', null);

        self::assertCount(2, $this->sent_notifications);
        self::assertSame('instructor1', $this->sent_notifications[0]->getNotifyTarget());
        self::assertStringNotContainsString('student_x', $this->sent_notifications[0]->getNotifyContent());
        self::assertSame('student_x', $this->sent_notifications[1]->getNotifyTarget());
        self::assertCount(0, $this->sent_emails);
    }

    public function testNotifyGradeInquiryEventReopenWithComponentGraders(): void {
        $core = $this->createConfiguredCore(true, false, 'student_y');

        /** @var \PHPUnit\Framework\MockObject\MockObject&\app\libraries\database\DatabaseQueries $queries */
        $queries = $core->getQueries();
        $queries->expects(self::never())->method('getAllGraders');

        /** @var \PHPUnit\Framework\MockObject\MockObject&Submitter $submitter */
        $submitter = $this->createMockModel(Submitter::class);
        $submitter->method('getId')->willReturn('student_y');
        $submitter->method('getAnonId')->with('hw1')->willReturn('anonCOMP1234567');
        $submitter->method('isTeam')->willReturn(false);
        $submitter->method('getTeam')->willReturn(null);

        $component_grader = $this->createMockGrader('comp_ta', true);
        $graded_gradeable = $this->createMockGradedGradeable($submitter, [], 3, [$component_grader]);

        $controller = new GradeInquiryController($core);
        $this->invokeMethod($controller, 'notifyGradeInquiryEvent', $graded_gradeable, 'hw1', 'Reopening inquiry', 'reopen', 3);

        $expected_grader_url = 'http://localhost/courses/s26/csci1100/gradeable/hw1/grading/grade?who_id=anonCOMP1234567&anon_mode=true';
        $expected_student_url = 'http://localhost/courses/s26/csci1100/gradeable/hw1';

        self::assertCount(2, $this->sent_notifications);
        self::assertSame('comp_ta', $this->sent_notifications[0]->getNotifyTarget());
        self::assertSame($expected_grader_url, Notification::getUrl($core, $this->sent_notifications[0]->getNotifyMetadata()));
        self::assertStringNotContainsString('student_y', $this->sent_notifications[0]->getNotifyContent());
        self::assertSame('student_y', $this->sent_notifications[1]->getNotifyTarget());
        self::assertSame($expected_student_url, Notification::getUrl($core, $this->sent_notifications[1]->getNotifyMetadata()));

        self::assertCount(2, $this->sent_emails);
        self::assertStringContainsString('Click here for more info: ' . $expected_grader_url, $this->sent_emails[0]->getBody());
        self::assertStringNotContainsString('student_y', $this->sent_emails[0]->getSubject());
        self::assertStringNotContainsString('student_y', $this->sent_emails[0]->getBody());
        self::assertStringContainsString('Click here for more info: ' . $expected_student_url, $this->sent_emails[1]->getBody());
    }

    public function testNotifyGradeInquiryEventWithoutAnonIdFallsBackSafely(): void {
        $core = $this->createConfiguredCore(true, false, 'student_no_anon');

        /** @var \PHPUnit\Framework\MockObject\MockObject&Submitter $submitter */
        $submitter = $this->createMockModel(Submitter::class);
        $submitter->method('getId')->willReturn('student_no_anon');
        $submitter->method('getAnonId')->with('hw1')->willReturn('');
        $submitter->method('isTeam')->willReturn(false);
        $submitter->method('getTeam')->willReturn(null);

        $full_grader = $this->createMockGrader('instructor1', true);
        $graded_gradeable = $this->createMockGradedGradeable($submitter, [$full_grader]);

        $controller = new GradeInquiryController($core);
        $this->invokeMethod($controller, 'notifyGradeInquiryEvent', $graded_gradeable, 'hw1', 'Need review', 'reply', null);

        $expected_grader_url = 'http://localhost/courses/s26/csci1100/gradeable/hw1/grading/details';
        self::assertCount(2, $this->sent_notifications);
        self::assertSame($expected_grader_url, Notification::getUrl($core, $this->sent_notifications[0]->getNotifyMetadata()));
        self::assertCount(2, $this->sent_emails);
        self::assertStringContainsString('Click here for more info: ' . $expected_grader_url, $this->sent_emails[0]->getBody());
        self::assertStringContainsString('Direct submission link is unavailable; please locate this inquiry on the grading details page.', $this->sent_emails[0]->getBody());
        self::assertStringNotContainsString('Direct submission link is unavailable', $this->sent_emails[1]->getBody());
        self::assertStringNotContainsString('?', $this->sent_emails[0]->getBody());
        self::assertStringNotContainsString('student_no_anon', $this->sent_emails[0]->getSubject());
        self::assertStringNotContainsString('student_no_anon', $this->sent_emails[0]->getBody());
    }

    public function testNotifyGradeInquiryEventAnonIdExceptionFallsBackSafely(): void {
        $core = $this->createConfiguredCore(true, false, 'student_err_anon');

        /** @var \PHPUnit\Framework\MockObject\MockObject&Submitter $submitter */
        $submitter = $this->createMockModel(Submitter::class);
        $submitter->method('getId')->willReturn('student_err_anon');
        $submitter->method('getAnonId')->with('hw1')->willThrowException(new \RuntimeException('DB failure'));
        $submitter->method('isTeam')->willReturn(false);
        $submitter->method('getTeam')->willReturn(null);

        $full_grader = $this->createMockGrader('instructor1', true);
        $graded_gradeable = $this->createMockGradedGradeable($submitter, [$full_grader]);

        $controller = new GradeInquiryController($core);
        $this->invokeMethod($controller, 'notifyGradeInquiryEvent', $graded_gradeable, 'hw1', 'Need review', 'reply', null);

        $expected_grader_url = 'http://localhost/courses/s26/csci1100/gradeable/hw1/grading/details';
        self::assertCount(2, $this->sent_notifications);
        self::assertSame($expected_grader_url, Notification::getUrl($core, $this->sent_notifications[0]->getNotifyMetadata()));
        self::assertStringContainsString('- student', $this->sent_notifications[0]->getNotifyContent());
        self::assertStringNotContainsString('student_err_anon', $this->sent_notifications[0]->getNotifyContent());

        self::assertCount(2, $this->sent_emails);
        self::assertStringContainsString('Click here for more info: ' . $expected_grader_url, $this->sent_emails[0]->getBody());
        self::assertStringNotContainsString('student_err_anon', $this->sent_emails[0]->getSubject());
        self::assertStringNotContainsString('student_err_anon', $this->sent_emails[0]->getBody());
    }

    public function testNotifyGradeInquiryEventInstructorOnlyExcludesFullAccessGrader(): void {
        $core = $this->createConfiguredCore(true, false, 'student_restricted');

        /** @var \PHPUnit\Framework\MockObject\MockObject&\app\libraries\database\DatabaseQueries $queries */
        $queries = $core->getQueries();
        $queries->method('getAllGraders')->willReturn([
            $this->createMockGrader('instructor1', true, User::GROUP_INSTRUCTOR),
            $this->createMockGrader('full_ta', true, User::GROUP_FULL_ACCESS_GRADER),
            $this->createMockGrader('limited_ta', false, User::GROUP_LIMITED_ACCESS_GRADER),
        ]);

        /** @var \PHPUnit\Framework\MockObject\MockObject&Submitter $submitter */
        $submitter = $this->createMockModel(Submitter::class);
        $submitter->method('getId')->willReturn('student_restricted');
        $submitter->method('getAnonId')->with('hw1')->willReturn('anonINST1234567');
        $submitter->method('isTeam')->willReturn(false);
        $submitter->method('getTeam')->willReturn(null);

        $graded_gradeable = $this->createMockGradedGradeable(
            $submitter,
            [],
            null,
            [],
            User::GROUP_INSTRUCTOR
        );

        $controller = new GradeInquiryController($core);
        $this->invokeMethod($controller, 'notifyGradeInquiryEvent', $graded_gradeable, 'hw1', 'Restricted inquiry', 'new', null);

        self::assertCount(2, $this->sent_notifications);
        self::assertSame('instructor1', $this->sent_notifications[0]->getNotifyTarget());
        self::assertSame('student_restricted', $this->sent_notifications[1]->getNotifyTarget());

        self::assertCount(2, $this->sent_emails);
        self::assertSame('instructor1', $this->sent_emails[0]->getUserId());
        self::assertSame('student_restricted', $this->sent_emails[1]->getUserId());
    }

    public function testNotifyGradeInquiryEventHistoricalIneligibleGraderFallsBackToAllGraders(): void {
        $core = $this->createConfiguredCore(true, false, 'student_hist');

        $historical_ta = $this->createMockGrader('historical_full_ta', true, User::GROUP_FULL_ACCESS_GRADER);
        $instructor = $this->createMockGrader('instructor1', true, User::GROUP_INSTRUCTOR);
        $other_ta = $this->createMockGrader('other_full_ta', true, User::GROUP_FULL_ACCESS_GRADER);
        $limited_ta = $this->createMockGrader('limited_ta', false, User::GROUP_LIMITED_ACCESS_GRADER);

        /** @var \PHPUnit\Framework\MockObject\MockObject&\app\libraries\database\DatabaseQueries $queries */
        $queries = $core->getQueries();
        $queries->expects(self::once())->method('getAllGraders')->willReturn([
            $instructor,
            $historical_ta,
            $other_ta,
            $limited_ta,
        ]);

        /** @var \PHPUnit\Framework\MockObject\MockObject&Submitter $submitter */
        $submitter = $this->createMockModel(Submitter::class);
        $submitter->method('getId')->willReturn('student_hist');
        $submitter->method('getAnonId')->with('hw1')->willReturn('anonHIST1234567');
        $submitter->method('isTeam')->willReturn(false);
        $submitter->method('getTeam')->willReturn(null);

        $graded_gradeable = $this->createMockGradedGradeable(
            $submitter,
            [$historical_ta],
            null,
            [],
            User::GROUP_INSTRUCTOR
        );

        $controller = new GradeInquiryController($core);
        $this->invokeMethod($controller, 'notifyGradeInquiryEvent', $graded_gradeable, 'hw1', 'Need instructor review', 'new', null);

        $expected_grader_url = 'http://localhost/courses/s26/csci1100/gradeable/hw1/grading/grade?who_id=anonHIST1234567&anon_mode=true';
        self::assertCount(2, $this->sent_notifications);
        self::assertSame('instructor1', $this->sent_notifications[0]->getNotifyTarget());
        self::assertSame($expected_grader_url, Notification::getUrl($core, $this->sent_notifications[0]->getNotifyMetadata()));
        self::assertSame('student_hist', $this->sent_notifications[1]->getNotifyTarget());

        self::assertCount(2, $this->sent_emails);
        self::assertSame('instructor1', $this->sent_emails[0]->getUserId());
        self::assertStringContainsString('Click here for more info: ' . $expected_grader_url, $this->sent_emails[0]->getBody());
        self::assertSame('student_hist', $this->sent_emails[1]->getUserId());
    }

    public function testNotifyGradeInquiryEventHistoricalLimitedOnlyFallsBackToAllGraders(): void {
        $core = $this->createConfiguredCore(true, false, 'student_lim');

        $limited_ta = $this->createMockGrader('limited_ta', false, User::GROUP_LIMITED_ACCESS_GRADER);
        $full_ta = $this->createMockGrader('full_ta', true, User::GROUP_FULL_ACCESS_GRADER);

        /** @var \PHPUnit\Framework\MockObject\MockObject&\app\libraries\database\DatabaseQueries $queries */
        $queries = $core->getQueries();
        $queries->expects(self::once())->method('getAllGraders')->willReturn([
            $limited_ta,
            $full_ta,
        ]);

        /** @var \PHPUnit\Framework\MockObject\MockObject&Submitter $submitter */
        $submitter = $this->createMockModel(Submitter::class);
        $submitter->method('getId')->willReturn('student_lim');
        $submitter->method('getAnonId')->with('hw1')->willReturn('anonLIM12345678');
        $submitter->method('isTeam')->willReturn(false);
        $submitter->method('getTeam')->willReturn(null);

        $graded_gradeable = $this->createMockGradedGradeable($submitter, [$limited_ta]);

        $controller = new GradeInquiryController($core);
        $this->invokeMethod($controller, 'notifyGradeInquiryEvent', $graded_gradeable, 'hw1', 'Need full grader', 'reply', null);

        self::assertCount(2, $this->sent_notifications);
        self::assertSame('full_ta', $this->sent_notifications[0]->getNotifyTarget());
        self::assertSame('student_lim', $this->sent_notifications[1]->getNotifyTarget());
        self::assertCount(2, $this->sent_emails);
        self::assertSame('full_ta', $this->sent_emails[0]->getUserId());
    }

    public function testNotifyGradeInquiryEventComponentIneligibleGraderFallsBackAndDeduplicatesTeam(): void {
        $core = $this->createConfiguredCore(true, false, 'student_a');

        $ineligible_ta = $this->createMockGrader('comp_ta', true, User::GROUP_FULL_ACCESS_GRADER);
        $instructor = $this->createMockGrader('instructor1', true, User::GROUP_INSTRUCTOR);

        /** @var \PHPUnit\Framework\MockObject\MockObject&\app\libraries\database\DatabaseQueries $queries */
        $queries = $core->getQueries();
        $queries->expects(self::once())->method('getAllGraders')->willReturn([
            $ineligible_ta,
            $instructor,
        ]);

        /** @var \PHPUnit\Framework\MockObject\MockObject&Team $team */
        $team = $this->createMockModel(Team::class);
        $team->method('getMemberUserIds')->willReturn(['student_a', 'student_a', '', 'student_b']);

        /** @var \PHPUnit\Framework\MockObject\MockObject&Submitter $submitter */
        $submitter = $this->createMockModel(Submitter::class);
        $submitter->method('getId')->willReturn('1_student_a');
        $submitter->method('getAnonId')->with('hw1')->willReturn('teamAnonCOMP123');
        $submitter->method('isTeam')->willReturn(true);
        $submitter->method('getTeam')->willReturn($team);

        $graded_gradeable = $this->createMockGradedGradeable(
            $submitter,
            [],
            7,
            [$ineligible_ta],
            User::GROUP_INSTRUCTOR
        );

        $controller = new GradeInquiryController($core);
        $this->invokeMethod($controller, 'notifyGradeInquiryEvent', $graded_gradeable, 'hw1', 'Component inquiry', 'new', 7);

        self::assertCount(3, $this->sent_notifications);
        self::assertSame('instructor1', $this->sent_notifications[0]->getNotifyTarget());
        self::assertSame('student_a', $this->sent_notifications[1]->getNotifyTarget());
        self::assertSame('student_b', $this->sent_notifications[2]->getNotifyTarget());
        self::assertCount(3, $this->sent_emails);
    }

    public function testNotifyGradeInquiryEventMissingComponentDoesNotCrash(): void {
        $core = $this->createConfiguredCore(true, false, 'student_mc');

        /** @var \PHPUnit\Framework\MockObject\MockObject&Submitter $submitter */
        $submitter = $this->createMockModel(Submitter::class);
        $submitter->method('getId')->willReturn('student_mc');
        $submitter->method('getAnonId')->with('hw1')->willReturn('anonMC123456789');
        $submitter->method('isTeam')->willReturn(false);
        $submitter->method('getTeam')->willReturn(null);

        /** @var \PHPUnit\Framework\MockObject\MockObject&Gradeable $gradeable */
        $gradeable = $this->createMockModel(Gradeable::class);
        $gradeable->method('getId')->willReturn('hw1');
        $gradeable->method('getTitle')->willReturn('Homework 1');
        $gradeable->method('getMinGradingGroup')->willReturn(User::GROUP_LIMITED_ACCESS_GRADER);
        $gradeable->method('getComponent')->with(999)->willThrowException(new \InvalidArgumentException('Component id did not exist in gradeable'));

        $instructor = $this->createMockGrader('instructor1', true, User::GROUP_INSTRUCTOR);

        /** @var \PHPUnit\Framework\MockObject\MockObject&TaGradedGradeable $ta_graded */
        $ta_graded = $this->createMockModel(TaGradedGradeable::class);
        $ta_graded->method('getVisibleGraders')->willReturn([]);
        $ta_graded->method('getGraders')->willReturn([]);
        $ta_graded->method('getGradedComponentContainers')->willReturn([]);

        /** @var \PHPUnit\Framework\MockObject\MockObject&\app\libraries\database\DatabaseQueries $queries */
        $queries = $core->getQueries();
        $queries->expects(self::once())->method('getAllGraders')->willReturn([$instructor]);

        /** @var \PHPUnit\Framework\MockObject\MockObject&GradedGradeable $graded_gradeable */
        $graded_gradeable = $this->createMockModel(GradedGradeable::class);
        $graded_gradeable->method('hasTaGradingInfo')->willReturn(true);
        $graded_gradeable->method('getOrCreateTaGradedGradeable')->willReturn($ta_graded);
        $graded_gradeable->method('getTaGradedGradeable')->willReturn($ta_graded);
        $graded_gradeable->method('getSubmitter')->willReturn($submitter);
        $graded_gradeable->method('getGradeable')->willReturn($gradeable);

        $controller = new GradeInquiryController($core);
        $this->invokeMethod($controller, 'notifyGradeInquiryEvent', $graded_gradeable, 'hw1', 'Stale component', 'reply', 999);

        self::assertCount(2, $this->sent_notifications);
        self::assertSame('instructor1', $this->sent_notifications[0]->getNotifyTarget());
        self::assertSame('student_mc', $this->sent_notifications[1]->getNotifyTarget());
        self::assertStringNotContainsString('for component,', $this->sent_emails[0]->getBody());
    }

    public function testNotifyGradeInquiryEventWhitespaceAnonIdFallsBackSafely(): void {
        $core = $this->createConfiguredCore(true, false, 'student_ws_anon');

        /** @var \PHPUnit\Framework\MockObject\MockObject&Submitter $submitter */
        $submitter = $this->createMockModel(Submitter::class);
        $submitter->method('getId')->willReturn('student_ws_anon');
        $submitter->method('getAnonId')->with('hw1')->willReturn('   ');
        $submitter->method('isTeam')->willReturn(false);
        $submitter->method('getTeam')->willReturn(null);

        $full_grader = $this->createMockGrader('instructor1', true);
        $graded_gradeable = $this->createMockGradedGradeable($submitter, [$full_grader]);

        $controller = new GradeInquiryController($core);
        $this->invokeMethod($controller, 'notifyGradeInquiryEvent', $graded_gradeable, 'hw1', 'Need review', 'reply', null);

        $expected_grader_url = 'http://localhost/courses/s26/csci1100/gradeable/hw1/grading/details';
        self::assertCount(2, $this->sent_notifications);
        self::assertSame($expected_grader_url, Notification::getUrl($core, $this->sent_notifications[0]->getNotifyMetadata()));
        self::assertStringContainsString('- student', $this->sent_notifications[0]->getNotifyContent());
        self::assertStringNotContainsString('student_ws_anon', $this->sent_notifications[0]->getNotifyContent());
        self::assertStringContainsString('Direct submission link is unavailable', $this->sent_emails[0]->getBody());
        self::assertStringNotContainsString('Direct submission link is unavailable', $this->sent_emails[1]->getBody());
    }

    public function testNotifyGradeInquiryEventNotificationFailureStillSendsEmails(): void {
        $core = $this->createMockCore([
            'semester' => 's26',
            'course' => 'csci1100',
            'base_url' => 'http://localhost/',
        ], [
            'no_user' => true,
        ]);

        /** @var \PHPUnit\Framework\MockObject\MockObject&User $acting_user */
        $acting_user = $this->createMockModel(User::class);
        $acting_user->method('getId')->willReturn('student_nf');
        $acting_user->method('accessGrading')->willReturn(false);
        $acting_user->method('accessFullGrading')->willReturn(false);

        /** @var \PHPUnit\Framework\MockObject\MockObject&Core $core */
        $core->method('getUser')->willReturn($acting_user);
        $core->method('buildCourseUrl')->willReturnCallback(
            fn (array $parts = []): string => 'http://localhost/courses/s26/csci1100/' . implode('/', $parts)
        );
        /** @var \PHPUnit\Framework\MockObject\MockObject&\app\libraries\Access $access */
        $access = $core->getAccess();
        $access->method('checkGroupPrivilege')->willReturnCallback(
            fn (int $check, int $minimum): bool => $check <= $minimum
        );
        /** @var \PHPUnit\Framework\MockObject\MockObject&\app\models\Config $config */
        $config = $core->getConfig();
        $config->method('isEmailEnabled')->willReturn(true);

        $sent_emails = [];
        $notification_factory = $this->createMock(NotificationFactory::class);
        $notification_factory->expects(self::once())
            ->method('sendNotifications')
            ->willThrowException(new \RuntimeException('DB down'));
        $notification_factory->expects(self::once())
            ->method('sendEmails')
            ->willReturnCallback(function (array $emails) use (&$sent_emails): int {
                $sent_emails = $emails;
                return count($emails);
            });
        $core->method('getNotificationFactory')->willReturn($notification_factory);

        /** @var \PHPUnit\Framework\MockObject\MockObject&Submitter $submitter */
        $submitter = $this->createMockModel(Submitter::class);
        $submitter->method('getId')->willReturn('student_nf');
        $submitter->method('getAnonId')->with('hw1')->willReturn('anonNF123456789');
        $submitter->method('isTeam')->willReturn(false);
        $submitter->method('getTeam')->willReturn(null);

        $full_grader = $this->createMockGrader('instructor1', true);
        $graded_gradeable = $this->createMockGradedGradeable($submitter, [$full_grader]);

        $controller = new GradeInquiryController($core);
        $this->invokeMethod($controller, 'notifyGradeInquiryEvent', $graded_gradeable, 'hw1', 'Hello', 'new', null);

        self::assertCount(2, $sent_emails);
    }
}
