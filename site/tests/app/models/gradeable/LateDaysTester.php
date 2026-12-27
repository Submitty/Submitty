<?php

namespace tests\app\models\gradeable;

use app\libraries\Core;
use app\libraries\DateUtils;
use app\libraries\GradeableType;
use app\models\gradeable\AutoGradedGradeable;
use app\models\gradeable\AutoGradedVersion;
use app\models\gradeable\Gradeable;
use app\models\gradeable\GradedGradeable;
use app\models\gradeable\LateDayInfo;
use app\models\gradeable\LateDays;
use app\models\gradeable\Submitter;
use app\models\User;
use tests\BaseUnitTest;

class LateDaysTester extends BaseUnitTest {
    private function mockGradedGradeable(string $gradeable_id, string $due_date, int $late_days, string $submission_date, int $late_day_exception) {
        $gradeable = $this->createMockModel(Gradeable::class);
        $gradeable->method('getSubmissionDueDate')->willReturn(new \DateTime($due_date));
        $gradeable->method('getLateDays')->willReturn($late_days);
        $gradeable->method('getId')->willReturn($gradeable_id);
        $gradeable->method('getType')->willReturn(GradeableType::ELECTRONIC_FILE);
        $gradeable->method('hasDueDate')->willReturn(true);

        $auto_graded_gradeable = $this->createMockModel(AutoGradedGradeable::class);
        if ($submission_date !== '') {
            $auto_graded_version = $this->createMockModel(AutoGradedVersion::class);
            $auto_graded_version->method('getSubmissionTime')->willReturn(new \DateTime($submission_date));
            $auto_graded_version->method('getDaysLate')->willReturn(DateUtils::calculateDayDiff($due_date, $submission_date));
            $auto_graded_gradeable->method('getActiveVersionInstance')->willReturn($auto_graded_version);
            $auto_graded_gradeable->method('hasActiveVersion')->willReturn(true);
        }
        else {
            $auto_graded_gradeable->method('getActiveVersionInstance')->willReturn(null);
            $auto_graded_gradeable->method('hasActiveVersion')->willReturn(false);
        }

        $submitter = $this->createMock(Submitter::class);
        $submitter->method('hasUser')->willReturn(true);
        $submitter->method('getId')->willReturn('testuser');

        $graded_gradeable = $this->createMockModel(GradedGradeable::class);
        $graded_gradeable->method('getGradeable')->willReturn($gradeable);
        $graded_gradeable->method('getGradeableId')->willReturn($gradeable_id);
        $graded_gradeable->method('getSubmitter')->willReturn($submitter);
        $graded_gradeable->method('getAutoGradedGradeable')->willReturn($auto_graded_gradeable);
        $graded_gradeable->method('getLateDayException')->willReturn($late_day_exception);

        return $graded_gradeable;
    }

    private function mockCore(int $default_late_days, array $updates, array $cache = []) {
        $core = $this->createMockCore([], [], [
            'getLateDayUpdates' => $updates,
            'getLateDayCacheForUser' => $cache
        ]);

        $core->getConfig()->method('getDefaultStudentLateDays')->willReturn($default_late_days);

        return $core;
    }

    private function mockUser(string $user_id) {
        $user = $this->createMockModel(User::class);
        $user->method('getId')->willReturn($user_id);
        return $user;
    }

    private function mockGradedGradeables() {
        $due_date_m1d = '9-10-2010 11:59:59';
        $due_date = '10-10-2010 11:59:59';
        $due_date_p1d = '11-10-2010 11:59:59';
        $due_date_p2d = '12-10-2010 11:59:59';

        $on_time = $this->mockGradedGradeable('on_time', $due_date, 3, $due_date_m1d, 0);
        $on_time_exceptions = $this->mockGradedGradeable('on_time_exception', $due_date, 3, $due_date_p1d, 1);

        // Uses 1 late day
        $late = $this->mockGradedGradeable('late', $due_date, 3, $due_date_p1d, 0);

        // Uses 1 late day
        $late_exception = $this->mockGradedGradeable('late_exception', $due_date_m1d, 3, $due_date_p1d, 1);

        // Uses 0 late days
        $bad_for_gradeable = $this->mockGradedGradeable('bad_for_gradeable', $due_date, 0, $due_date_p1d, 0);

        // Uses 0 late days
        $bad_for_term = $this->mockGradedGradeable('bad_for_term', $due_date, 3, '10-10-2222 11:59:59', 0);

        // Add another on time / late gradeable at the end to make sure that bad status doesn't affect future gradeables
        $on_time1 = $this->mockGradedGradeable('on_time1', $due_date_p1d, 3, $due_date_m1d, 0);

        // Uses 1 late day
        $late1 = $this->mockGradedGradeable('late1', $due_date_p1d, 3, $due_date_p2d, 0);


        // Total late days used: 3
        return [$late_exception, $bad_for_gradeable, $bad_for_term, $late, $on_time, $on_time_exceptions, $late1, $on_time1];
    }

    private function createMockCache(array $graded_gradeables, int $late_days, array $updates): array {
        $late_day_cache = [];
        $late_days_remaining = $late_days;
        $late_days_used = 0;

        usort($updates, function (array $a, array $b) {
            return $b['since_timestamp'] - $a['since_timestamp'];
        });

        $i = 0;
        // Visit every gradeable_id key until the end of the array
        while ($i < count($graded_gradeables)) {
            $gg = $graded_gradeables[$i];

            if (count($updates) > 0 && $gg->getGradeable()->getSubmissionDueDate() >= end($updates)) {
                $update = array_pop($updates);

                $new_late_days_available = $update['allowed_late_days'];
                $diff = $new_late_days_available - ($late_days_remaining + $late_days_used);
                $late_days_change = $diff;
                $late_days_remaining = max(0, $late_days_remaining + $diff);

                $late_day_cache[] = [
                    'late_day_date' => $update['since_timestamp'],
                    'late_days_remaining' => $late_days_remaining,
                    'late_days_change' => $late_days_change
                ];

                continue;
            }

            $auto_gg = $gg->getAutoGradedGradeable();
            $submission_days_late = $auto_gg->hasActiveVersion() ? $auto_gg->getActiveVersionInstance()->getDaysLate() : 0;
            $late_day_exceptions = $gg->getLateDayException();
            $assignment_budget = min($gg->getGradeable()->getLateDays(), $late_days_remaining) + $late_day_exceptions;

            $late_days_change = 0;
            // clamp the days charged to be the days late minus exceptions above zero.
            if ($submission_days_late <= $assignment_budget) {
                $late_days_change = -max(0, min($submission_days_late, $assignment_budget) - $late_day_exceptions);
            }

            $late_day_cache[$gg->getGradeableId()] = [
                'late_days_allowed' => $gg->getGradeable()->getLateDays(),
                'late_day_date' => $gg->getGradeable()->getSubmissionDueDate(),
                'submission_days_late' => $submission_days_late,
                'late_day_exceptions' => $late_day_exceptions,
                'late_days_remaining' => $late_days_remaining,
                'late_days_change' => $late_days_change
            ];

            $late_days_remaining += $late_days_change;
            $late_days_used -= $late_days_change;
            $i++;
        }

        return $late_day_cache;
    }

    private function makeTestLateDays(int $initial_late_days = 5, array $updates = []): LateDays {
        $graded_gradeables = $this->mockGradedGradeables();
        $cache = $this->createMockCache($graded_gradeables, $initial_late_days, $updates);
        $core = $this->mockCore($initial_late_days, $updates, $cache);

        return new LateDays($core, $this->mockUser('testuser'), $graded_gradeables);
    }

    private function mockGradeable(string $gradeable_id) {
        $gradeable = $this->createMockModel(Gradeable::class);
        $gradeable->method('getId')->willReturn($gradeable_id);
        return $gradeable;
    }

    public function testNoUpdates() {
        $late_days = $this->makeTestLateDays();
        $this->assertEquals(2, $late_days->getLateDaysRemaining());
        $this->assertEquals(3, $late_days->getLateDaysUsed());

        // Since the lateDayInfoTest tests most of the behavior, we must test that the cumulative construction works
        // The constructor exhaustively implicitly tests the 'getLateDaysRemainingByContext'
        $this->assertEquals(LateDayInfo::STATUS_LATE, $late_days->getLateDayInfoByGradeable($this->mockGradeable('late1'))->getStatus());
    }

    public function testWithUpdates() {
        $updates = [
            [
                'since_timestamp' => new \DateTime('11-10-2010 11:59:58'),
                'allowed_late_days' => 3
            ]
        ];
        $late_days = $this->makeTestLateDays(2, $updates);

        // Since we got an extra late day as of due date, we should not be late status
        $this->assertEquals(LateDayInfo::STATUS_LATE, $late_days->getLateDayInfoByGradeable($this->mockGradeable('late1'))->getStatus(), 'Late day updates not applied correctly');
    }

    public function testFilterCanView() {
        // Since this entire function is a logical expression, the testing is only
        //   done for regression testing for the critical (unprivileged) user
        $core = $this->createMockModel(Core::class);

        $user = $this->createMockModel(User::class);
        $user->method('accessAdmin')->willReturn(false);
        $user->method('accessGrading')->willReturn(false);
        $core->method('getUser')->willReturn($user);

        $gradeable = $this->createMockModel(Gradeable::class);
        $gradeable->method('getType')->willReturn(\app\libraries\GradeableType::CHECKPOINTS);
        $this->assertFalse(LateDays::filterCanView($core, $gradeable));

        $gradeable = $this->createMockModel(Gradeable::class);
        $gradeable->method('getType')->willReturn(\app\libraries\GradeableType::ELECTRONIC_FILE);
        $gradeable->method('isStudentSubmit')->willReturn(false);
        $gradeable->method('hasDueDate')->willReturn(true);
        $gradeable->method('isLateSubmissionAllowed')->willReturn(true);
        $this->assertFalse(LateDays::filterCanView($core, $gradeable));

        $gradeable = $this->createMockModel(Gradeable::class);
        $gradeable->method('getType')->willReturn(\app\libraries\GradeableType::ELECTRONIC_FILE);
        $gradeable->method('isStudentSubmit')->willReturn(true);
        $gradeable->method('hasDueDate')->willReturn(false);
        $gradeable->method('isLateSubmissionAllowed')->willReturn(true);
        $this->assertFalse(LateDays::filterCanView($core, $gradeable));

        $gradeable = $this->createMockModel(Gradeable::class);
        $gradeable->method('getType')->willReturn(\app\libraries\GradeableType::ELECTRONIC_FILE);
        $gradeable->method('isStudentSubmit')->willReturn(true);
        $gradeable->method('hasDueDate')->willReturn(true);
        $gradeable->method('isLateSubmissionAllowed')->willReturn(false);
        $this->assertFalse(LateDays::filterCanView($core, $gradeable));

        $gradeable = $this->createMockModel(Gradeable::class);
        $gradeable->method('getType')->willReturn(\app\libraries\GradeableType::ELECTRONIC_FILE);
        $gradeable->method('isStudentSubmit')->willReturn(true);
        $gradeable->method('hasDueDate')->willReturn(true);
        $gradeable->method('isLateSubmissionAllowed')->willReturn(true);
        $gradeable->method('hasAutoGradingConfig')->willReturn(false);
        $this->assertFalse(LateDays::filterCanView($core, $gradeable));

        $gradeable = $this->createMockModel(Gradeable::class);
        $gradeable->method('getType')->willReturn(\app\libraries\GradeableType::ELECTRONIC_FILE);
        $gradeable->method('isStudentSubmit')->willReturn(true);
        $gradeable->method('hasDueDate')->willReturn(true);
        $gradeable->method('isLateSubmissionAllowed')->willReturn(true);
        $gradeable->method('hasAutoGradingConfig')->willReturn(true);
        $gradeable->method('isStudentView')->willReturn(false);
        $this->assertFalse(LateDays::filterCanView($core, $gradeable));

        $gradeable = $this->createMockModel(Gradeable::class);
        $gradeable->method('getType')->willReturn(\app\libraries\GradeableType::ELECTRONIC_FILE);
        $gradeable->method('isStudentSubmit')->willReturn(true);
        $gradeable->method('hasDueDate')->willReturn(true);
        $gradeable->method('isLateSubmissionAllowed')->willReturn(true);
        $gradeable->method('hasAutoGradingConfig')->willReturn(true);
        $gradeable->method('isStudentView')->willReturn(true);
        $gradeable->method('isTaViewOpen')->willReturn(false);
        $this->assertFalse(LateDays::filterCanView($core, $gradeable));

        $gradeable = $this->createMockModel(Gradeable::class);
        $gradeable->method('getType')->willReturn(\app\libraries\GradeableType::ELECTRONIC_FILE);
        $gradeable->method('isStudentSubmit')->willReturn(true);
        $gradeable->method('hasDueDate')->willReturn(true);
        $gradeable->method('isLateSubmissionAllowed')->willReturn(true);
        $gradeable->method('hasAutoGradingConfig')->willReturn(true);
        $gradeable->method('isStudentView')->willReturn(true);
        $gradeable->method('isTaViewOpen')->willReturn(true);
        $gradeable->method('isSubmissionOpen')->willReturn(false);
        $this->assertFalse(LateDays::filterCanView($core, $gradeable));

        $gradeable = $this->createMockModel(Gradeable::class);
        $gradeable->method('getType')->willReturn(\app\libraries\GradeableType::ELECTRONIC_FILE);
        $gradeable->method('isStudentSubmit')->willReturn(true);
        $gradeable->method('hasDueDate')->willReturn(true);
        $gradeable->method('isLateSubmissionAllowed')->willReturn(true);
        $gradeable->method('hasAutoGradingConfig')->willReturn(true);
        $gradeable->method('isStudentView')->willReturn(true);
        $gradeable->method('isTaViewOpen')->willReturn(true);
        $gradeable->method('isSubmissionOpen')->willReturn(true);
        $this->assertTrue(LateDays::filterCanView($core, $gradeable));
    }

    public function testGetGradeablesByStatus() {
        $late_days = $this->makeTestLateDays();
        $this->assertEquals(['on_time', 'on_time_exception', 'on_time1'], $late_days->getGradeableIdsByStatus(\app\models\gradeable\LateDayInfo::STATUS_GOOD));
        $this->assertEquals(['late_exception', 'late', 'late1'], $late_days->getGradeableIdsByStatus(\app\models\gradeable\LateDayInfo::STATUS_LATE));
        $this->assertEquals(['bad_for_gradeable', 'bad_for_term'], $late_days->getGradeableIdsByStatus(\app\models\gradeable\LateDayInfo::STATUS_BAD));
    }

    public function testGetLatestValidVersionFirstGradeableUsesPreChargeBalance(): void {
        $hw1 = $this->mockGradedGradeable('hw1', '10-10-2010 11:59:59', 3, '11-10-2010 11:59:59', 0);
        $core = $this->mockCore(3, []);
        $core->getQueries()->expects($this->once())
            ->method('getLatestValidGradeableVersion')
            ->with($hw1, 'testuser', 3, 'testuser')
            ->willReturn(2);

        $late_days = new LateDays($core, $this->mockUser('testuser'), [$hw1]);
        $this->assertSame(2, $late_days->getLatestValidVersion($hw1));
    }

    public function testGetLatestValidVersionUsesPreviousEventBalance(): void {
        $hw1 = $this->mockGradedGradeable('hw1', '10-10-2010 11:59:59', 3, '12-10-2010 11:59:59', 0);
        $hw2 = $this->mockGradedGradeable('hw2', '20-10-2010 11:59:59', 3, '25-10-2010 11:59:59', 0);
        $core = $this->mockCore(5, []);
        $core->getQueries()->expects($this->once())
            ->method('getLatestValidGradeableVersion')
            ->with($hw2, 'testuser', 3, 'testuser')
            ->willReturn(1);

        $late_days = new LateDays($core, $this->mockUser('testuser'), [$hw2, $hw1]);
        $this->assertSame(1, $late_days->getLatestValidVersion($hw2));
    }

    public function testGetLatestValidVersionWithPriorLateDayUpdate(): void {
        $hw1 = $this->mockGradedGradeable('hw1', '10-10-2010 11:59:59', 5, '13-10-2010 11:59:59', 0);
        $updates = [
            [
                'since_timestamp' => new \DateTime('09-10-2010 11:59:59'),
                'allowed_late_days' => 4
            ]
        ];
        $core = $this->mockCore(1, $updates);
        $core->getQueries()->expects($this->once())
            ->method('getLatestValidGradeableVersion')
            ->with($hw1, 'testuser', 4, 'testuser')
            ->willReturn(3);

        $late_days = new LateDays($core, $this->mockUser('testuser'), [$hw1]);
        $this->assertSame(3, $late_days->getLatestValidVersion($hw1));
    }

    public function testGetLatestValidVersionSingleCachedGradeable(): void {
        $hw2 = $this->mockGradedGradeable('hw2', '20-10-2010 11:59:59', 3, '21-10-2010 11:59:59', 0);
        $cache = [
            'hw2' => [
                'late_days_allowed' => 3,
                'late_day_date' => new \DateTime('20-10-2010 11:59:59'),
                'submission_days_late' => 1,
                'late_day_exceptions' => 0,
                'late_days_remaining' => 1,
                'late_days_change' => -1
            ]
        ];
        $core = $this->mockCore(5, [], $cache);
        $core->getQueries()->expects($this->once())
            ->method('getLatestValidGradeableVersion')
            ->with($hw2, 'testuser', 2, 'testuser')
            ->willReturn(2);

        $late_days = new LateDays($core, $this->mockUser('testuser'), [$hw2]);
        $this->assertSame(2, $late_days->getLatestValidVersion($hw2));
    }

    public function testGetLatestValidVersionMissingGradeableFallsBackToContext(): void {
        $hw1 = $this->mockGradedGradeable('hw1', '10-10-2010 11:59:59', 3, '12-10-2010 11:59:59', 0);
        $hw2 = $this->mockGradedGradeable('hw2', '20-10-2010 11:59:59', 3, '25-10-2010 11:59:59', 0);
        $core = $this->mockCore(5, []);
        $core->getQueries()->expects($this->once())
            ->method('getLatestValidGradeableVersion')
            ->with($hw2, 'testuser', 3, 'testuser')
            ->willReturn(0);

        $late_days = new LateDays($core, $this->mockUser('testuser'), [$hw1]);
        $this->assertSame(0, $late_days->getLatestValidVersion($hw2));
    }

    public function testGetLatestValidVersionPrefersCurrentCachedBalanceOverFilteredPredecessor(): void {
        $hw2 = $this->mockGradedGradeable('hw2', '20-10-2010 11:59:59', 2, '22-10-2010 11:59:59', 0);
        $updates = [
            [
                'since_timestamp' => new \DateTime('05-10-2010 11:59:59'),
                'allowed_late_days' => 1
            ]
        ];
        // Cached history reflects an omitted assignment spending 1 day before hw2
        $cache = [
            1 => [
                'late_day_date' => new \DateTime('05-10-2010 11:59:59'),
                'late_days_remaining' => 1,
                'late_days_change' => 1
            ],
            'hw2' => [
                'late_days_allowed' => 2,
                'late_day_date' => new \DateTime('20-10-2010 11:59:59'),
                'submission_days_late' => 2,
                'late_day_exceptions' => 0,
                'late_days_remaining' => 0,
                'late_days_change' => 0
            ]
        ];
        $core = $this->mockCore(0, $updates, $cache);
        $core->getQueries()->expects($this->once())
            ->method('getLatestValidGradeableVersion')
            ->with($hw2, 'testuser', 0, 'testuser')
            ->willReturn(1);

        $late_days = new LateDays($core, $this->mockUser('testuser'), [$hw2]);
        $this->assertSame(1, $late_days->getLatestValidVersion($hw2));
    }

    public function testFromUserIncludesHiddenLedgerGradeablesAndCurrentGradeable(): void {
        $prev_gg = $this->mockGradedGradeable('prev_hidden', '10-10-2010 11:59:59', 1, '11-10-2010 11:59:59', 0);
        $prev_g = $prev_gg->getGradeable();
        $prev_g->method('isStudentSubmit')->willReturn(true);
        $prev_g->method('isLateSubmissionAllowed')->willReturn(true);
        $prev_g->method('isStudentView')->willReturn(true);
        $prev_g->method('isSubmissionOpen')->willReturn(true);
        $prev_g->method('isTaViewOpen')->willReturn(false);
        $prev_g->method('hasAutogradingConfig')->willReturn(false);

        $curr_gg = $this->mockGradedGradeable('curr_closed', '20-10-2010 11:59:59', 1, '21-10-2010 11:59:59', 0);
        $curr_g = $curr_gg->getGradeable();
        $curr_g->method('isStudentSubmit')->willReturn(true);
        $curr_g->method('isLateSubmissionAllowed')->willReturn(false);
        $curr_g->method('isStudentView')->willReturn(false);
        $curr_g->method('isSubmissionOpen')->willReturn(true);

        $core = $this->createMockCore([], [], [
            'getGradeableConfigs' => [$prev_g, $curr_g],
            'getGradedGradeables' => [$prev_gg],
            'getLateDayUpdates' => [],
            'getLateDayCacheForUser' => []
        ]);
        $core->getConfig()->method('getDefaultStudentLateDays')->willReturn(1);
        $core->getQueries()->expects($this->once())
            ->method('getLatestValidGradeableVersion')
            ->with($curr_gg, 'testuser', 0, 'testuser')
            ->willReturn(1);

        $late_days = LateDays::fromUser($core, $this->mockUser('testuser'), $curr_gg, true);
        $ldi = $late_days->getLateDayInfoByGradeable($curr_g);
        $this->assertNotNull($ldi);
        $this->assertSame(LateDayInfo::STATUS_BAD, $ldi->getStatus());
        $this->assertSame(1, $late_days->getLatestValidVersion($curr_gg));
    }
}
