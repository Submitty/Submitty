<?php

namespace tests\app\controllers\grading;

use app\controllers\grading\ElectronicGraderController;
use app\libraries\database\DatabaseQueries;
use app\libraries\DiffViewer;
use app\libraries\GradeableType;
use app\models\GradeableAutocheck;
use app\models\User;
use app\models\gradeable\AutoGradedGradeable;
use app\models\gradeable\AutoGradedTestcase;
use app\models\gradeable\AutoGradedVersion;
use app\models\gradeable\AutogradingTestcase;
use app\models\gradeable\Gradeable;
use app\models\gradeable\GradedGradeable;
use app\models\gradeable\TaGradedGradeable;
use tests\BaseUnitTest;

class ElectronicGraderControllerTester extends BaseUnitTest {
    private function createImportTeamsGradeable() {
        $gradeable = $this->createMockModel(Gradeable::class);
        $gradeable->method('getType')->willReturn(GradeableType::ELECTRONIC_FILE);
        $gradeable->method('isTeamAssignment')->willReturn(true);
        return $gradeable;
    }

    private function createImportTeamsUser(string $user_id): User {
        $user = $this->createMockModel(User::class);
        $user->method('getId')->willReturn($user_id);
        return $user;
    }

    private function runImportTeams(
        string $csv,
        Gradeable $gradeable,
        callable $configure_queries,
        ?callable $configure_core = null
    ): void {
        $course_path = sys_get_temp_dir() . '/submitty-import-teams-' . bin2hex(random_bytes(8));
        mkdir($course_path);
        mkdir($course_path . '/submissions');
        $upload_path = tempnam(sys_get_temp_dir(), 'teams');
        file_put_contents($upload_path, $csv);

        $core = $this->createMockCore(
            ['course_path' => $course_path],
            [],
            [],
            ['grading.electronic.import_teams']
        );
        $core->method('buildCourseUrl')->willReturn('/gradeable/hw1');
        $redirect_exception = new \RuntimeException('Import teams redirect');
        $core->expects($this->once())
            ->method('redirect')
            ->willThrowException($redirect_exception);
        $configure_queries($core->getQueries());
        if ($configure_core !== null) {
            $configure_core($core);
        }

        $controller = $this->getMockBuilder(ElectronicGraderController::class)
            ->setConstructorArgs([$core])
            ->onlyMethods(['tryGetGradeable'])
            ->getMock();
        $controller->method('tryGetGradeable')->willReturn($gradeable);

        $previous_files = $_FILES;
        $previous_line_endings = ini_get('auto_detect_line_endings');
        $_FILES['upload_team'] = ['name' => 'teams.csv', 'tmp_name' => $upload_path];
        try {
            try {
                $controller->importTeams('hw1');
            }
            catch (\RuntimeException $exception) {
                if ($exception !== $redirect_exception) {
                    throw $exception;
                }
            }
        }
        finally {
            $_FILES = $previous_files;
            if (is_string($previous_line_endings)) {
                ini_set('auto_detect_line_endings', $previous_line_endings);
            }
            if (is_dir($course_path . '/submissions/hw1')) {
                rmdir($course_path . '/submissions/hw1');
            }
            if (is_dir($course_path . '/submissions')) {
                rmdir($course_path . '/submissions');
            }
            rmdir($course_path);
        }
    }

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

    public function testImportTeamsFetchesCsvUsersInOneBatchAndPreservesTeamAssignments(): void {
        $alice = $this->createImportTeamsUser('alice');
        $bob = $this->createImportTeamsUser('bob');
        $charlie = $this->createImportTeamsUser('charlie');
        $users = ['alice' => $alice, 'bob' => $bob, 'charlie' => $charlie];
        $gradeable = $this->createImportTeamsGradeable();
        $gradeable->expects($this->exactly(2))
            ->method('createTeam')
            ->with(
                $this->logicalOr($this->identicalTo($alice), $this->identicalTo($charlie)),
                $this->anything(),
                '',
                -1,
                $this->anything()
            )
            ->willReturnCallback(function ($leader, $members, $registration_section, $rotating_section, $team_name) use ($alice, $bob, $charlie): void {
                if ($leader === $alice) {
                    $this->assertSame([$bob], $members);
                    $this->assertSame('Alpha', $team_name);
                }
                else {
                    $this->assertSame($charlie, $leader);
                    $this->assertSame([$alice], $members);
                    $this->assertNull($team_name);
                }
                $this->assertSame('', $registration_section);
                $this->assertSame(-1, $rotating_section);
            });

        $this->runImportTeams(
            "Given,Family,User,Team,Name,Registration,Rotating\n"
                . "Alice,A,alice,team1,Alpha,,\n"
                . "Bob,B,bob,team1,Alpha,,\n"
                . "Charlie,C,charlie,team2,,,\n"
                . "Alice,A,alice,team2,,,\n",
            $gradeable,
            function (DatabaseQueries $queries) use ($users): void {
                $queries->expects($this->once())
                    ->method('getUsersById')
                    ->with(['alice', 'bob', 'charlie'])
                    ->willReturn($users);
                $queries->expects($this->never())->method('getUserById');
            },
            function ($core): void {
                $core->expects($this->once())
                    ->method('addSuccessMessage')
                    ->with('All Teams are imported to the gradeable');
            }
        );
    }

    public function testImportTeamsDeduplicatesUserIdsForBatchLookup(): void {
        $user = $this->createImportTeamsUser('alice');
        $gradeable = $this->createImportTeamsGradeable();
        $gradeable->expects($this->exactly(2))
            ->method('createTeam')
            ->with($this->identicalTo($user), [], '', -1, 'Team');

        $this->runImportTeams(
            "Given,Family,User,Team,Name,Registration,Rotating\r"
                . "Alice,A,alice,team1,Team,,\r"
                . "Alice,A,alice,team2,Team,,\r",
            $gradeable,
            function (DatabaseQueries $queries) use ($user): void {
                $queries->expects($this->once())
                    ->method('getUsersById')
                    ->with(['alice'])
                    ->willReturn(['alice' => $user]);
                $queries->expects($this->never())->method('getUserById');
            }
        );
    }

    public function testImportTeamsReportsInvalidUserIdsAndDoesNotCreateTeams(): void {
        $gradeable = $this->createImportTeamsGradeable();
        $gradeable->expects($this->never())->method('createTeam');

        $this->runImportTeams(
            "Given,Family,User,Team,Name,Registration,Rotating\n"
                . "Unknown,U,missing,team1,Team,,\n"
                . "malformed,row\n",
            $gradeable,
            function (DatabaseQueries $queries): void {
                $queries->expects($this->once())
                    ->method('getUsersById')
                    ->with(['missing'])
                    ->willReturn([]);
                $queries->expects($this->never())->method('getUserById');
            },
            function ($core): void {
                $core->expects($this->once())
                    ->method('addErrorMessage')
                    ->with(
                        "ERROR on row 2, user_id doesn't exists<br>"
                            . "ERROR on row 2, csv row do not follow specified format<br>"
                    );
            }
        );
    }
}
