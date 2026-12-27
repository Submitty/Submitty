<?php

namespace tests\app\controllers\grading;

use app\controllers\grading\ElectronicGraderController;
use app\libraries\DiffViewer;
use app\libraries\GradeableType;
use app\models\GradeableAutocheck;
use app\models\User;
use app\models\gradeable\AutoGradedGradeable;
use app\models\gradeable\AutoGradedTestcase;
use app\models\gradeable\AutoGradedVersion;
use app\models\gradeable\AutogradingTestcase;
use app\models\gradeable\Component;
use app\models\gradeable\Gradeable;
use app\models\gradeable\GradedGradeable;
use app\models\gradeable\Mark;
use app\models\gradeable\TaGradedGradeable;
use tests\BaseUnitTest;

class ElectronicGraderControllerTester extends BaseUnitTest {
    private function createGradeable(bool $grades_released) {
        $gradeable = $this->createMockModel(Gradeable::class);
        $gradeable->method('getType')->willReturn(GradeableType::ELECTRONIC_FILE);
        $gradeable->method('isTaGrading')->willReturn(false);
        $gradeable->method('isTaGradeReleased')->willReturn($grades_released);
        return $gradeable;
    }

    /**
     * A graded gradeable whose version 1 has a single test case with a single autocheck.
     */
    private function createAutoGradedGradeable(bool $hidden) {
        $diff_viewer = $this->createMock(DiffViewer::class);
        $diff_viewer->method('getDisplayActual')->willReturn('actual output');
        $diff_viewer->method('getDisplayExpected')->willReturn('expected output');
        $diff_viewer->method('getWhiteSpaces')->willReturn([]);

        $autocheck = $this->createMockModel(GradeableAutocheck::class);
        $autocheck->method('getDiffViewer')->willReturn($diff_viewer);

        $testcase_config = $this->createMockModel(AutogradingTestcase::class);
        $testcase_config->method('isHidden')->willReturn($hidden);
        $testcase_config->method('isReleaseHiddenDetails')->willReturn(true);

        $testcase = $this->createMockModel(AutoGradedTestcase::class);
        $testcase->method('getTestcase')->willReturn($testcase_config);
        $testcase->method('getAutocheck')->willReturn($autocheck);

        $version = $this->createMockModel(AutoGradedVersion::class);
        $version->method('getTestcases')->willReturn([$testcase]);
        $version->method('getVersion')->willReturn(1);

        $auto_graded_gradeable = $this->createMockModel(AutoGradedGradeable::class);
        $auto_graded_gradeable->method('getAutoGradedVersions')->willReturn([1 => $version]);

        $graded_gradeable = $this->createMockModel(GradedGradeable::class);
        $graded_gradeable->method('getAutoGradedGradeable')->willReturn($auto_graded_gradeable);
        $graded_gradeable->method('getOrCreateTaGradedGradeable')->willReturn($this->createMockModel(TaGradedGradeable::class));
        return $graded_gradeable;
    }

    private function removeEmpty(bool $hidden, array $access, int $group, bool $grades_released = false): array {
        $core = $this->createMockCore([], [], [
            'getGradeableConfig' => $this->createGradeable($grades_released),
            'getGradedGradeable' => $this->createAutoGradedGradeable($hidden),
        ], $access);
        $core->getUser()->method('getGroup')->willReturn($group);
        $controller = new ElectronicGraderController($core);
        $controller->ajaxRemoveEmpty('hw1', 'student', '0', 'original', '1', 'actual', '0');
        return json_decode($core->getOutput()->getOutput(), true);
    }

    public function testRemoveEmptyRequiresLoadChecks(): void {
        $response = $this->removeEmpty(false, [], User::GROUP_STUDENT);
        $this->assertSame('fail', $response['status']);
        $this->assertSame('Insufficient permissions to view this output', $response['message']);
    }

    public function testRemoveEmptyReturnsVisibleTestcase(): void {
        $response = $this->removeEmpty(false, ['autograding.load_checks'], User::GROUP_STUDENT);
        $this->assertSame('success', $response['status']);
        $this->assertSame('actual output', $response['data']['html']);
    }

    public function testRemoveEmptyHidesHiddenTestcaseWithoutPermission(): void {
        $response = $this->removeEmpty(true, ['autograding.load_checks'], User::GROUP_STUDENT);
        $this->assertSame('fail', $response['status']);
        $this->assertSame('Insufficient permissions to view this output', $response['message']);
    }

    public function testRemoveEmptyHidesHiddenTestcaseBeforeStudentRelease(): void {
        $response = $this->removeEmpty(true, ['autograding.load_checks', 'autograding.show_hidden_cases'], User::GROUP_STUDENT, false);
        $this->assertSame('fail', $response['status']);
        $this->assertSame('Insufficient permissions to view this output', $response['message']);
    }

    public function testRemoveEmptyReturnsHiddenTestcaseToStudentAfterRelease(): void {
        $response = $this->removeEmpty(true, ['autograding.load_checks', 'autograding.show_hidden_cases'], User::GROUP_STUDENT, true);
        $this->assertSame('success', $response['status']);
        $this->assertSame('actual output', $response['data']['html']);
    }

    public function testRemoveEmptyReturnsHiddenTestcaseToGraders(): void {
        $response = $this->removeEmpty(true, ['autograding.load_checks', 'autograding.show_hidden_cases'], User::GROUP_INSTRUCTOR);
        $this->assertSame('success', $response['status']);
        $this->assertSame('actual output', $response['data']['html']);
    }

    private function createMarkStatsGradeable(
        bool $is_team = false,
        int $limited_blind = Gradeable::UNBLIND_GRADING,
        int $instructor_blind = Gradeable::UNBLIND_GRADING
    ): array {
        $gradeable = $this->createMockModel(Gradeable::class);
        $gradeable->method('getId')->willReturn('exam1');
        $gradeable->method('getType')->willReturn(GradeableType::ELECTRONIC_FILE);
        $gradeable->method('isTeamAssignment')->willReturn($is_team);
        $gradeable->method('getLimitedAccessBlind')->willReturn($limited_blind);
        $gradeable->method('getInstructorBlind')->willReturn($instructor_blind);
        $gradeable->method('getPeerBlind')->willReturn(Gradeable::UNBLIND_GRADING);

        $component = $this->createMockModel(Component::class);
        $component->method('getId')->willReturn(10);
        $component->method('getGradeable')->willReturn($gradeable);

        $mark = $this->createMockModel(Mark::class);
        $mark->method('getId')->willReturn(100);
        $mark->method('getComponent')->willReturn($component);

        $component->method('getMark')->with(100)->willReturn($mark);
        $gradeable->method('getComponent')->with(10)->willReturn($component);

        return [$gradeable, $mark];
    }

    private function callAjaxGetMarkStats(array $queries, bool $full_grading, int $group = User::GROUP_INSTRUCTOR, array $access = ['grading.electronic.get_marked_users']): array {
        $_POST['component_id'] = '10';
        $_POST['mark_id'] = '100';
        try {
            $core = $this->createMockCore([], ['access_full_grading' => $full_grading], $queries, $access);
            $core->getUser()->method('getGroup')->willReturn($group);
            $controller = new ElectronicGraderController($core);
            $controller->ajaxGetMarkStats('exam1');
            return json_decode($core->getOutput()->getOutput(), true);
        }
        finally {
            unset($_POST['component_id'], $_POST['mark_id']);
        }
    }

    public function testAjaxGetMarkStatsRequiresPermission(): void {
        [$gradeable] = $this->createMarkStatsGradeable();
        $response = $this->callAjaxGetMarkStats(
            ['getGradeableConfig' => $gradeable],
            false,
            User::GROUP_STUDENT,
            []
        );
        $this->assertSame('fail', $response['status']);
        $this->assertSame('Insufficient permissions to view marked users', $response['message']);
    }

    public function testAjaxGetMarkStatsCategorizesSubmittersForFullGrader(): void {
        [$gradeable] = $this->createMarkStatsGradeable();
        $rows = [
            ['submitter_id' => 'student1', 'gcd_grader_id' => 'testUser', 'has_mark' => 1],
            ['submitter_id' => 'student2', 'gcd_grader_id' => 'otherTa', 'has_mark' => 1],
            ['submitter_id' => 'student3', 'gcd_grader_id' => 'testUser', 'has_mark' => 0],
            ['submitter_id' => 'student4', 'gcd_grader_id' => 'otherTa', 'has_mark' => 0],
        ];
        $anon_ids = [
            'student1' => 'anon1',
            'student2' => 'anon2',
            'student3' => 'anon3',
            'student4' => 'anon4',
        ];
        $response = $this->callAjaxGetMarkStats([
            'getGradeableConfig' => $gradeable,
            'getGradedComponentSubmitters' => $rows,
            'getAnonId' => $anon_ids,
        ], true);

        $this->assertSame('success', $response['status']);
        $data = $response['data'];
        $this->assertSame(2, $data['section_submitter_count']);
        $this->assertSame(2, $data['total_submitter_count']);
        $this->assertTrue($data['is_full_grader']);
        $this->assertSame(['student1'], $data['graded_by_me_with_mark']);
        $this->assertSame(['student2'], $data['graded_by_others_with_mark']);
        $this->assertSame(['student3'], $data['graded_by_me_without_mark']);
        $this->assertSame(['student4'], $data['graded_by_others_without_mark']);
        $this->assertSame($anon_ids, $data['submitter_anon_ids']);
        $this->assertArrayNotHasKey('section_graded_component_count', $data);
        $this->assertArrayNotHasKey('total_graded_component_count', $data);
        $this->assertArrayNotHasKey('section_total_component_count', $data);
        $this->assertArrayNotHasKey('total_total_component_count', $data);
    }

    public function testAjaxGetMarkStatsExcludesRecipientsFromWithoutMarkAcrossMultipleGraders(): void {
        [$gradeable] = $this->createMarkStatsGradeable();
        // student1 received the mark from testUser, and did not receive it from otherTa -> only in with_mark
        // student2 received the mark from otherTa, and did not receive it from testUser -> only in with_mark
        // student3 did not receive the mark from either grader -> in both without_mark buckets
        $rows = [
            ['submitter_id' => 'student1', 'gcd_grader_id' => 'testUser', 'has_mark' => 1],
            ['submitter_id' => 'student1', 'gcd_grader_id' => 'otherTa', 'has_mark' => 0],
            ['submitter_id' => 'student2', 'gcd_grader_id' => 'testUser', 'has_mark' => 0],
            ['submitter_id' => 'student2', 'gcd_grader_id' => 'otherTa', 'has_mark' => 1],
            ['submitter_id' => 'student3', 'gcd_grader_id' => 'testUser', 'has_mark' => 0],
            ['submitter_id' => 'student3', 'gcd_grader_id' => 'otherTa', 'has_mark' => 0],
        ];
        $response = $this->callAjaxGetMarkStats([
            'getGradeableConfig' => $gradeable,
            'getGradedComponentSubmitters' => $rows,
            'getAnonId' => [
                'student1' => 'anon1',
                'student2' => 'anon2',
                'student3' => 'anon3',
            ],
        ], true);

        $this->assertSame('success', $response['status']);
        $data = $response['data'];
        $this->assertSame(2, $data['section_submitter_count']);
        $this->assertSame(['student1'], $data['graded_by_me_with_mark']);
        $this->assertSame(['student2'], $data['graded_by_others_with_mark']);
        $this->assertSame(['student3'], $data['graded_by_me_without_mark']);
        $this->assertSame(['student3'], $data['graded_by_others_without_mark']);
    }

    public function testAjaxGetMarkStatsLimitedGraderIncludesTotalCountAndBlindAnon(): void {
        [$gradeable] = $this->createMarkStatsGradeable(false, Gradeable::SINGLE_BLIND_GRADING);
        $rows = [
            ['submitter_id' => 'anon_s1', 'gcd_grader_id' => 'testUser', 'has_mark' => 1],
            ['submitter_id' => 'anon_s3', 'gcd_grader_id' => 'otherTa', 'has_mark' => 0],
        ];
        $response = $this->callAjaxGetMarkStats(
            [
                'getGradeableConfig' => $gradeable,
                'getGradedComponentSubmitters' => $rows,
                'getAllSubmittersWhoGotMark' => ['anon_s1', 'anon_s2', 'anon_s5'],
            ],
            false,
            User::GROUP_LIMITED_ACCESS_GRADER
        );

        $this->assertSame('success', $response['status']);
        $data = $response['data'];
        $this->assertSame(1, $data['section_submitter_count']);
        $this->assertSame(3, $data['total_submitter_count']);
        $this->assertFalse($data['is_full_grader']);
        $this->assertSame(['anon_s1'], $data['graded_by_me_with_mark']);
        $this->assertSame([], $data['graded_by_others_with_mark']);
        $this->assertSame([], $data['graded_by_me_without_mark']);
        $this->assertSame(['anon_s3'], $data['graded_by_others_without_mark']);
        $this->assertSame([], $data['submitter_anon_ids']);
    }

    public function testAjaxGetMarkStatsTeamAssignmentHandlesEmptyAndPopulatedResults(): void {
        [$gradeable] = $this->createMarkStatsGradeable(true);

        // Empty graded components should not call getTeamAnonId with []
        $empty_response = $this->callAjaxGetMarkStats([
            'getGradeableConfig' => $gradeable,
            'getGradedComponentSubmitters' => [],
        ], true);
        $this->assertSame('success', $empty_response['status']);
        $this->assertSame([], $empty_response['data']['submitter_anon_ids']);
        $this->assertSame(0, $empty_response['data']['section_submitter_count']);

        // Populated team components should fetch team anon IDs
        $team_response = $this->callAjaxGetMarkStats([
            'getGradeableConfig' => $gradeable,
            'getGradedComponentSubmitters' => [
                ['submitter_id' => 'team_1', 'gcd_grader_id' => 'testUser', 'has_mark' => 0],
            ],
            'getTeamAnonId' => ['team_1' => 'anon_team_1'],
        ], true);
        $this->assertSame('success', $team_response['status']);
        $this->assertSame(['team_1'], $team_response['data']['graded_by_me_without_mark']);
        $this->assertSame(['team_1' => 'anon_team_1'], $team_response['data']['submitter_anon_ids']);
    }

    public function testAjaxGetMarkStatsBlindTeamAssignmentOmitsIdMapping(): void {
        [$gradeable] = $this->createMarkStatsGradeable(true, Gradeable::SINGLE_BLIND_GRADING);
        $response = $this->callAjaxGetMarkStats(
            [
                'getGradeableConfig' => $gradeable,
                'getGradedComponentSubmitters' => [
                    ['submitter_id' => 'ta_anon', 'gcd_grader_id' => 'testUser', 'has_mark' => 1],
                    ['submitter_id' => 'tb_anon', 'gcd_grader_id' => 'otherTa', 'has_mark' => 0],
                ],
                'getAllSubmittersWhoGotMark' => ['ta_anon', 'tc_anon'],
            ],
            false,
            User::GROUP_LIMITED_ACCESS_GRADER
        );

        $this->assertSame('success', $response['status']);
        $data = $response['data'];
        $this->assertSame(1, $data['section_submitter_count']);
        $this->assertSame(2, $data['total_submitter_count']);
        $this->assertSame(['ta_anon'], $data['graded_by_me_with_mark']);
        $this->assertSame(['tb_anon'], $data['graded_by_others_without_mark']);
        $this->assertSame([], $data['submitter_anon_ids']);
    }

    public function testAjaxGetMarkStatsRespectsInstructorAnonModeAndCookie(): void {
        [$blind_gradeable] = $this->createMarkStatsGradeable(false, Gradeable::UNBLIND_GRADING, Gradeable::SINGLE_BLIND_GRADING);
        [$unblind_gradeable] = $this->createMarkStatsGradeable(false, Gradeable::UNBLIND_GRADING, Gradeable::UNBLIND_GRADING);
        $anon_rows = [
            ['submitter_id' => 'anon1', 'gcd_grader_id' => 'testUser', 'has_mark' => 1],
            ['submitter_id' => 'anon2', 'gcd_grader_id' => 'otherTa', 'has_mark' => 0],
        ];
        $real_rows = [
            ['submitter_id' => 'student1', 'gcd_grader_id' => 'testUser', 'has_mark' => 1],
        ];

        $previous_cookie = $_COOKIE['anon_mode'] ?? null;
        try {
            unset($_COOKIE['anon_mode']);
            // Gradeable defaults to single-blind for instructor when cookie is unset
            $default_blind_res = $this->callAjaxGetMarkStats([
                'getGradeableConfig' => $blind_gradeable,
                'getGradedComponentSubmitters' => $anon_rows,
                'getAnonId' => ['anon1' => 'should_not_be_called'],
            ], true, User::GROUP_INSTRUCTOR);
            $this->assertSame('success', $default_blind_res['status']);
            $this->assertFalse($this->mocked_methods['getAnonId']);
            $this->assertSame(['anon1'], $default_blind_res['data']['graded_by_me_with_mark']);
            $this->assertSame(['anon2'], $default_blind_res['data']['graded_by_others_without_mark']);
            $this->assertSame([], $default_blind_res['data']['submitter_anon_ids']);

            // Cookie 'on' forces single-blind even when gradeable is unblind
            $_COOKIE['anon_mode'] = 'on';
            $cookie_on_res = $this->callAjaxGetMarkStats([
                'getGradeableConfig' => $unblind_gradeable,
                'getGradedComponentSubmitters' => $anon_rows,
                'getAnonId' => ['anon1' => 'should_not_be_called'],
            ], true, User::GROUP_FULL_ACCESS_GRADER);
            $this->assertSame('success', $cookie_on_res['status']);
            $this->assertFalse($this->mocked_methods['getAnonId']);
            $this->assertSame([], $cookie_on_res['data']['submitter_anon_ids']);

            // Cookie 'off' overrides gradeable single-blind setting for instructor
            $_COOKIE['anon_mode'] = 'off';
            $cookie_off_res = $this->callAjaxGetMarkStats([
                'getGradeableConfig' => $blind_gradeable,
                'getGradedComponentSubmitters' => $real_rows,
                'getAnonId' => ['student1' => 'anon1'],
            ], true, User::GROUP_INSTRUCTOR);
            $this->assertSame('success', $cookie_off_res['status']);
            $this->assertSame(['student1'], $cookie_off_res['data']['graded_by_me_with_mark']);
            $this->assertSame(['student1' => 'anon1'], $cookie_off_res['data']['submitter_anon_ids']);
        }
        finally {
            if ($previous_cookie === null) {
                unset($_COOKIE['anon_mode']);
            }
            else {
                $_COOKIE['anon_mode'] = $previous_cookie;
            }
        }
    }

    public function testAjaxGetMarkStatsHandlesNonElectronicAndMalformedParams(): void {
        $non_electronic = $this->createMockModel(Gradeable::class);
        $non_electronic->method('getId')->willReturn('numeric1');
        $non_electronic->method('getType')->willReturn(GradeableType::NUMERIC_TEXT);
        $non_elec_res = $this->callAjaxGetMarkStats(['getGradeableConfig' => $non_electronic], true);
        $this->assertSame('fail', $non_elec_res['status']);
        $this->assertSame('This gradeable is not an electronic file gradeable', $non_elec_res['message']);

        [$gradeable] = $this->createMarkStatsGradeable();
        $_POST['component_id'] = ['10'];
        $_POST['mark_id'] = '100';
        try {
            $core = $this->createMockCore([], ['access_full_grading' => true], ['getGradeableConfig' => $gradeable], ['grading.electronic.get_marked_users']);
            $core->getUser()->method('getGroup')->willReturn(User::GROUP_INSTRUCTOR);
            $controller = new ElectronicGraderController($core);
            $controller->ajaxGetMarkStats('exam1');
            $array_param_res = json_decode($core->getOutput()->getOutput(), true);
        }
        finally {
            unset($_POST['component_id'], $_POST['mark_id']);
        }
        $this->assertSame('fail', $array_param_res['status']);
        $this->assertSame('Missing component_id parameter', $array_param_res['message']);
    }

    private function createPeerMarkStatsGradeable(bool $is_peer_component, int $min_grading_group = User::GROUP_INSTRUCTOR): Gradeable {
        $gradeable = $this->createMockModel(Gradeable::class);
        $gradeable->method('getId')->willReturn('peer_exam');
        $gradeable->method('getType')->willReturn(GradeableType::ELECTRONIC_FILE);
        $gradeable->method('isTeamAssignment')->willReturn(false);
        $gradeable->method('hasPeerComponent')->willReturn(true);
        $gradeable->method('getMinGradingGroup')->willReturn($min_grading_group);
        $gradeable->method('getLimitedAccessBlind')->willReturn(Gradeable::UNBLIND_GRADING);
        $gradeable->method('getInstructorBlind')->willReturn(Gradeable::UNBLIND_GRADING);
        $gradeable->method('getPeerBlind')->willReturn(Gradeable::UNBLIND_GRADING);

        $component = $this->createMockModel(Component::class);
        $component->method('getId')->willReturn(10);
        $component->method('isPeerComponent')->willReturn($is_peer_component);
        $component->method('getGradeable')->willReturn($gradeable);

        $mark = $this->createMockModel(Mark::class);
        $mark->method('getId')->willReturn(100);
        $mark->method('getComponent')->willReturn($component);

        $component->method('getMark')->with(100)->willReturn($mark);
        $gradeable->method('getComponent')->with(10)->willReturn($component);

        return $gradeable;
    }

    public function testAjaxGetMarkStatsDeniesPeerOnlyStaffForNonPeerComponentOrNoAssignments(): void {
        $non_peer_gradeable = $this->createPeerMarkStatsGradeable(false, User::GROUP_INSTRUCTOR);
        $non_peer_res = $this->callAjaxGetMarkStats([
            'getGradeableConfig' => $non_peer_gradeable,
            'getPeerAssignment' => ['student1'],
            'getGradedComponentSubmitters' => [],
        ], true, User::GROUP_FULL_ACCESS_GRADER);
        $this->assertSame('fail', $non_peer_res['status']);
        $this->assertSame('Insufficient permissions to view marked users', $non_peer_res['message']);
        $this->assertFalse($this->mocked_methods['getGradedComponentSubmitters']);

        $peer_gradeable = $this->createPeerMarkStatsGradeable(true, User::GROUP_INSTRUCTOR);
        $no_assign_res = $this->callAjaxGetMarkStats([
            'getGradeableConfig' => $peer_gradeable,
            'getPeerAssignment' => [],
            'getGradedComponentSubmitters' => [],
        ], true, User::GROUP_FULL_ACCESS_GRADER);
        $this->assertSame('fail', $no_assign_res['status']);
        $this->assertSame('Insufficient permissions to view marked users', $no_assign_res['message']);
        $this->assertFalse($this->mocked_methods['getGradedComponentSubmitters']);
    }

    public function testAjaxGetMarkStatsScopesPeerOnlyStaffToPeerAssignments(): void {
        $peer_gradeable = $this->createPeerMarkStatsGradeable(true, User::GROUP_INSTRUCTOR);
        $rows = [
            ['submitter_id' => 'student1', 'gcd_grader_id' => 'testUser', 'has_mark' => 1],
        ];
        $_POST['component_id'] = '10';
        $_POST['mark_id'] = '100';
        try {
            $core = $this->createMockCore([], ['access_full_grading' => false], [
                'getGradeableConfig' => $peer_gradeable,
                'getPeerAssignment' => ['student1'],
                'getAllSubmittersWhoGotMark' => ['student1', 'student2', 'student3'],
                'getAnonId' => ['student1' => 'anon1'],
            ], ['grading.electronic.get_marked_users']);
            $core->getUser()->method('getGroup')->willReturn(User::GROUP_LIMITED_ACCESS_GRADER);
            $core->getQueries()
                ->expects($this->once())
                ->method('getGradedComponentSubmitters')
                ->with($this->anything(), $this->anything(), $peer_gradeable, 'unblind', false, true)
                ->willReturn($rows);

            $controller = new ElectronicGraderController($core);
            $controller->ajaxGetMarkStats('peer_exam');
            $response = json_decode($core->getOutput()->getOutput(), true);
        }
        finally {
            unset($_POST['component_id'], $_POST['mark_id']);
        }

        $this->assertSame('success', $response['status']);
        $this->assertFalse($this->mocked_methods['getAllSubmittersWhoGotMark']);
        $this->assertSame(1, $response['data']['section_submitter_count']);
        $this->assertSame(1, $response['data']['total_submitter_count']);
        $this->assertSame(['student1'], $response['data']['graded_by_me_with_mark']);
    }

    public function testAjaxGetMarkStatsBlocksLimitedGraderBeforeGradeStartDate(): void {
        [$future_gradeable] = $this->createMarkStatsGradeable();
        $future_gradeable->method('getGradeStartDate')->willReturn(new \DateTime('2099-01-01 00:00:00'));

        $blocked_response = $this->callAjaxGetMarkStats(
            [
                'getGradeableConfig' => $future_gradeable,
                'getGradedComponentSubmitters' => [],
            ],
            false,
            User::GROUP_LIMITED_ACCESS_GRADER
        );
        $this->assertSame('fail', $blocked_response['status']);
        $this->assertSame('You do not have permission to view mark statistics until grading opens.', $blocked_response['message']);
        $this->assertFalse($this->mocked_methods['getGradedComponentSubmitters']);

        // Instructors can still view mark stats before grading opens
        $instructor_response = $this->callAjaxGetMarkStats(
            [
                'getGradeableConfig' => $future_gradeable,
                'getGradedComponentSubmitters' => [],
            ],
            true,
            User::GROUP_INSTRUCTOR
        );
        $this->assertSame('success', $instructor_response['status']);
    }

    public function testAjaxGetMarkStatsAllowsLimitedGraderAfterGradeStartDate(): void {
        [$open_gradeable] = $this->createMarkStatsGradeable();
        $open_gradeable->method('getGradeStartDate')->willReturn(new \DateTime('2000-01-01 00:00:00'));

        $response = $this->callAjaxGetMarkStats(
            [
                'getGradeableConfig' => $open_gradeable,
                'getGradedComponentSubmitters' => [],
                'getAllSubmittersWhoGotMark' => [],
            ],
            false,
            User::GROUP_LIMITED_ACCESS_GRADER
        );
        $this->assertSame('success', $response['status']);
    }
}
