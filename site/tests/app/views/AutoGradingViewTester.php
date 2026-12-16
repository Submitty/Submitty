<?php

declare(strict_types=1);

namespace tests\app\views;

use app\libraries\Core;
use app\libraries\FileUtils;
use app\libraries\Output;
use app\libraries\Utils;
use app\models\Config;
use app\models\User;
use app\models\gradeable\AutoGradedGradeable;
use app\models\gradeable\AutoGradedTestcase;
use app\models\gradeable\AutoGradedVersion;
use app\models\gradeable\AutogradingConfig;
use app\models\gradeable\AutogradingTestcase;
use app\models\gradeable\Gradeable;
use app\models\gradeable\GradedGradeable;
use app\models\gradeable\Submitter;
use app\views\AutoGradingView;
use app\views\submission\HomeworkView;
use tests\BaseUnitTest;

class AutoGradingViewTester extends BaseUnitTest {
    private string $tmp_dir;
    private string $course_path;

    public function setUp(): void {
        $this->tmp_dir = FileUtils::joinPaths(sys_get_temp_dir(), Utils::generateRandomString());
        $this->course_path = FileUtils::joinPaths($this->tmp_dir, 'courses', 'f26', 'cs1');
        FileUtils::createDir($this->course_path, true);
        FileUtils::createDir(FileUtils::joinPaths($this->tmp_dir, 'to_be_graded_queue'), true);
        FileUtils::createDir(FileUtils::joinPaths($this->tmp_dir, 'in_progress_grading'), true);
    }

    public function tearDown(): void {
        if (is_dir($this->tmp_dir)) {
            FileUtils::recursiveRmdir($this->tmp_dir);
        }
    }

    private function buildCore(int $user_group): Core {
        $core = new Core();
        $core->setTesting(true);

        $config = new Config($core);
        $config->setDebug(true);
        $config->setTerm('f26');
        $config->setCourse('cs1');
        $config->setBaseUrl('https://submitty.test/');
        $config->setCoursePath($this->course_path);
        $config->setSubmittyPath($this->tmp_dir);
        $config->setTimezone(new \DateTimeZone('America/New_York'));
        $core->setConfig($config);

        $core->setUser(new User($core, [
            'user_id' => 'viewer',
            'user_givenname' => 'Test',
            'user_familyname' => 'Viewer',
            'user_pronouns' => '',
            'display_pronouns' => false,
            'user_email' => 'viewer@example.com',
            'user_email_secondary' => '',
            'user_email_secondary_notify' => false,
            'user_group' => $user_group,
        ]));

        $output = $this->getMockBuilder(Output::class)
            ->setConstructorArgs([$core])
            ->onlyMethods(['addVendorJs'])
            ->getMock();
        $output->loadTwig(false);
        $core->setOutput($output);
        $core->loadGradingQueue();

        return $core;
    }

    private function writeResultsFile(string $filename, array $payload): void {
        $results_dir = FileUtils::joinPaths($this->course_path, 'results', 'hw1', 'student1', '1');
        FileUtils::createDir($results_dir, true);
        file_put_contents(
            FileUtils::joinPaths($results_dir, $filename),
            json_encode($payload)
        );
    }

    private function createVersion(
        Core $core,
        bool $complete,
        int $visible_testcases,
        bool $queued = false,
        bool $grading = false,
        bool $with_history = false
    ): AutoGradedVersion {
        $autograding_config = $this->createMockModel(AutogradingConfig::class);
        $autograding_config->method('getTotalNonHidden')->willReturn($visible_testcases > 0 ? 10 : -1);
        $autograding_config->method('getTotalNonHiddenNonExtraCredit')->willReturn(10);
        $autograding_config->method('getTotalNonExtraCredit')->willReturn(10);
        $autograding_config->method('getHideTestDetails')->willReturn(false);
        $autograding_config->method('hasEarlySubmissionIncentive')->willReturn(false);
        $autograding_config->method('getPersonalizedTestcases')->willReturn([]);

        $testcase_models = [];
        for ($i = 0; $i < $visible_testcases; $i++) {
            $tc_cfg = new AutogradingTestcase($core, ['title' => "Test {$i}", 'points' => 5], $i);
            $testcase_models[] = new AutoGradedTestcase($core, $tc_cfg, '/r', '/rp', ['points_awarded' => 5]);
        }

        $gradeable = $this->createMockModel(Gradeable::class);
        $gradeable->method('getId')->willReturn('hw1');
        $gradeable->method('getAutogradingConfig')->willReturn($autograding_config);
        $gradeable->method('isTaGradeReleased')->willReturn(false);
        $gradeable->method('isTaGrading')->willReturn(false);

        $submitter = $this->createMockModel(Submitter::class);
        $submitter->method('getId')->willReturn('student1');
        $submitter->method('getAnonId')->willReturn('anon1');

        $auto_graded_gradeable = $this->createMockModel(AutoGradedGradeable::class);
        $auto_graded_gradeable->method('getActiveVersion')->willReturn(1);

        $graded_gradeable = $this->createMockModel(GradedGradeable::class);
        $graded_gradeable->method('getGradeable')->willReturn($gradeable);
        $graded_gradeable->method('getGradeableId')->willReturn('hw1');
        $graded_gradeable->method('getSubmitter')->willReturn($submitter);
        $graded_gradeable->method('getAutoGradedGradeable')->willReturn($auto_graded_gradeable);
        $graded_gradeable->method('isTaGradingComplete')->willReturn(false);

        $version = $this->getMockBuilder(AutoGradedVersion::class)
            ->setConstructorArgs([
                $core,
                $graded_gradeable,
                [
                    'version' => 1,
                    'non_hidden_non_extra_credit' => 5,
                    'non_hidden_extra_credit' => 0,
                    'hidden_non_extra_credit' => 0,
                    'hidden_extra_credit' => 0,
                    'submission_time' => '2026-12-16 10:00:00-0500',
                    'autograding_complete' => $complete,
                ],
            ])
            ->onlyMethods(['dockerErrorFileExists', 'getTestcases', 'isQueued', 'isGrading', 'getQueuePosition'])
            ->getMock();

        $version->method('dockerErrorFileExists')->willReturn(false);
        $version->method('getTestcases')->willReturn($testcase_models);
        $version->method('isQueued')->willReturn($queued);
        $version->method('isGrading')->willReturn($grading);
        $version->method('getQueuePosition')->willReturn($queued ? 1 : ($grading ? 0 : -1));

        if ($with_history) {
            $this->writeResultsFile('results.json', ['testcases' => []]);
            $this->writeResultsFile('history.json', [[
                'assignment_deadline' => '2026-12-20 23:59:59-0500',
                'submission_time' => '2026-12-16 10:00:00-0500',
                'queue_time' => '2026-12-16 10:00:01-0500',
                'batch_regrade' => false,
                'grading_began' => '2026-12-16 10:00:02-0500',
                'wait_time' => 1,
                'grading_finished' => '2026-12-16 10:00:05-0500',
                'grade_time' => 3,
                'autograde_result' => 'Automatic grading total: 5 / 5',
                'first_access_time' => '',
                'access_duration' => -1,
            ]]);
        }

        return $version;
    }

    private function writeSampleError(array $overrides = []): void {
        $this->writeResultsFile('autograding_error.json', array_merge([
            'schema_version' => 1,
            'source' => 'worker',
            'error_type' => 'worker_crash',
            'message' => 'The autograder crashed while processing this submission.',
            'detail' => 'ValueError: internal_secret_detail',
            'timestamp' => '2026-12-16 10:01:00-0500',
            'job_id' => 'job1',
        ], $overrides));
    }

    public function testStudentDoesNotSeeDetailOnFailedRegrade(): void {
        $this->writeSampleError();
        $core = $this->buildCore(User::GROUP_STUDENT);
        $version = $this->createVersion($core, true, 1);

        $view = new AutoGradingView($core, $core->getOutput());
        $html = $view->showResults($version);

        $this->assertStringContainsString('The autograder crashed while processing this submission.', $html);
        $this->assertStringNotContainsString('internal_secret_detail', $html);
        $this->assertStringNotContainsString('Error Details:', $html);
    }

    public function testGraderSeesDetailOnFailedRegrade(): void {
        $this->writeSampleError();
        $core = $this->buildCore(User::GROUP_INSTRUCTOR);
        $version = $this->createVersion($core, true, 1);

        $view = new AutoGradingView($core, $core->getOutput());
        $html = $view->showResults($version);

        $this->assertStringContainsString('The autograder crashed while processing this submission.', $html);
        $this->assertStringContainsString('Error Details:', $html);
        $this->assertStringContainsString('ValueError: internal_secret_detail', $html);
    }

    public function testXssPayloadsAreHtmlEscaped(): void {
        $this->writeSampleError([
            'message' => '<script>alert(1)</script>',
            'detail' => '<img src=x onerror=alert(2)>',
        ]);
        $core = $this->buildCore(User::GROUP_INSTRUCTOR);
        $version = $this->createVersion($core, true, 1);

        $view = new AutoGradingView($core, $core->getOutput());
        $html = $view->showResults($version);

        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringNotContainsString('<img src=x onerror=alert(2)>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringContainsString('&lt;img src=x onerror=alert(2)&gt;', $html);
    }

    public function testQueuedOrInProgressSubmissionHidesStaleErrorBanner(): void {
        $this->writeSampleError();
        $core = $this->buildCore(User::GROUP_INSTRUCTOR);
        $queued_version = $this->createVersion($core, true, 1, true, false);
        $grading_version = $this->createVersion($core, true, 1, false, true);

        $view = new AutoGradingView($core, $core->getOutput());
        $queued_html = $view->showResults($queued_version);
        $grading_html = $view->showResults($grading_version);

        $this->assertStringNotContainsString('The autograder crashed', $queued_html);
        $this->assertStringContainsString('checkRefreshPage(', $queued_html);
        $this->assertStringNotContainsString('The autograder crashed', $grading_html);
        $this->assertStringContainsString('checkRefreshPage(', $grading_html);
    }

    public function testFirstTimeFailureVisibleInTaGradingPanel(): void {
        $this->writeSampleError();
        $core = $this->buildCore(User::GROUP_LIMITED_ACCESS_GRADER);
        $version = $this->createVersion($core, false, 0);

        $view = new AutoGradingView($core, $core->getOutput());
        $html = $view->showResults($version, true, true, true);

        $this->assertStringContainsString('The autograder crashed while processing this submission.', $html);
        $this->assertStringContainsString('ValueError: internal_secret_detail', $html);
        $this->assertStringContainsString('Autograding Results Incomplete', $html);
    }

    public function testFailedRegradeVisibleEvenWithZeroVisibleTestcases(): void {
        $this->writeSampleError();
        $core = $this->buildCore(User::GROUP_STUDENT);
        $version = $this->createVersion($core, true, 0);

        $view = new AutoGradingView($core, $core->getOutput());
        $html = $view->showResults($version);

        $this->assertStringContainsString('The autograder crashed while processing this submission.', $html);
        $this->assertStringContainsString('No Autograding for this Gradeable', $html);
    }

    private function renderHomeworkAutogradingBox(
        Core $core,
        AutoGradedVersion $version
    ): string {
        $hw_view = new HomeworkView($core, $core->getOutput());
        $method = new \ReflectionMethod($hw_view, 'renderAutogradingBox');
        return $method->invoke($hw_view, $version->getGradedGradeable(), $version, false);
    }

    public function testHomeworkViewFirstTimeFailureShowsBoxMessageWithoutDuplicateAndSuppressesRefresh(): void {
        $this->writeSampleError();
        $core = $this->buildCore(User::GROUP_STUDENT);
        $version = $this->createVersion($core, false, 0);

        $html = $this->renderHomeworkAutogradingBox($core, $version);

        $this->assertSame(1, substr_count($html, 'The autograder crashed while processing this submission.'));
        $this->assertStringNotContainsString('internal_secret_detail', $html);
        $this->assertStringNotContainsString('loadAttempt', $html);
    }

    public function testHomeworkViewGraderSeesTechnicalDetailOnFirstTimeFailure(): void {
        $this->writeSampleError();
        $core = $this->buildCore(User::GROUP_INSTRUCTOR);
        $version = $this->createVersion($core, false, 0);

        $html = $this->renderHomeworkAutogradingBox($core, $version);

        $this->assertSame(1, substr_count($html, 'The autograder crashed while processing this submission.'));
        $this->assertStringContainsString('Technical detail: ValueError: internal_secret_detail', $html);
        $this->assertStringNotContainsString('loadAttempt', $html);
    }

    public function testHomeworkViewFailedRegradeWithHistoryShowsBannerOnce(): void {
        $this->writeSampleError();
        foreach ([1, 0] as $visible_count) {
            $core = $this->buildCore(User::GROUP_INSTRUCTOR);
            $version = $this->createVersion($core, true, $visible_count, false, false, true);

            $html = $this->renderHomeworkAutogradingBox($core, $version);

            $this->assertSame(1, substr_count($html, 'The autograder crashed while processing this submission.'));
            $this->assertStringContainsString('Error Details:', $html);
            $this->assertStringContainsString('ValueError: internal_secret_detail', $html);
        }
    }

    public function testHomeworkViewGenericFailureKeepsAutoRefreshScript(): void {
        $core = $this->buildCore(User::GROUP_STUDENT);
        $version = $this->createVersion($core, false, 0);

        $html = $this->renderHomeworkAutogradingBox($core, $version);

        $this->assertStringContainsString('Something went wrong when grading this submission.', $html);
        $this->assertStringContainsString('loadAttempt', $html);
    }
}
