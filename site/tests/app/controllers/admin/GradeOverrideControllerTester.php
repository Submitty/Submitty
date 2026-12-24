<?php

namespace tests\app\controllers\admin;

use app\controllers\admin\GradeOverrideController;
use app\libraries\Core;
use app\models\User;
use tests\BaseUnitTest;

class GradeOverrideControllerTester extends BaseUnitTest {
    /** @var GradeOverrideController */
    protected $controller;

    /** @var Core  */
    protected $core;

    public function setUp(): void {
        parent::setUp();

        $this->core = $this->createMockCore([], [], [
            'getAllUsers'                   => [],
            'getAllGradeablesIdsAndTitles'  => []
        ]);

        $this->controller = new GradeOverrideController($this->core);
    }

    public function tearDown(): void {
        $_POST = [];
    }

    public function testQueriesAreCalledInViewOverriddenGrades() {
        $this->controller->viewOverriddenGrades();

        $this->assertMethodCalled('getAllUsers');
        $this->assertMethodCalled('getAllGradeablesIdsAndTitles');
    }

    public function testUpdateOverriddenGradesFailsForNonStringUserId() {
        $core = $this->createMockCore([], [], [
            'getSubmittyUser'        => null,
            'updateGradeOverride'    => true
        ]);
        $controller = new GradeOverrideController($core);

        $_POST['user_id'] = ['student1'];
        $_POST['marks'] = '10';

        $result = $controller->updateOverriddenGrades('hw1');

        $this->assertSame('fail', $result['status']);
        $this->assertFalse($this->mocked_methods['getSubmittyUser']);
        $this->assertFalse($this->mocked_methods['updateGradeOverride']);
    }

    public function testUpdateOverriddenGradesFailsForUnknownUser() {
        $core = $this->createMockCore([], [], [
            'getSubmittyUser'        => null,
            'updateGradeOverride'    => true
        ]);
        $controller = new GradeOverrideController($core);

        $_POST['user_id'] = 'unknown_user';
        $_POST['marks'] = '10';

        $result = $controller->updateOverriddenGrades('hw1');

        $this->assertSame('fail', $result['status']);
        $this->assertFalse($this->mocked_methods['updateGradeOverride']);
    }

    public function testUpdateOverriddenGradesUpdatesKnownUser() {
        $user = $this->createMockModel(User::class);

        $core = $this->createMockCore([], [], [
            'getSubmittyUser'                 => $user,
            'getTeamByGradeableAndUser'       => null,
            'updateGradeOverride'             => true,
            'getUsersWithOverriddenGrades'    => []
        ]);
        $controller = new GradeOverrideController($core);

        $_POST['user_id'] = 'student1';
        $_POST['marks'] = '10';

        $result = $controller->updateOverriddenGrades('hw1');

        $this->assertSame('success', $result['status']);
        $this->assertTrue($this->mocked_methods['updateGradeOverride']);
    }
}
