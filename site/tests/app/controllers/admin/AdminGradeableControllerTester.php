<?php

namespace tests\app\controllers\admin;

use app\controllers\admin\AdminGradeableController;
use app\libraries\FileUtils;
use app\models\gradeable\Gradeable;
use tests\BaseUnitTest;

class AdminGradeableControllerTester extends BaseUnitTest {
    /** @var string|null */
    private $temp_dir = null;

    public function tearDown(): void {
        if ($this->temp_dir !== null && is_dir($this->temp_dir)) {
            FileUtils::recursiveRmdir($this->temp_dir);
            $this->temp_dir = null;
        }
        parent::tearDown();
    }

    public function testDeleteGradeableDeletesRecordFormConfigAndEnqueuesBuild(): void {
        $this->temp_dir = FileUtils::joinPaths(sys_get_temp_dir(), 'submitty_delete_gradeable_test_' . uniqid());
        $course_path = FileUtils::joinPaths($this->temp_dir, 'course');
        $submitty_path = FileUtils::joinPaths($this->temp_dir, 'submitty');
        $form_dir = FileUtils::joinPaths($course_path, 'config', 'form');
        $queue_dir = FileUtils::joinPaths($submitty_path, 'daemon_job_queue');
        FileUtils::createDir($form_dir, true);
        FileUtils::createDir($queue_dir, true);

        $form_file = FileUtils::joinPaths($form_dir, 'form_hw1.json');
        file_put_contents($form_file, '{"gradeable_id":"hw1"}');
        $this->assertFileExists($form_file);

        $gradeable = $this->createMockModel(Gradeable::class);
        $gradeable->method('canDelete')->willReturn(true);

        $core = $this->createMockCore(
            [
                'semester' => 'f26',
                'course' => 'sample',
                'course_path' => $course_path,
                'tmp_path' => $submitty_path,
            ],
            [],
            [
                'getGradeableConfig' => $gradeable,
                'deleteGradeable' => null,
            ]
        );
        $core->method('buildCourseUrl')->willReturn('/courses/f26/sample');
        $core->expects($this->once())->method('redirect')->with('/courses/f26/sample');

        $controller = new AdminGradeableController($core);
        $controller->deleteGradeable('hw1');

        $this->assertMethodCalled('getGradeableConfig');
        $this->assertMethodCalled('deleteGradeable');
        $this->assertFileDoesNotExist($form_file);

        $build_job_file = FileUtils::joinPaths($queue_dir, 'f26__sample__hw1.json');
        $this->assertFileExists($build_job_file);
        $job_data = json_decode((string) file_get_contents($build_job_file), true);
        $this->assertSame(
            [
                'job' => 'BuildConfig',
                'semester' => 'f26',
                'course' => 'sample',
                'gradeable' => 'hw1',
            ],
            $job_data
        );
    }

    public function testDeleteGradeableRejectsInvalidGradeableId(): void {
        $core = $this->createMockCore(
            [
                'semester' => 'f26',
                'course' => 'sample',
            ],
            [],
            [
                'deleteGradeable' => null,
            ]
        );
        $core->getQueries()->method('getGradeableConfig')->willThrowException(
            new \InvalidArgumentException('Gradeable does not exist!')
        );
        $core->method('buildCourseUrl')->willReturn('/courses/f26/sample');
        $core->expects($this->once())
            ->method('addErrorMessage')
            ->with('Invalid gradeable id');
        $core->expects($this->once())
            ->method('redirect')
            ->with('/courses/f26/sample')
            ->willThrowException(new \RuntimeException('redirected'));

        $controller = new AdminGradeableController($core);

        try {
            $controller->deleteGradeable('missing_hw');
            $this->fail('Expected redirect to halt execution');
        }
        catch (\RuntimeException $e) {
            $this->assertSame('redirected', $e->getMessage());
        }

        $this->assertFalse($this->mocked_methods['deleteGradeable']);
    }

    public function testDeleteGradeableRejectsNonDeletableGradeable(): void {
        $gradeable = $this->createMockModel(Gradeable::class);
        $gradeable->method('canDelete')->willReturn(false);

        $core = $this->createMockCore(
            [
                'semester' => 'f26',
                'course' => 'sample',
            ],
            [],
            [
                'getGradeableConfig' => $gradeable,
                'deleteGradeable' => null,
            ]
        );
        $core->method('buildCourseUrl')->willReturn('/courses/f26/sample');
        $core->expects($this->once())
            ->method('addErrorMessage')
            ->with('Gradeable locked_hw cannot be deleted.');
        $core->expects($this->once())
            ->method('redirect')
            ->with('/courses/f26/sample')
            ->willThrowException(new \RuntimeException('redirected'));

        $controller = new AdminGradeableController($core);

        try {
            $controller->deleteGradeable('locked_hw');
            $this->fail('Expected redirect to halt execution');
        }
        catch (\RuntimeException $e) {
            $this->assertSame('redirected', $e->getMessage());
        }

        $this->assertFalse($this->mocked_methods['deleteGradeable']);
    }
}
