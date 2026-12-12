<?php

namespace tests\app\controllers\image_submission_files;

use app\controllers\image_submission_files\ImageController;
use app\controllers\image_submission_files\PDFController;
use app\libraries\Access;
use app\libraries\Core;
use app\libraries\FileUtils;
use app\libraries\PdfAnnotationFiles;
use app\libraries\Utils;
use app\models\gradeable\AutoGradedGradeable;
use app\models\gradeable\AutoGradedVersion;
use app\models\gradeable\Gradeable;
use app\models\gradeable\GradedGradeable;
use app\models\gradeable\Submitter;
use app\models\User;
use InvalidArgumentException;
use tests\BaseUnitTest;

class PdfAnnotationPagesTester extends BaseUnitTest {
    private string $course_path;
    private string $pdf_path;
    private string $output_dir;

    public function setUp(): void {
        $this->course_path = FileUtils::joinPaths(sys_get_temp_dir(), Utils::generateRandomString());
        $this->pdf_path = FileUtils::joinPaths($this->course_path, 'submissions/hw1/testUser/2/part/report.PDF');
        FileUtils::createDir(dirname($this->pdf_path), true);
        file_put_contents($this->pdf_path, 'PDF fixture for queue tests');
        FileUtils::createDir(FileUtils::joinPaths($this->course_path, 'daemon_job_queue'));
        $this->output_dir = FileUtils::joinPaths(
            $this->course_path,
            'pdf_annotation_pages',
            'hw1',
            'testUser',
            '2',
            hash('sha256', 'part/report.PDF')
        );
    }

    public function tearDown(): void {
        FileUtils::recursiveRmdir($this->course_path);
        $_POST = [];
    }

    private function makeCore(bool $grader, bool $released = false, bool $grading_complete = true): Core {
        $gradeable = $this->createMockModel(Gradeable::class);
        $gradeable->method('getId')->willReturn('hw1');
        $gradeable->method('isStudentView')->willReturn(true);
        $gradeable->method('canStudentDownload')->willReturn(true);
        $gradeable->method('isTaGrading')->willReturn(true);
        $gradeable->method('hasReleaseDate')->willReturn(true);
        $gradeable->method('isTaGradeReleased')->willReturn($released);
        $gradeable->method('getMinGradingGroup')->willReturn(User::GROUP_LIMITED_ACCESS_GRADER);

        $version = $this->createMockModel(AutoGradedVersion::class);
        $version->method('getFiles')->willReturn(['submissions' => [[
            'name' => 'report.PDF', 'relative_name' => 'part/report.PDF', 'path' => $this->pdf_path,
        ]]]);
        $auto_graded = $this->createMockModel(AutoGradedGradeable::class);
        $auto_graded->method('getActiveVersion')->willReturn(2);
        $auto_graded->method('getHighestVersion')->willReturn(2);
        $auto_graded->method('getAutoGradedVersionInstance')->willReturnMap([[2, $version]]);

        $submitter = $this->createMockModel(Submitter::class);
        $submitter->method('getId')->willReturn('testUser');
        $graded = $this->createMockModel(GradedGradeable::class);
        $graded->method('getGradeable')->willReturn($gradeable);
        $graded->method('getSubmitter')->willReturn($submitter);
        $graded->method('getAutoGradedGradeable')->willReturn($auto_graded);
        $graded->method('isTaGradingComplete')->willReturn($grading_complete);

        $core = $this->createMockCore(
            ['course_path' => $this->course_path, 'tmp_path' => $this->course_path],
            ['access_grading' => $grader],
            [
                'getGradeableConfig' => $gradeable,
                'getGradedGradeable' => $graded,
                'getSubmitterIdFromAnonId' => 'testUser',
                'getSubmitterById' => $submitter,
                'getGradedGradeableForSubmitter' => $graded,
            ],
            ['grading.electronic.grade']
        );
        $core->getAccess()->method('checkGroupPrivilege')->willReturn($grader);
        $core->getUser()->method('getGroup')->willReturn($grader ? User::GROUP_INSTRUCTOR : User::GROUP_STUDENT);
        $submitter->method('getUser')->willReturn($core->getUser());
        return $core;
    }

    public function testQueueReusesTheJobAndReturnsTheCompletedPages(): void {
        $controller = new PDFController($this->makeCore(true));
        $_POST = ['user_id' => 'anon123', 'relative_path' => 'part/report.PDF', 'version' => '2', 'start' => '1'];
        $this->assertSame([], $controller->splitSubmissionPdf('hw1')->json['data']['pages']);
        $this->assertSame([], $controller->splitSubmissionPdf('hw1')->json['data']['pages']);
        $jobs = glob(FileUtils::joinPaths($this->course_path, 'daemon_job_queue', '*.json'));
        $this->assertCount(1, $jobs);
        $job = json_decode(file_get_contents($jobs[0]), true);
        $this->assertSame('GeneratePdfAnnotationPages', $job['job']);
        $this->assertSame(realpath($this->pdf_path), $job['pdf_file_path']);
        $this->assertSame($this->output_dir, $job['output_dir']);
        $this->assertSame(dirname($this->output_dir), $job['staging_dir']);

        FileUtils::createDir($this->output_dir, true);
        file_put_contents(FileUtils::joinPaths($this->output_dir, 'page-1.jpg'), 'Generated image');
        unlink($jobs[0]);
        $_POST['start'] = '0';
        $pages = $controller->splitSubmissionPdf('hw1')->json['data']['pages'];
        $this->assertCount(1, $pages);
        $this->assertSame('Page 1', $pages[0]['label']);
        $this->assertSame(2, PdfAnnotationFiles::parsePage($pages[0]['path'])['version']);
    }

    public function testStudentCannotQueueConversion(): void {
        $_POST = ['user_id' => 'anon123', 'relative_path' => 'part/report.PDF', 'version' => '2', 'start' => '1'];
        $controller = new PDFController($this->makeCore(false));
        $this->assertSame('fail', $controller->splitSubmissionPdf('hw1')->json['status']);
        $this->assertSame([], glob(FileUtils::joinPaths($this->course_path, 'daemon_job_queue', '*.json')));
    }

    public function testQueueLimitsDistinctConversionsWhileAllowingRetries(): void {
        $queue_dir = FileUtils::joinPaths($this->course_path, 'daemon_job_queue');
        $pending = FileUtils::joinPaths($queue_dir, 'pdf_annotation_pending.json');
        $running = FileUtils::joinPaths($queue_dir, 'pdf_annotation_running.json');
        foreach ([$pending, $running, FileUtils::joinPaths($queue_dir, 'PROCESSING_pdf_annotation_running.json')] as $path) {
            file_put_contents($path, '{}');
        }

        $controller = new PDFController($this->makeCore(true));
        $_POST = ['user_id' => 'anon123', 'relative_path' => 'part/report.PDF', 'version' => '2', 'start' => '1'];
        $this->assertSame('PDF conversion is busy. Try again in a moment.', $controller->splitSubmissionPdf('hw1')->json['message']);
        $this->assertCount(2, glob(FileUtils::joinPaths($queue_dir, 'pdf_annotation_*.json')));

        unlink($pending);
        $this->assertSame('success', $controller->splitSubmissionPdf('hw1')->json['status']);
        $this->assertSame('success', $controller->splitSubmissionPdf('hw1')->json['status']);
        $this->assertCount(2, glob(FileUtils::joinPaths($queue_dir, 'pdf_annotation_*.json')));
    }

    public function testStudentCanReadFeedbackAfterRelease(): void {
        FileUtils::createDir($this->output_dir, true);
        file_put_contents(FileUtils::joinPaths($this->output_dir, 'page-1.jpg'), 'Generated image');
        $page = PdfAnnotationFiles::DIRECTORY . '/2/' . hash('sha256', 'part/report.PDF') . '/page-1.jpg';
        $this->writeFeedbackFixture(2, $page);

        $unreleased = new ImageController($this->makeCore(false));
        $this->assertSame('fail', $unreleased->showStudentImg('hw1', 'page-1.jpg', $page, $page)->json['status']);
        $released = new ImageController($this->makeCore(false, true));
        $response = $released->showStudentImg('hw1', 'page-1.jpg', $page, $page)->json;
        $this->assertSame('success', $response['status']);
        $this->assertArrayHasKey('instructor', $response['data']['annotations']);
    }

    public function testRawPdfFeedbackRequiresCompletedReleasedGradingForTheActiveVersion(): void {
        $pdf_hash = hash('sha256', 'part/report.PDF');
        $active = $this->writeFeedbackFixture(2, "pdf_annotation_pages/2/$pdf_hash/page-1.jpg");
        $inactive = $this->writeFeedbackFixture(1, "pdf_annotation_pages/1/$pdf_hash/page-1.jpg");
        $bulk_image = $this->writeFeedbackFixture(2, 'submissions_processed/hw1/testUser/2/upload_page_01.jpg');

        $unreleased = $this->makeCore(false);
        $this->assertFalse((new Access($unreleased))->canUser($unreleased->getUser(), 'path.read', ['dir' => 'annotations', 'path' => $active]));
        $this->assertTrue((new Access($unreleased))->canUser($unreleased->getUser(), 'path.read', ['dir' => 'annotations', 'path' => $bulk_image]));

        $incomplete = $this->makeCore(false, true, false);
        $this->assertFalse((new Access($incomplete))->canUser($incomplete->getUser(), 'path.read', ['dir' => 'annotations', 'path' => $active]));

        $released = $this->makeCore(false, true);
        $access = new Access($released);
        $this->assertFalse($access->canUser($released->getUser(), 'path.read', ['dir' => 'annotations', 'path' => $inactive]));
        $this->assertTrue($access->canUser($released->getUser(), 'path.read', ['dir' => 'annotations', 'path' => $active]));
    }

    private function writeFeedbackFixture(int $version, string $reference): string {
        $name = md5($reference) . '_instructor.json';
        $directory = FileUtils::joinPaths($this->course_path, "annotations/hw1/testUser/$version");
        if (!is_dir($directory)) {
            FileUtils::createDir($directory, true);
        }
        FileUtils::writeJsonFile(FileUtils::joinPaths($directory, $name), [
            'file_path' => $reference,
            'grader_id' => 'instructor',
            'annotations' => ['markers' => [['typeName' => 'FrameMarker']]],
        ]);
        return $this->course_path . "/annotations/hw1/testUser/$version/$name";
    }

    public function testPdfPageStorageIsNotAnOrdinaryDownloadDirectory(): void {
        $access = new Access($this->makeCore(false, true));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown directory pdf_annotation_pages');
        $access->resolveDirPath('pdf_annotation_pages', FileUtils::joinPaths($this->output_dir, 'page-1.jpg'));
    }
}
