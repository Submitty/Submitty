<?php

namespace tests\app\controllers\grading;

use app\controllers\grading\UserImagesController;
use app\libraries\Core;
use app\libraries\response\JsonResponse;
use app\models\User;
use tests\BaseUnitTest;

class UserImagesControllerTester extends BaseUnitTest {
    /** @var UserImagesController */
    protected $controller;

    /** @var Core */
    protected $core;

    public function setUp(): void {
        parent::setUp();

        $this->core = $this->createMockCore([], [], [
            'getSubmittyUser'                => null,
            'updateUserDisplayImageState'    => true
        ]);

        $this->controller = new UserImagesController($this->core);
    }

    public function tearDown(): void {
        $_POST = [];
    }

    public function testFlagUserImageFailsForNonStringUserId() {
        $_POST['user_id'] = ['student1'];
        $_POST['flag'] = 'true';

        $response = $this->controller->flagUserImage();

        $this->assertInstanceOf(JsonResponse::class, $response);
        $this->assertSame('error', $response->json['status']);
        $this->assertFalse($this->mocked_methods['getSubmittyUser']);
        $this->assertFalse($this->mocked_methods['updateUserDisplayImageState']);
    }

    public function testFlagUserImageFailsForUnknownUser() {
        $_POST['user_id'] = 'unknown_user';
        $_POST['flag'] = 'true';

        $response = $this->controller->flagUserImage();

        $this->assertInstanceOf(JsonResponse::class, $response);
        $this->assertSame('error', $response->json['status']);
        $this->assertFalse($this->mocked_methods['updateUserDisplayImageState']);
    }

    public function testFlagUserImageSucceedsForKnownUser() {
        $user = $this->createMockModel(User::class);
        $user->method('getDisplayImage')->willReturn(null);
        $user->method('getDisplayedGivenName')->willReturn('Test');
        $user->method('getDisplayedFamilyName')->willReturn('User');

        $core = $this->createMockCore([], [], [
            'getSubmittyUser'                => $user,
            'updateUserDisplayImageState'    => true
        ]);
        $controller = new UserImagesController($core);

        $_POST['user_id'] = 'student1';
        $_POST['flag'] = 'true';

        $response = $controller->flagUserImage();

        $this->assertInstanceOf(JsonResponse::class, $response);
        $this->assertSame('success', $response->json['status']);
        $this->assertTrue($this->mocked_methods['updateUserDisplayImageState']);
    }
}
