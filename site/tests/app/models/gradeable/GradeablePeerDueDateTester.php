<?php

declare(strict_types=1);

namespace tests\app\models\gradeable;

use app\libraries\GradeableType;
use app\models\gradeable\Gradeable;
use app\models\gradeable\GradeableUtils;
use tests\BaseUnitTest;

class GradeablePeerDueDateTester extends BaseUnitTest {
    /**
     * @param array<string, mixed> $overrides
     */
    private function createElectronicGradeable(array $overrides = []): Gradeable {
        $core = $this->createMockCore(['use_mock_time' => true]);
        $tz = $core->getConfig()->getTimezone();
        $core->getUser()->method('getUsableTimeZone')->willReturn($tz);

        $defaults = [
            'id' => 'peer_hw',
            'title' => 'Peer Homework',
            'instructions_url' => '',
            'ta_instructions' => '',
            'type' => GradeableType::ELECTRONIC_FILE,
            'grader_assignment_method' => 0,
            'min_grading_group' => 3,
            'syllabus_bucket' => 'homework',
            'autograding_config_path' => '/path/to/autograding',
            'vcs' => false,
            'using_subdirectory' => false,
            'vcs_subdirectory' => '',
            'vcs_partial_path' => '',
            'vcs_host_type' => GradeableUtils::VCS_TYPE_NONE,
            'team_assignment' => false,
            'team_size_max' => 1,
            'ta_grading' => true,
            'student_view' => true,
            'student_view_after_grades' => false,
            'student_download' => true,
            'student_submit' => true,
            'has_due_date' => true,
            'has_release_date' => true,
            'late_submission_allowed' => true,
            'precision' => 0.5,
            'grade_inquiry_allowed' => true,
            'grade_inquiry_per_component_allowed' => false,
            'discussion_based' => false,
            'discussion_thread_ids' => '',
            'ta_view_start_date' => new \DateTime('2000-01-01 23:59:59', $tz),
            'grade_start_date' => new \DateTime('2000-01-10 23:59:59', $tz),
            'grade_due_date' => new \DateTime('2000-01-15 23:59:59', $tz),
            'grade_released_date' => new \DateTime('2000-01-15 23:59:59', $tz),
            'team_lock_date' => new \DateTime('2000-01-05 23:59:59', $tz),
            'submission_open_date' => new \DateTime('2000-01-02 23:59:59', $tz),
            'submission_due_date' => new \DateTime('2000-01-05 23:59:59', $tz),
            'late_days' => 2,
            'grade_inquiry_start_date' => new \DateTime('2000-01-16 23:59:59', $tz),
            'grade_inquiry_due_date' => new \DateTime('2000-01-20 23:59:59', $tz),
            'allowed_minutes' => null,
            'depends_on' => null,
            'depends_on_points' => null,
            'allow_custom_marks' => true,
            'any_manual_grades' => false,
            'score_notifications_sent' => 0,
            'release_notifications_sent' => false,
        ];

        return new Gradeable($core, array_merge($defaults, $overrides));
    }

    public function testPeerGradeDueDateDefaultsToNull(): void {
        $gradeable = $this->createElectronicGradeable();
        $this->assertNull($gradeable->getPeerGradeDueDate());
        $this->assertNull($gradeable->getDateStrings()['peer_grade_due_date']);
    }

    public function testPeerGradeDueDateCanBeSetFromString(): void {
        $gradeable = $this->createElectronicGradeable(
            [
                'peer_grade_due_date' => '2026-12-31 23:59:59',
            ]
        );
        $due_date = $gradeable->getPeerGradeDueDate();
        $this->assertNotNull($due_date);
        $this->assertSame('2026-12-31 23:59:59', $due_date->format('Y-m-d H:i:s'));
    }

    public function testPeerGradeDueDateCanBeClearedWithEmptyString(): void {
        $gradeable = $this->createElectronicGradeable(
            [
                'peer_grade_due_date' => '2026-12-31 23:59:59',
            ]
        );
        $this->assertNotNull($gradeable->getPeerGradeDueDate());

        $dates = $gradeable->getDates();
        $dates['peer_grade_due_date'] = '';
        $gradeable->setDates($dates);

        $this->assertNull($gradeable->getPeerGradeDueDate());
        $this->assertNull($gradeable->getDateStrings(false)['peer_grade_due_date']);
    }

    public function testClearingRequiredDateDoesNotBecomeNull(): void {
        $gradeable = $this->createElectronicGradeable();
        $dates = $gradeable->getDates();
        $dates['ta_view_start_date'] = '';
        $gradeable->setDates($dates);

        $this->assertInstanceOf(\DateTime::class, $gradeable->getTaViewStartDate());
    }
}
