<?php

namespace tests\app\controllers\admin;

use app\models\User;
use app\libraries\Core;
use app\libraries\FileUtils;
use app\libraries\Utils;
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

    /** @var string|null */
    private $csv_path = null;

    public function setUp(): void {
        parent::setUp();

        $this->core = $this->createMockCore([], [], [
            'getUsersWithLateDays'  => [],
            'getAllUsers'           => [],
        ]);

        $this->controller = new LateController($this->core);
    }

    public function tearDown(): void {
        if ($this->csv_path !== null && file_exists($this->csv_path)) {
            unlink($this->csv_path);
        }
        $_FILES = [];
        parent::tearDown();
    }

    public function testQueriesCalledinController() {
        $response = $this->controller->viewLateDays();

        $this->assertMethodCalled('getUsersWithLateDays');
        $this->assertMethodCalled('getAllUsers');
        $this->assertInstanceOf(WebResponse::class, $response);
    }

    private function uploadCsv(string $contents): void {
        $this->csv_path = FileUtils::joinPaths(sys_get_temp_dir(), Utils::generateRandomString() . '.csv');
        file_put_contents($this->csv_path, $contents);
        $_FILES['csv_upload'] = [
            'name' => 'late_days.csv',
            'tmp_name' => $this->csv_path,
            'error' => UPLOAD_ERR_OK,
            'size' => filesize($this->csv_path),
        ];
    }

    private function createCsvController(): LateController {
        $core = $this->createMockCore([], [], [
            'getUserById' => $this->createMock(User::class),
            'getAllElectronicGradeablesIds' => [['g_id' => 'hw1']],
            'updateLateDays' => null,
            'updateExtensions' => null,
            'getUsersWithLateDays' => [],
        ]);
        return new LateController($core);
    }

    public static function invalidDaysProvider(): array {
        $not_digit = 'must be an integer greater or equal to zero';
        $out_of_range = 'must be within the range of integer values';
        return [
            'letters' => ['abc', $not_digit],
            'decimal' => ['2.5', $not_digit],
            'empty' => ['', $not_digit],
            'negative' => ['-3', $not_digit],
            'out of integer range' => ['2147483648', $out_of_range],
        ];
    }

    /**
     * @dataProvider invalidDaysProvider
     */
    public function testLateDaysCsvRejectsInvalidDays(string $days, string $expected_error): void {
        $controller = $this->createCsvController();
        $this->uploadCsv("student,01/15/2026,{$days}\n");

        $response = $controller->updateLateDays();

        $this->assertSame('fail', $response->json_response->json['status']);
        $this->assertStringContainsString($expected_error, $response->json_response->json['message']);
        $this->assertStringContainsString('row 1', $response->json_response->json['message']);
        $this->assertFalse($this->mocked_methods['updateLateDays']);
    }

    /**
     * @dataProvider invalidDaysProvider
     */
    public function testExtensionsCsvRejectsInvalidDays(string $days, string $expected_error): void {
        $controller = $this->createCsvController();
        $this->uploadCsv("student,hw1,{$days}\n");

        $response = $controller->updateExtension();

        $this->assertSame('fail', $response->json_response->json['status']);
        $this->assertStringContainsString($expected_error, $response->json_response->json['message']);
        $this->assertStringContainsString('row 1', $response->json_response->json['message']);
        $this->assertFalse($this->mocked_methods['updateExtensions']);
    }

    public function testLateDaysCsvAcceptsValidDays(): void {
        $controller = $this->createCsvController();
        $this->uploadCsv("student,01/15/2026,0\nstudent2,01/15/2026,3\nstudent3,01/15/2026,2147483647\n");

        $response = $controller->updateLateDays();

        $this->assertSame('success', $response->json_response->json['status']);
        $this->assertTrue($this->mocked_methods['updateLateDays']);
    }

    public function testExtensionsCsvAcceptsValidDays(): void {
        $controller = $this->createCsvController();
        $this->uploadCsv("student,hw1,2\nstudent2,hw1,1,illness\nstudent3,hw1,2147483647\n");

        $response = $controller->updateExtension();

        $this->assertSame('success', $response->json_response->json['status']);
        $this->assertTrue($this->mocked_methods['updateExtensions']);
    }

    public function testLateDaysCsvRejectsInvalidSecondRow(): void {
        $controller = $this->createCsvController();
        $this->uploadCsv("student,01/15/2026,2\nstudent2,01/15/2026,abc\n");

        $response = $controller->updateLateDays();

        $this->assertSame('fail', $response->json_response->json['status']);
        $this->assertStringContainsString('row 2', $response->json_response->json['message']);
        $this->assertFalse($this->mocked_methods['updateLateDays']);
    }

    public function testExtensionsCsvRejectsInvalidSecondRow(): void {
        $controller = $this->createCsvController();
        $this->uploadCsv("student,hw1,2\nstudent2,hw1,abc\n");

        $response = $controller->updateExtension();

        $this->assertSame('fail', $response->json_response->json['status']);
        $this->assertStringContainsString('row 2', $response->json_response->json['message']);
        $this->assertFalse($this->mocked_methods['updateExtensions']);
    }
}
