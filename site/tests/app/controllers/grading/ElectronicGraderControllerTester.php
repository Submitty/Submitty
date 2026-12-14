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
use app\models\gradeable\Gradeable;
use app\models\gradeable\GradedGradeable;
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
}
