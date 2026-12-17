<?php

namespace tests\app\controllers\admin;

use app\models\SimpleLateUser;
use app\models\User;
use app\libraries\Core;
use app\libraries\response\MultiResponse;
use tests\BaseUnitTest;
use app\libraries\response\WebResponse;
use app\controllers\admin\LateController;

class LateControllerTester extends BaseUnitTest {
    /** @var LateController */
    protected $controller;

    /** @var Core */
    protected $core;

    /** @var User */
    protected $user;

    public function setUp(): void {
        parent::setUp();

        $this->core = $this->createMockCore([], [], [
            'getUsersWithLateDays'  => [],
            'getAllUsers'           => [],
        ]);

        $this->controller = new LateController($this->core);
    }

    public function tearDown(): void {
        $_POST = [];
        parent::tearDown();
    }

    public function testQueriesCalledinController() {
        $response = $this->controller->viewLateDays();

        $this->assertMethodCalled('getUsersWithLateDays');
        $this->assertMethodCalled('getAllUsers');
        $this->assertInstanceOf(WebResponse::class, $response);
    }

    public function testUpdateExtensionUpdatesReasonWhenDaysUnchanged(): void {
        $mock_user = $this->createMockModel(User::class);
        $mock_late_user = $this->createMockModel(SimpleLateUser::class);
        $mock_late_user->method('getId')->willReturn('student1');
        $mock_late_user->method('getLateDayExceptions')->willReturn('2');
        $mock_late_user->method('getReasonForException')->willReturn('illness');

        $core = $this->createMockCore([], [], [
            'getUsersById' => [$mock_user],
            'getUsersWithExtensions' => [$mock_late_user],
            'getTeamByGradeableAndUser' => null,
            'updateExtensions' => null,
        ]);

        $_POST = [
            'g_id' => 'hw1',
            'user_id' => 'student1',
            'late_days' => '2',
            'reason_for_exception' => 'travel',
        ];

        $controller = new LateController($core);
        $response = $controller->updateExtension();

        $this->assertMethodCalled('updateExtensions');
        $this->assertInstanceOf(MultiResponse::class, $response);
    }

    public function testUpdateExtensionNoChangeWhenDaysAndReasonMatch(): void {
        $mock_user = $this->createMockModel(User::class);
        $mock_late_user = $this->createMockModel(SimpleLateUser::class);
        $mock_late_user->method('getId')->willReturn('student1');
        $mock_late_user->method('getLateDayExceptions')->willReturn('2');
        $mock_late_user->method('getReasonForException')->willReturn('illness');

        $core = $this->createMockCore([], [], [
            'getUsersById' => [$mock_user],
            'getUsersWithExtensions' => [$mock_late_user],
            'getTeamByGradeableAndUser' => null,
            'updateExtensions' => null,
        ]);

        $_POST = [
            'g_id' => 'hw1',
            'user_id' => 'student1',
            'late_days' => '2',
            'reason_for_exception' => 'illness',
        ];

        $controller = new LateController($core);
        $response = $controller->updateExtension();

        $this->assertFalse($this->mocked_methods['updateExtensions']);
        $this->assertInstanceOf(MultiResponse::class, $response);
    }

    public function testUpdateExtensionUpdatesDaysWhenReasonUnchanged(): void {
        $mock_user = $this->createMockModel(User::class);
        $mock_late_user = $this->createMockModel(SimpleLateUser::class);
        $mock_late_user->method('getId')->willReturn('student1');
        $mock_late_user->method('getLateDayExceptions')->willReturn('2');
        $mock_late_user->method('getReasonForException')->willReturn('illness');

        $core = $this->createMockCore([], [], [
            'getUsersById' => [$mock_user],
            'getUsersWithExtensions' => [$mock_late_user],
            'getTeamByGradeableAndUser' => null,
            'updateExtensions' => null,
        ]);

        $_POST = [
            'g_id' => 'hw1',
            'user_id' => 'student1',
            'late_days' => '4',
            'reason_for_exception' => 'illness',
        ];

        $controller = new LateController($core);
        $response = $controller->updateExtension();

        $this->assertMethodCalled('updateExtensions');
        $this->assertInstanceOf(MultiResponse::class, $response);
    }
}
