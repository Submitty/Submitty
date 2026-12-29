<?php

namespace tests\app\controllers\grading;

use app\controllers\grading\ElectronicGraderController;
use app\entities\grading_cluster\GradingCluster;
use app\entities\grading_cluster\GradingClusterAlgorithm;
use app\entities\grading_cluster\GradingClusterConfig;
use app\entities\grading_cluster\GradingClusterMember;
use app\libraries\database\AbstractDatabase;
use app\libraries\DiffViewer;
use app\libraries\FileUtils;
use app\libraries\GradeableType;
use app\libraries\Logger;
use app\models\GradeableAutocheck;
use app\models\User;
use app\models\gradeable\AutoGradedGradeable;
use app\models\gradeable\AutoGradedTestcase;
use app\models\gradeable\AutoGradedVersion;
use app\models\gradeable\AutogradingTestcase;
use app\models\gradeable\Component;
use app\models\gradeable\Gradeable;
use app\models\gradeable\GradedComponent;
use app\models\gradeable\GradedGradeable;
use app\models\gradeable\TaGradedGradeable;
use app\repositories\grading_cluster\GradingClusterConfigRepository;
use app\repositories\grading_cluster\GradingClusterRepository;
use tests\BaseUnitTest;

class ElectronicGraderControllerTester extends BaseUnitTest {
    private function createGradeable(bool $grades_released) {
        $gradeable = $this->createMockModel(Gradeable::class);
        $gradeable->method('getType')->willReturn(GradeableType::ELECTRONIC_FILE);
        $gradeable->method('isTaGrading')->willReturn(false);
        $gradeable->method('isTaGradeReleased')->willReturn($grades_released);
        return $gradeable;
    }

    /**
     * A graded gradeable whose version 1 has a single test case with a single autocheck.
     */
    private function createAutoGradedGradeable(bool $hidden) {
        $diff_viewer = $this->createMock(DiffViewer::class);
        $diff_viewer->method('getDisplayActual')->willReturn('actual output');
        $diff_viewer->method('getDisplayExpected')->willReturn('expected output');
        $diff_viewer->method('getWhiteSpaces')->willReturn([]);

        $autocheck = $this->createMockModel(GradeableAutocheck::class);
        $autocheck->method('getDiffViewer')->willReturn($diff_viewer);

        $testcase_config = $this->createMockModel(AutogradingTestcase::class);
        $testcase_config->method('isHidden')->willReturn($hidden);
        $testcase_config->method('isReleaseHiddenDetails')->willReturn(true);

        $testcase = $this->createMockModel(AutoGradedTestcase::class);
        $testcase->method('getTestcase')->willReturn($testcase_config);
        $testcase->method('getAutocheck')->willReturn($autocheck);

        $version = $this->createMockModel(AutoGradedVersion::class);
        $version->method('getTestcases')->willReturn([$testcase]);
        $version->method('getVersion')->willReturn(1);

        $auto_graded_gradeable = $this->createMockModel(AutoGradedGradeable::class);
        $auto_graded_gradeable->method('getAutoGradedVersions')->willReturn([1 => $version]);

        $graded_gradeable = $this->createMockModel(GradedGradeable::class);
        $graded_gradeable->method('getAutoGradedGradeable')->willReturn($auto_graded_gradeable);
        $graded_gradeable->method('getOrCreateTaGradedGradeable')->willReturn($this->createMockModel(TaGradedGradeable::class));
        return $graded_gradeable;
    }

    private function removeEmpty(bool $hidden, array $access, int $group, bool $grades_released = false): array {
        $core = $this->createMockCore([], [], [
            'getGradeableConfig' => $this->createGradeable($grades_released),
            'getGradedGradeable' => $this->createAutoGradedGradeable($hidden),
        ], $access);
        $core->getUser()->method('getGroup')->willReturn($group);
        $controller = new ElectronicGraderController($core);
        $controller->ajaxRemoveEmpty('hw1', 'student', '0', 'original', '1', 'actual', '0');
        return json_decode($core->getOutput()->getOutput(), true);
    }

    public function testRemoveEmptyRequiresLoadChecks(): void {
        $response = $this->removeEmpty(false, [], User::GROUP_STUDENT);
        $this->assertSame('fail', $response['status']);
        $this->assertSame('Insufficient permissions to view this output', $response['message']);
    }

    public function testRemoveEmptyReturnsVisibleTestcase(): void {
        $response = $this->removeEmpty(false, ['autograding.load_checks'], User::GROUP_STUDENT);
        $this->assertSame('success', $response['status']);
        $this->assertSame('actual output', $response['data']['html']);
    }

    public function testRemoveEmptyHidesHiddenTestcaseWithoutPermission(): void {
        $response = $this->removeEmpty(true, ['autograding.load_checks'], User::GROUP_STUDENT);
        $this->assertSame('fail', $response['status']);
        $this->assertSame('Insufficient permissions to view this output', $response['message']);
    }

    public function testRemoveEmptyHidesHiddenTestcaseBeforeStudentRelease(): void {
        $response = $this->removeEmpty(true, ['autograding.load_checks', 'autograding.show_hidden_cases'], User::GROUP_STUDENT, false);
        $this->assertSame('fail', $response['status']);
        $this->assertSame('Insufficient permissions to view this output', $response['message']);
    }

    public function testRemoveEmptyReturnsHiddenTestcaseToStudentAfterRelease(): void {
        $response = $this->removeEmpty(true, ['autograding.load_checks', 'autograding.show_hidden_cases'], User::GROUP_STUDENT, true);
        $this->assertSame('success', $response['status']);
        $this->assertSame('actual output', $response['data']['html']);
    }

    public function testRemoveEmptyReturnsHiddenTestcaseToGraders(): void {
        $response = $this->removeEmpty(true, ['autograding.load_checks', 'autograding.show_hidden_cases'], User::GROUP_INSTRUCTOR);
        $this->assertSame('success', $response['status']);
        $this->assertSame('actual output', $response['data']['html']);
    }

    public static function clusterVersionConflictProvider(): array {
        return [
            'selected student has a conflict' => [
                true, [2, 1], [2, 1], [true, false], 2, []
            ],
            'selected student resubmitted after clustering and grades individually' => [
                true, [1, 1], [2, 1], [true, false], 2, [2]
            ],
            'unclustered student grades individually' => [
                true, [2, 1], [2, 1], [true, false], 2, [2], null, null, false
            ],
            'unclustered student retains the displayed version' => [
                true, [2, 1], [2, 1], [false, false], 1, [1], null, null, false
            ],
            'missing graded gradeable does not emit a second response' => [
                true, [2, 3], [2, 3], [false, false], 2, [2], null, null, true, true
            ],
            'another eligible member has a conflict' => [
                true, [2, 3], [2, 3], [false, true], 2, []
            ],
            'no conflicts including previously ungraded member' => [
                true, [2, 3], [2, 3], [false, null], 2, [2, 3]
            ],
            'conflicted student removed from cluster is not graded' => [
                true, [2, 1], [2, 3], [false, true], 2, [2]
            ],
            'ordinary grading can still resolve a conflict' => [
                false, [2, 1], [2, 1], [true, false], 2, [2]
            ],
            'stale displayed version' => [
                true, [2, 1], [2, 1], [false, false], 1, []
            ],
            'member active version changed after cluster lookup' => [
                true, [2, 3], [2, 3], [false, false], 2, [], [2, 4], ['student-a' => 2, 'student-b' => 4]
            ],
            'locked version differs from loaded version' => [
                true, [2, 3], [2, 3], [false, false], 2, [], null, ['student-a' => 2, 'student-b' => 4]
            ],
            'eligible member has no row to lock' => [
                true, [2, 3], [2, 3], [false, false], 2, [], null, ['student-a' => 2]
            ]
        ];
    }

    /**
     * @dataProvider clusterVersionConflictProvider
     */
    public function testSaveGradedComponentWithVersionConflicts(
        bool $cluster_mode,
        array $cluster_versions,
        array $active_versions,
        array $conflicts,
        int $display_version,
        array $expected_saved_versions,
        ?array $loaded_active_versions = null,
        ?array $locked_active_versions = null,
        bool $has_cluster = true,
        bool $missing_member = false
    ): void {
        $is_cluster_save = $cluster_mode && $has_cluster && $cluster_versions[0] === $active_versions[0];
        $component = $this->createMockModel(Component::class);
        $gradeable = $this->createMockModel(Gradeable::class);
        $gradeable->method('getType')->willReturn(GradeableType::ELECTRONIC_FILE);
        $gradeable->method('getComponent')->willReturn($component);
        $gradeable->method('getAllowCustomMarks')->willReturn(true);

        $core = $this->createMockCore(
            [],
            ['access_full_grading' => true],
            [
                'getGradeableConfig' => $gradeable,
                'getSubmitterIdFromAnonId' => 'student-a',
                'getActiveVersions' => array_combine(['student-a', 'student-b'], $active_versions)
            ],
            ['grading.electronic.save_graded_component']
        );
        $core->getConfig()->method('isSubmissionClusteringEnabled')->willReturn(true);

        $config = new GradingClusterConfig('hw1', GradingClusterAlgorithm::SingleCluster);
        $cluster = new GradingCluster($config, 'Test cluster');
        new GradingClusterMember($cluster, 'student-a', null, $cluster_versions[0]);
        new GradingClusterMember($cluster, 'student-b', null, $cluster_versions[1]);
        $config_repository = $this->createMock(GradingClusterConfigRepository::class);
        $config_repository->method('hasClusters')->willReturn(true);
        $cluster_repository = $this->createMock(GradingClusterRepository::class);
        $cluster_repository->method('findClusterBySubmitter')->willReturn($has_cluster ? $cluster : null);
        $core->getCourseEntityManager()->method('getRepository')->willReturnCallback(
            fn ($class) => $class === GradingClusterConfig::class ? $config_repository : $cluster_repository
        );

        $gradeables = [];
        $prepared_submitters = [];
        foreach (['student-a', 'student-b'] as $index => $id) {
            $auto_graded = $this->createMockModel(AutoGradedGradeable::class);
            $auto_graded->method('getActiveVersion')->willReturn(($loaded_active_versions ?? $active_versions)[$index]);
            $ta_graded = $this->createMockModel(TaGradedGradeable::class);
            $ta_graded->method('hasVersionConflict')->willReturn($conflicts[$index] ?? false);
            $ta_graded->method('getOrCreateGradedComponent')->willReturn($this->createMockModel(GradedComponent::class));

            $graded = $this->createMockModel(GradedGradeable::class);
            $graded->method('getAutoGradedGradeable')->willReturn($auto_graded);
            $graded->method('getTaGradedGradeable')->willReturn($conflicts[$index] === null ? null : $ta_graded);
            $graded->method('getOrCreateTaGradedGradeable')->willReturnCallback(
                function () use ($id, $ta_graded, &$prepared_submitters) {
                    $prepared_submitters[] = $id;
                    return $ta_graded;
                }
            );
            $gradeables[$id] = $graded;
        }
        $core->getQueries()->method('getGradedGradeable')->willReturnCallback(
            fn ($gradeable, $id) => $missing_member && $id === 'student-b' ? null : $gradeables[$id]
        );

        $db = $this->createMock(AbstractDatabase::class);
        $transaction_events = [];
        $core->getQueries()->expects($is_cluster_save ? $this->once() : $this->never())
            ->method('getActiveVersionsForUpdate')
            ->willReturnCallback(function ($gradeable, $ids) use ($active_versions, $cluster_versions, $locked_active_versions, &$transaction_events) {
                $this->assertSame(['beginTransaction'], $transaction_events);
                $expected_ids = $cluster_versions[0] !== $active_versions[0] || $cluster_versions[1] !== $active_versions[1]
                    ? ['student-a']
                    : ['student-a', 'student-b'];
                $this->assertSame($expected_ids, $ids);
                $transaction_events[] = 'lockActiveVersions';
                return $locked_active_versions ?? array_combine(['student-a', 'student-b'], $active_versions);
            });
        foreach (['beginTransaction', 'commit', 'rollback'] as $method) {
            $db->method($method)->willReturnCallback(function () use ($method, &$transaction_events) {
                $transaction_events[] = $method;
            });
        }
        $db->method('inTransaction')->willReturnCallback(
            function () use (&$transaction_events) {
                return in_array('beginTransaction', $transaction_events, true) && !in_array('commit', $transaction_events, true) && !in_array('rollback', $transaction_events, true);
            }
        );
        $core->method('getCourseDB')->willReturn($db);

        $saved_versions = [];
        $controller = $this->getMockBuilder(ElectronicGraderController::class)
            ->setConstructorArgs([$core])
            ->onlyMethods(['saveGradedComponent'])
            ->getMock();
        $controller->method('saveGradedComponent')->willReturnCallback(
            function ($ta_grade, $graded_component, $grader, $points, $message, $marks, $version) use (&$saved_versions, &$transaction_events, $is_cluster_save) {
                if ($is_cluster_save) {
                    $this->assertSame(['beginTransaction', 'lockActiveVersions'], $transaction_events);
                }
                $saved_versions[] = $version;
            }
        );

        $original_post = $_POST;
        $original_server = $_SERVER;
        $original_log_path = Logger::getLogPath();
        $log_path = FileUtils::joinPaths(sys_get_temp_dir(), uniqid('cluster-grading-test-'));
        FileUtils::createDir(FileUtils::joinPaths($log_path, 'ta_grading'), true);
        try {
            Logger::setLogPath($log_path);
            $_SERVER['HTTP_USER_AGENT'] = 'PHPUnit';
            $_POST = [
                'anon_id' => 'anonymous-a',
                'component_id' => '1',
                'custom_message' => 'feedback',
                'custom_points' => '1',
                'graded_version' => (string) $display_version,
                'cluster_grading' => $cluster_mode ? 'true' : 'false',
            ];
            $controller->ajaxSaveGradedComponent('hw1');
        }
        finally {
            $_POST = $original_post;
            $_SERVER = $original_server;
            // Restore the previous logger state, including an unconfigured (null) path.
            (new \ReflectionProperty(Logger::class, 'log_path'))->setValue(null, $original_log_path);
            FileUtils::recursiveRmdir($log_path);
        }

        $response = json_decode($core->getOutput()->getOutput(), true);
        $this->assertSame($expected_saved_versions, $saved_versions);
        $this->assertSame(array_slice(['student-a', 'student-b'], 0, count($expected_saved_versions)), $prepared_submitters);
        $this->assertSame($expected_saved_versions === [] ? 'fail' : 'success', $response['status']);
        $this->assertSame(
            $is_cluster_save ? ['beginTransaction', 'lockActiveVersions', $expected_saved_versions === [] ? 'rollback' : 'commit'] : [],
            $transaction_events
        );
        if ($expected_saved_versions === []) {
            $this->assertStringContainsString('cluster grading', strtolower($response['message']));
        }
    }
}
