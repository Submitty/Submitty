<?php

namespace tests\app\controllers\admin;

use app\models\User;
use app\libraries\Core;
use tests\BaseUnitTest;
use app\libraries\response\WebResponse;
use app\controllers\admin\LateController;
use PHPUnit\Framework\Attributes\BackupGlobals;

#[BackupGlobals(true)]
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
            'getUsersById'          => [$this->createMock(User::class)],
            'getUsersWithExtensions' => [],
        ]);

        $this->controller = new LateController($this->core);
    }

    public function testQueriesCalledinController() {
        $response = $this->controller->viewLateDays();

        $this->assertMethodCalled('getUsersWithLateDays');
        $this->assertMethodCalled('getAllUsers');
        $this->assertInstanceOf(WebResponse::class, $response);
    }

    public function testExtensionRejectsDaysAboveIntegerLimit(): void {
        $_POST = ['g_id' => 'hw1', 'user_id' => 'student', 'late_days' => '2147483648'];
        $this->core->getQueries()->expects($this->never())->method('updateExtensions');

        $response = $this->controller->updateExtension();

        $this->assertSame([
            'status' => 'fail',
            'message' => 'Extensions must be within the range of integer values',
        ], $response->json_response->json);
    }

    public function testExtensionAcceptsIntegerLimit(): void {
        $_POST = ['g_id' => 'hw1', 'user_id' => 'student', 'late_days' => '2147483647'];
        $this->core->getQueries()->expects($this->once())->method('updateExtensions')
            ->with('student', 'hw1', '2147483647', 'unspecified');

        $response = $this->controller->updateExtension();

        $this->assertSame('success', $response->json_response->json['status']);
    }
}
