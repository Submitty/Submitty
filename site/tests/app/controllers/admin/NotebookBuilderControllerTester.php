<?php

namespace tests\app\controllers\admin;

use app\controllers\admin\NotebookBuilderController;
use app\libraries\FileUtils;
use app\libraries\response\RedirectResponse;
use app\libraries\Utils;
use app\models\gradeable\Gradeable;
use tests\BaseUnitTest;

class NotebookBuilderControllerTester extends BaseUnitTest {
    use \phpmock\phpunit\PHPMock;

    private string $course_path;

    public static function setUpBeforeClass(): void {
        self::defineFunctionMock('app\\controllers\\admin', 'mkdir');
    }

    public function setUp(): void {
        $this->course_path = FileUtils::joinPaths(sys_get_temp_dir(), Utils::generateRandomString());
        FileUtils::createDir(FileUtils::joinPaths($this->course_path, 'config_upload'), true);
        file_put_contents(FileUtils::joinPaths($this->course_path, 'config.json'), '{}');
    }

    public function tearDown(): void {
        FileUtils::recursiveRmdir($this->course_path);
    }

    public function testNewNotebookReportsDirectoryThatCannotBeCreated(): void {
        $gradeable = $this->createMock(Gradeable::class);
        $gradeable->method('getId')->willReturn('hw1');
        $core = $this->createMockCore(
            ['course_path' => $this->course_path],
            [],
            ['getGradeableConfig' => $gradeable]
        );
        $core->getConfig()->method('getCourseJsonPath')->willReturn(FileUtils::joinPaths($this->course_path, 'config.json'));
        $core->method('buildCourseUrl')->willReturn('update_url');
        $core->expects($this->once())->method('addErrorMessage')->with('Could not create a directory for the notebook.');
        $gradeable->expects($this->never())->method('setAutogradingConfigPath');
        $mkdir = $this->getFunctionMock('app\\controllers\\admin', 'mkdir');
        $mkdir->expects($this->exactly(3))->willReturn(false);

        $response = (new NotebookBuilderController($core))->builder('hw1', 'new');
        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame('update_url?nav_tab=1', $response->url);
    }
}
