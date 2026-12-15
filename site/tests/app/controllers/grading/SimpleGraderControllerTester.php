<?php

namespace tests\app\controllers\grading;

use app\controllers\grading\SimpleGraderController;
use app\libraries\GradeableType;
use app\libraries\response\DownloadResponse;
use app\libraries\response\WebResponse;
use app\models\GradingSection;
use app\models\User;
use app\models\gradeable\Gradeable;
use app\models\gradeable\GradedGradeable;
use app\models\gradeable\TaGradedGradeable;
use app\models\gradeable\Component;
use app\models\gradeable\GradedComponent;
use tests\BaseUnitTest;

class SimpleGraderControllerTester extends BaseUnitTest {
    /**
     * Helper method to generate a gradeable.
     *
     * @param $upper_clamp
     * @return \PHPUnit\Framework\MockObject\MockObject
     */
    private function createMockGradeable(float $upper_clamp) {
        $gradeable = $this->createMockModel(Gradeable::class);
        $component = $this->createMockModel(Component::class);

        $gradeable->method('getComponents')->willReturn([$component]);
        $component->method('getId')->willReturn(0);
        $component->method('getUpperClamp')->willReturn($upper_clamp);

        return $gradeable;
    }

    /**
     * Helper method to generate a graded gradeable.
     *
     * @param $total_score
     * @return \PHPUnit\Framework\MockObject\MockObject
     */
    private function createMockGradedGradeable($total_score) {
        $graded_gradeable = $this->createMockModel(GradedGradeable::class);
        $ta_graded_gradeable = $this->createMockModel(TaGradedGradeable::class);
        $graded_component = $this->createMockModel(GradedComponent::class);

        $graded_component->method('getTotalScore')->willReturn($total_score);
        $graded_component->method('setGrader')->willReturn(true);
        $graded_component->method('setScore')->willReturn(true);
        $graded_component->method('setGradeTime')->willReturn(true);
        $graded_gradeable->method('getOrCreateTaGradedGradeable')->willReturn($ta_graded_gradeable);
        $ta_graded_gradeable->method('getOrCreateGradedComponent')->willReturn($graded_component);
        $ta_graded_gradeable->method('setOverallComment')->willReturn(true);

        return $graded_gradeable;
    }

    public function testSaveMissingUserId() {
        $_POST['user_id'] = null;
        $core = $this->createMockCore();
        $controller = new SimpleGraderController($core);
        $response = $controller->save('test');
        $this->assertEquals(
            [
                'status' => 'fail',
                'message' => 'Did not pass in user_id'
            ],
            $response->json
        );
    }

    public function testSaveInvalidGradeable() {
        $_POST['user_id'] = 'test';
        $_POST['csrf_token'] = 'test';
        $gradeable = $this->createMockModel(Gradeable::class);
        $gradeable->method('getType')->willReturn(GradeableType::NUMERIC_TEXT);
        $core = $this->createMockCore(['csrf_token' => true], ['no_user' => true], ['getGradeableConfig' => $gradeable]);
        $controller = new SimpleGraderController($core);
        $response = $controller->save('test');
        $this->assertEquals(
            [
                'status' => 'fail',
                'message' => 'Invalid user ID'
            ],
            $response->json
        );
    }

    public function testSaveInvalidUser() {
        $_POST['user_id'] = 'test';
        $_POST['csrf_token'] = 'test';
        $gradeable = $this->createMockModel(Gradeable::class);
        $gradeable->method('getType')->willReturn(GradeableType::NUMERIC_TEXT);
        $core = $this->createMockCore(['csrf_token' => true], ['no_user' => $gradeable], ['getGradeableConfig' => $gradeable]);
        $controller = new SimpleGraderController($core);
        $response = $controller->save('test');
        $this->assertEquals(
            [
                'status' => 'fail',
                'message' => 'Invalid user ID'
            ],
            $response->json
        );
    }

    public function testSaveMissingScores() {
        $_POST['user_id'] = 'test';
        $_POST['csrf_token'] = 'test';
        $_POST['scores'] = '';
        $user = $this->createMockModel(User::class);
        $gradeable = $this->createMockModel(Gradeable::class);
        $gradeable->method('getType')->willReturn(GradeableType::NUMERIC_TEXT);
        $core = $this->createMockCore(['csrf_token' => true], [], ['getGradeableConfig' => $gradeable, 'getUserById' => $user]);
        $controller = new SimpleGraderController($core);
        $response = $controller->save('test');
        $this->assertEquals(
            [
                'status' => 'fail',
                'message' => "Didn't submit any scores"
            ],
            $response->json
        );
    }

    public function testSaveNoAccess() {
        $_POST['user_id'] = 'test';
        $_POST['csrf_token'] = 'test';
        $_POST['scores'] = "123";
        $user = $this->createMockModel(User::class);
        $gradeable = $this->createMockModel(Gradeable::class);
        $gradeable->method('getType')->willReturn(GradeableType::NUMERIC_TEXT);
        $core = $this->createMockCore(['csrf_token' => true], [], ['getGradeableConfig' => $gradeable, 'getUserById' => $user], ['canI' => false]);
        $controller = new SimpleGraderController($core);
        $response = $controller->save('test');
        $this->assertEquals(
            [
                'status' => 'fail',
                'message' => "You do not have permission to do this."
            ],
            $response->json
        );
    }

    public function testExceedUpperClamp() {
        $_POST['user_id'] = 'test';
        $_POST['csrf_token'] = 'test';
        $_POST['scores'] = [5];
        $_POST['old_scores'] = [1];
        $user = $this->createMockModel(User::class);
        $gradeable = $this->createMockGradeable(4);
        $gradeable->method('getType')->willReturn(GradeableType::NUMERIC_TEXT);
        $graded_gradeable = $this->createMockGradedGradeable(1);
        $core = $this->createMockCore(
            ['csrf_token' => true],
            [],
            ['getGradeableConfig' => $gradeable, 'getUserById' => $user, 'getGradedGradeable' => $graded_gradeable],
            ['canI' => true]
        );
        $controller = new SimpleGraderController($core);
        $response = $controller->save('test');
        $this->assertEquals(
            [
                'status' => 'fail',
                'message' => "Save error: score must be a number less than the upper clamp"
            ],
            $response->json
        );
    }

    public function testStaleData() {
        $_POST['user_id'] = 'test';
        $_POST['csrf_token'] = 'test';
        $_POST['scores'] = [5];
        $_POST['old_scores'] = [1];
        $user = $this->createMockModel(User::class);
        $gradeable = $this->createMockGradeable(6);
        $gradeable->method('getType')->willReturn(GradeableType::NUMERIC_TEXT);
        $graded_gradeable = $this->createMockGradedGradeable(2);
        $core = $this->createMockCore(
            ['csrf_token' => true],
            [],
            ['getGradeableConfig' => $gradeable, 'getUserById' => $user, 'getGradedGradeable' => $graded_gradeable],
            ['canI' => true]
        );
        $controller = new SimpleGraderController($core);
        $response = $controller->save('test');
        $this->assertEquals(
            [
                'status' => 'fail',
                'message' => "Save error: displayed stale data (1) does not match database (2)"
            ],
            $response->json
        );
    }

    private function createMockStudent(string $id, string $registration_type) {
        $student = $this->createMockModel(User::class);
        $student->method('getId')->willReturn($id);
        $student->method('getDisplayedGivenName')->willReturn('Given');
        $student->method('getDisplayedFamilyName')->willReturn('Family');
        $student->method('getRegistrationSection')->willReturn('4');
        $student->method('getRegistrationType')->willReturn($registration_type);
        return $student;
    }

    private function createMockSectionGradeable(array $students) {
        $section = $this->createMockModel(GradingSection::class);
        $section->method('getUsers')->willReturn($students);
        $section->method('getName')->willReturn('4');
        $section->method('getGraders')->willReturn([]);

        $gradeable = $this->createMockModel(Gradeable::class);
        $gradeable->method('getId')->willReturn('grading_test');
        $gradeable->method('getTitle')->willReturn('Grading Test');
        $gradeable->method('getType')->willReturn(GradeableType::NUMERIC_TEXT);
        $gradeable->method('isGradeByRegistration')->willReturn(true);
        $gradeable->method('getComponents')->willReturn([]);
        $gradeable->method('getGradingSectionsForUser')->willReturn([$section]);
        $gradeable->method('getAllGradingSections')->willReturn([$section]);

        return $gradeable;
    }

    public function testGradePageHidesWithdrawnForLimitedAccessGrader() {
        $active_student = $this->createMockStudent('active_student', 'graded');
        $withdrawn_student = $this->createMockStudent('withdrawn_student', 'withdrawn');
        $gradeable = $this->createMockSectionGradeable([$active_student, $withdrawn_student]);

        $core = $this->createMockCore(
            [],
            ['access_full_grading' => false],
            [
                'getGradeableConfig' => $gradeable,
                'getAllAnonIdsByGradeableWithUserIds' => [],
            ],
            ['grading.simple.grade']
        );
        $core->getUser()->method('getGradingRegistrationSections')->willReturn(['4']);

        $captured_student_ids = null;
        $core->getQueries()->expects($this->once())
            ->method('getGradedGradeables')
            ->willReturnCallback(function ($gradeables, $student_ids) use (&$captured_student_ids) {
                $captured_student_ids = $student_ids;
                return new \EmptyIterator();
            });

        $controller = new SimpleGraderController($core);
        $response = $controller->gradePage('grading_test');

        $this->assertInstanceOf(WebResponse::class, $response);
        $this->assertSame(['active_student'], $captured_student_ids);
        $this->assertStringContainsString('active_student', $response->parameters[2]);
        $this->assertStringNotContainsString('withdrawn_student', $response->parameters[2]);
    }

    public function testGradePageIncludesWithdrawnForFullAccessGrader() {
        $active_student = $this->createMockStudent('active_student', 'graded');
        $withdrawn_student = $this->createMockStudent('withdrawn_student', 'withdrawn');
        $gradeable = $this->createMockSectionGradeable([$active_student, $withdrawn_student]);

        $core = $this->createMockCore(
            [],
            ['access_full_grading' => true],
            [
                'getGradeableConfig' => $gradeable,
                'getAllAnonIdsByGradeableWithUserIds' => [],
            ],
            ['grading.simple.grade', 'grading.simple.show_all']
        );
        $core->getUser()->method('getGradingRegistrationSections')->willReturn(['4']);

        $captured_student_ids = null;
        $core->getQueries()->expects($this->once())
            ->method('getGradedGradeables')
            ->willReturnCallback(function ($gradeables, $student_ids) use (&$captured_student_ids) {
                $captured_student_ids = $student_ids;
                return new \EmptyIterator();
            });

        $controller = new SimpleGraderController($core);
        $response = $controller->gradePage('grading_test');

        $this->assertInstanceOf(WebResponse::class, $response);
        $this->assertSame(['active_student', 'withdrawn_student'], $captured_student_ids);
        $this->assertStringContainsString('withdrawn_student', $response->parameters[2]);
    }

    public function testDownloadNumericCsvHidesWithdrawnForLimitedAccessGrader() {
        $active_student = $this->createMockStudent('active_student', 'graded');
        $withdrawn_student = $this->createMockStudent('withdrawn_student', 'withdrawn');
        $gradeable = $this->createMockSectionGradeable([$active_student, $withdrawn_student]);

        $core = $this->createMockCore(
            [],
            ['access_full_grading' => false],
            ['getGradeableConfig' => $gradeable],
            ['grading.simple.grade']
        );
        $core->getUser()->method('getGradingRegistrationSections')->willReturn(['4']);

        $captured_student_ids = null;
        $core->getQueries()->expects($this->once())
            ->method('getGradedGradeables')
            ->willReturnCallback(function ($gradeables, $student_ids) use (&$captured_student_ids) {
                $captured_student_ids = $student_ids;
                return new \EmptyIterator();
            });

        $controller = new SimpleGraderController($core);
        $response = $controller->downloadNumericCsv('grading_test');

        $this->assertInstanceOf(DownloadResponse::class, $response);
        $this->assertSame(['active_student'], $captured_student_ids);
    }

    public function testSaveDeniesLimitedAccessGraderForWithdrawnStudent() {
        $_POST['user_id'] = 'withdrawn_student';
        $_POST['csrf_token'] = 'test';
        $_POST['scores'] = [5];
        $_POST['old_scores'] = [2];
        $user = $this->createMockModel(User::class);
        $user->method('getRegistrationType')->willReturn('withdrawn');
        $gradeable = $this->createMockGradeable(6);
        $gradeable->method('getType')->willReturn(GradeableType::NUMERIC_TEXT);
        $graded_gradeable = $this->createMockGradedGradeable(2);
        $core = $this->createMockCore(
            ['csrf_token' => true],
            ['access_full_grading' => false],
            ['getGradeableConfig' => $gradeable, 'getUserById' => $user, 'getGradedGradeable' => $graded_gradeable],
            ['grading.simple.grade']
        );
        $controller = new SimpleGraderController($core);
        $response = $controller->save('test');
        $this->assertEquals(
            [
                'status' => 'fail',
                'message' => 'You do not have permission to do this.'
            ],
            $response->json
        );
    }

    public function testSaveAllowsFullAccessGraderForWithdrawnStudent() {
        $_POST['user_id'] = 'withdrawn_student';
        $_POST['csrf_token'] = 'test';
        $_POST['scores'] = [5];
        $_POST['old_scores'] = [2];
        $user = $this->createMockModel(User::class);
        $user->method('getRegistrationType')->willReturn('withdrawn');
        $gradeable = $this->createMockGradeable(6);
        $gradeable->method('getType')->willReturn(GradeableType::NUMERIC_TEXT);
        $graded_gradeable = $this->createMockGradedGradeable(2);
        $core = $this->createMockCore(
            ['csrf_token' => true, 'base_url' => 'http://example.com/'],
            ['access_full_grading' => true],
            ['getGradeableConfig' => $gradeable, 'getUserById' => $user, 'getGradedGradeable' => $graded_gradeable],
            ['grading.simple.grade']
        );
        $controller = new SimpleGraderController($core);
        $response = $controller->save('test');
        $this->assertEquals('success', $response->json['status']);
        $this->assertEquals(5, $response->json['data'][0]);
    }

    public function testSuccess() {
        $_POST['user_id'] = 'test';
        $_POST['csrf_token'] = 'test';
        $_POST['scores'] = [5];
        $_POST['old_scores'] = [2];
        $user = $this->createMockModel(User::class);
        $gradeable = $this->createMockGradeable(6);
        $gradeable->method('getType')->willReturn(GradeableType::NUMERIC_TEXT);
        $graded_gradeable = $this->createMockGradedGradeable(2);
        $core = $this->createMockCore(
            ['csrf_token' => true, 'base_url' => 'http://example.com/'],
            [],
            ['getGradeableConfig' => $gradeable, 'getUserById' => $user, 'getGradedGradeable' => $graded_gradeable],
            ['canI' => true]
        );
        $controller = new SimpleGraderController($core);
        $response = $controller->save('test');
        $this->assertArrayHasKey('data', $response->json, "Expected 'data' key to exist in the response");
        $this->assertEquals(5, $response->json['data'][0], "Expected first element in data to be 5");
        $this->assertArrayHasKey('date', $response->json['data'], "Expected 'date' key to exist in data");
        $this->assertIsString($response->json['data']['date'], "Expected 'date' to be a string");
    }
}
