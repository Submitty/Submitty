<?php

namespace tests\app\controllers\student;

use app\models\gradeable\GradedGradeable;
use app\models\gradeable\Submitter;
use app\models\Team;
use app\models\User;
use tests\BaseUnitTest;
use app\controllers\student\TeamController;
use app\models\gradeable\Gradeable;
use app\libraries\FileUtils;
use app\libraries\Utils;
use ReflectionObject;

class TeamControllerTester extends BaseUnitTest {
    private $core;

    private $config = [];

    public function setUp(): void {
        $config['gradeable_id'] = "test";

        $config['semester'] = "test";
        $config['course'] = "test";

        $config['course_path'] = FileUtils::joinPaths(sys_get_temp_dir(), Utils::generateRandomString());
        $config['gradeable_path'] = FileUtils::joinPaths($config['course_path'], "submissions", $config['gradeable_id']);

        $this->config = $config;
        $this->core = $this->createMockCore($this->config);
    }
    //remove any external resources here
    public function tearDown(): void {
        $this->assertTrue(FileUtils::recursiveRmdir($this->config['course_path']));
    }

    //Test making teams
    public function testCreateTeamOnNullGradeable() {
        $controller = new TeamController($this->core);
        $response = $controller->createNewTeam(false);
        $this->assertEquals(["status" => "fail", "message" => "Invalid or missing gradeable id!"], $response);
    }

    //create a normal gradeable, we should not be able to create a team
    public function testCreateTeamOnNonTeamGradeable() {
        $this->core->getQueries()->method('getGradeableConfig')->with('test')->willReturn($this->createMockGradeable(false));
        $controller = new TeamController($this->core);
        $response = $controller->createNewTeam($this->config['gradeable_id']);
        $this->assertEquals(["status" => "fail", "message" => "Test Gradeable is not a team assignment"], $response);
    }

    public function testSetTeamName() {
        $this->createMockTeam();
        $this->core->getQueries()->expects($this->once())
            ->method('updateTeamName')
            ->with('test', 'newname');
        $controller = new TeamController($this->core);
        $_POST['team_name'] = 'newname';
        $controller->setTeamName($this->config['gradeable_id']);
    }

    public function testSetTeamNameWithSpecialCharacters() {
        $this->createMockTeam();
        $this->core->getQueries()->expects($this->never())
            ->method('updateTeamName');
        $controller = new TeamController($this->core);
        $_POST['team_name'] = 'TeamName#123&';
        $controller->setTeamName($this->config['gradeable_id']);
    }

    public function testCreateTeamSuccess() {
        $this->config['use_mock_time'] = true;
        $this->core = $this->createMockCore($this->config);

        $mock_gradeable = $this->createMockGradeable();
        $this->core->getQueries()->method('getGradeableConfig')->with('test')->willReturn($mock_gradeable);
        $this->core->getQueries()->method('createTeam')->willReturn('test');
        $controller = new TeamController($this->core);

        $this->core->getQueries()->method('createTeam')->willReturn("test");

        //build folders for new team
        $this->assertTrue(FileUtils::createDir($this->config['gradeable_path'], true));
        $tmp = FileUtils::joinPaths($this->config['gradeable_path'], "test");
        $this->assertTrue(FileUtils::createDir($tmp, true));

        $response = $controller->createNewTeam($this->config['gradeable_id']);
        $this->assertEquals(["status" => "success", "data" => null], $response);

        $settings_file = FileUtils::joinPaths($this->config['gradeable_path'], "test", "user_assignment_settings.json");
        $this->assertTrue(file_exists($settings_file));

        $current_time = $this->core->getDateTimeNow()->format("Y-m-d H:i:sO") . " " . $this->core->getConfig()->getTimezone()->getName();

        $team_history = FileUtils::encodeJson(["team_history" => [["action" => "create", "time" => $current_time, "user" => "testUser"]]]);

        $this->assertJsonStringEqualsJsonFile($settings_file, $team_history);
    }

    private function createMockGradeable($is_team = true) {
        $gradeable = $this->createMockModel(Gradeable::class);
        $gradeable->method('getId')->willReturn("test");
        $gradeable->method('getTitle')->willReturn("Test Gradeable");
        if ($is_team) {
            $gradeable->method('isTeamAssignment')->willReturn(true);
        }

        return $gradeable;
    }

    private function createMockTeam() {
        $gradeable = $this->createMockGradeable();
        $this->core->getQueries()->method('getGradeableConfig')->with('test')->willReturn($gradeable);
        $details = [
            'team_id' => 'test',
            'registration_section' => 0,
            'rotating_section' => -1,
            'users' => [
                [
                    'state' => 1,
                    'user_id' => 'test',
                    'user_givenname' => 'User',
                    'user_familyname' => 'One',
                    'user_pronouns' => '',
                    'display_pronouns' => false,
                    'user_email' => 'user1@example.com',
                    'user_email_secondary' => null,
                    'user_email_secondary_notify' => false
                ]
            ],
            'team_name' => null
        ];
        $team = new Team($this->core, $details);
        $submitter = $this->createMockModel(Submitter::class);
        $submitter->method('getTeam')->willReturn($team);
        $graded_gradeable = $this->createMockModel(GradedGradeable::class);
        $graded_gradeable->method('getSubmitter')->willReturn($submitter);
        $this->core->getQueries()->method('getGradedGradeable')
            ->with($gradeable, $this->core->getUser()->getId(), $this->core->getUser()->getId())
            ->willReturn($graded_gradeable);
    }

    /** @dataProvider provideTestCleanInviteId */
    public function testCleanInviteId(string $raw, string $expectation) {
        $controller = new ReflectionObject(new TeamController($this->core));
        $clean_invite_id_method = $controller->getMethod('cleanInviteId');
        $clean_invite_id_method->setAccessible(true);

        $clean_invite_id = $clean_invite_id_method->invoke(null, $raw);
        $this->assertEquals($clean_invite_id, $expectation);
    }

    public static function provideTestCleanInviteId(): array {
        return [
            'assert removes whitespace' => ['      rcsid    ', 'rcsid'],
            'assert converts all chars to lowercase' => ['      RcSiD    ', 'rcsid'],
            'assert keeps numbers' => ['rcsid1', 'rcsid1'],
        ];
    }

    private function createTestUser(
        string $id,
        ?string $registration_section = '1',
        int $rotating_section = 1,
        string $registration_subsection = '',
        int $group = User::GROUP_STUDENT
    ): User {
        return new User($this->core, [
            'user_id' => $id,
            'user_givenname' => 'Test',
            'user_familyname' => $id,
            'user_pronouns' => '',
            'display_pronouns' => false,
            'user_email' => "{$id}@example.com",
            'user_email_secondary' => '',
            'user_email_secondary_notify' => false,
            'registration_section' => $registration_section,
            'rotating_section' => $rotating_section,
            'registration_subsection' => $registration_subsection,
            'user_group' => $group,
        ]);
    }

    private function createTestTeam(string $team_id, array $users): Team {
        $team_users = [];
        foreach ($users as $user) {
            $team_users[] = [
                'state' => 1,
                'user_id' => $user->getId(),
                'user_givenname' => $user->getLegalGivenName(),
                'user_familyname' => $user->getLegalFamilyName(),
                'user_pronouns' => '',
                'display_pronouns' => false,
                'user_email' => $user->getEmail(),
                'user_email_secondary' => null,
                'user_email_secondary_notify' => false,
                'user_group' => $user->getGroup(),
            ];
        }
        return new Team($this->core, [
            'team_id' => $team_id,
            'registration_section' => '1',
            'rotating_section' => 1,
            'team_name' => null,
            'users' => $team_users,
        ]);
    }

    public function testCreateSingleStudentTeams(): void {
        $users = [
            $this->createTestUser('unregistered', null),
            $this->createTestUser('already_teamed', '1'),
            $this->createTestUser('student1', '1', 2),
            $this->createTestUser('student2', '2', 3),
        ];

        $this->core->getQueries()->expects($this->once())
            ->method('getAllUsers')
            ->willReturn($users);
        $this->core->getQueries()->expects($this->once())
            ->method('getUsersOnTeamsByGradeableId')
            ->with('test')
            ->willReturn(['already_teamed']);
        $this->core->getQueries()->expects($this->once())
            ->method('createTeams')
            ->with('test', [
                [
                    'leader_id' => 'student1',
                    'registration_section' => '1',
                    'rotating_section' => 2,
                    'team_name' => null,
                    'member_ids' => ['student1'],
                ],
                [
                    'leader_id' => 'student2',
                    'registration_section' => '2',
                    'rotating_section' => 3,
                    'team_name' => null,
                    'member_ids' => ['student2'],
                ],
            ])
            ->willReturn(['00000_student1', '00001_student2']);

        $controller = new TeamController($this->core);
        $response = $controller->createSingleStudentTeams('test');
        $this->assertEquals([
            'status' => 'success',
            'data' => 'Successfully created 2 single-student teams.',
        ], $response);
    }

    public function testCreateSingleStudentTeamsNoneNeeded(): void {
        $users = [
            $this->createTestUser('unregistered', null),
            $this->createTestUser('already_teamed', '1'),
        ];

        $this->core->getQueries()->method('getAllUsers')->willReturn($users);
        $this->core->getQueries()->method('getUsersOnTeamsByGradeableId')->with('test')->willReturn(['already_teamed']);
        $this->core->getQueries()->expects($this->never())->method('createTeams');

        $controller = new TeamController($this->core);
        $response = $controller->createSingleStudentTeams('test');
        $this->assertEquals([
            'status' => 'fail',
            'message' => 'No new teams created. All registered students are already on teams.',
        ], $response);
    }

    public function testCreateTeamsFromSubsections(): void {
        $users = [
            $this->createTestUser('unregistered', null, 1, 'subA'),
            $this->createTestUser('no_sub', '1', 1, ''),
            $this->createTestUser('already_teamed', '1', 1, 'subA'),
            $this->createTestUser('student1', '1', 2, 'subA'),
            $this->createTestUser('student2', '1', 3, 'subA'),
            $this->createTestUser('student3', '2', 4, 'subB'),
        ];

        $this->core->getQueries()->expects($this->once())
            ->method('getAllUsers')
            ->willReturn($users);
        $this->core->getQueries()->expects($this->once())
            ->method('getUsersOnTeamsByGradeableId')
            ->with('test')
            ->willReturn(['already_teamed']);
        $this->core->getQueries()->expects($this->once())
            ->method('createTeams')
            ->with('test', [
                [
                    'leader_id' => 'student1',
                    'registration_section' => '1',
                    'rotating_section' => 2,
                    'team_name' => 'subA',
                    'member_ids' => ['student1', 'student2'],
                    'member_sections' => [
                        'student1' => ['registration_section' => '1', 'rotating_section' => 2],
                        'student2' => ['registration_section' => '1', 'rotating_section' => 3],
                    ],
                ],
                [
                    'leader_id' => 'student3',
                    'registration_section' => '2',
                    'rotating_section' => 4,
                    'team_name' => 'subB',
                    'member_ids' => ['student3'],
                    'member_sections' => [
                        'student3' => ['registration_section' => '2', 'rotating_section' => 4],
                    ],
                ],
            ])
            ->willReturn(['00000_student1', '00001_student3']);

        $controller = new TeamController($this->core);
        $response = $controller->createTeamsFromSubsections('test');
        $this->assertEquals([
            'status' => 'success',
            'data' => 'Successfully created 2 teams from registration subsections.',
        ], $response);
    }

    public function testCreateTeamsFromSubsectionsNoneNeeded(): void {
        $users = [
            $this->createTestUser('no_sub', '1', 1, ''),
            $this->createTestUser('already_teamed', '1', 1, 'subA'),
        ];

        $this->core->getQueries()->method('getAllUsers')->willReturn($users);
        $this->core->getQueries()->method('getUsersOnTeamsByGradeableId')->with('test')->willReturn(['already_teamed']);
        $this->core->getQueries()->expects($this->never())->method('createTeams');

        $controller = new TeamController($this->core);
        $response = $controller->createTeamsFromSubsections('test');
        $this->assertEquals([
            'status' => 'fail',
            'message' => "No new teams created. All students are already on teams or aren't assigned subsections.",
        ], $response);
    }

    public function testDeleteTeams(): void {
        $teams = [
            $this->createTestTeam('00000_empty', []),
            $this->createTestTeam('00001_instructor', [$this->createTestUser('inst', '1', 1, '', User::GROUP_INSTRUCTOR)]),
            $this->createTestTeam('00002_submitted', [$this->createTestUser('s1')]),
            $this->createTestTeam('00003_delete1', [$this->createTestUser('s2')]),
            $this->createTestTeam('00004_delete2', [$this->createTestUser('s3'), $this->createTestUser('s4')]),
        ];

        $this->core->getQueries()->expects($this->once())
            ->method('getTeamsByGradeableId')
            ->with('test')
            ->willReturn($teams);
        $this->core->getQueries()->expects($this->once())
            ->method('getTeamIdsWithSubmissions')
            ->with('test')
            ->willReturn(['00002_submitted']);
        $this->core->getQueries()->expects($this->once())
            ->method('deleteTeams')
            ->with('test', ['00003_delete1', '00004_delete2'])
            ->willReturn(['deleted' => ['00003_delete1', '00004_delete2'], 'blocked' => []]);

        $controller = new TeamController($this->core);
        $response = $controller->deleteTeams('test');
        $this->assertEquals([
            'status' => 'success',
            'data' => 'Successfully deleted 2 teams. Skipped 1 teams with submissions. Skipped 1 teams with instructor-level users.',
        ], $response);
    }

    public function testDeleteTeamsWithBlockedReferences(): void {
        $teams = [
            $this->createTestTeam('00001_clean', [$this->createTestUser('s1')]),
            $this->createTestTeam('00002_accessed', [$this->createTestUser('s2')]),
        ];

        $this->core->getQueries()->method('getTeamsByGradeableId')->with('test')->willReturn($teams);
        $this->core->getQueries()->method('getTeamIdsWithSubmissions')->with('test')->willReturn([]);
        $this->core->getQueries()->expects($this->once())
            ->method('deleteTeams')
            ->with('test', ['00001_clean', '00002_accessed'])
            ->willReturn(['deleted' => ['00001_clean'], 'blocked' => ['00002_accessed']]);

        $controller = new TeamController($this->core);
        $response = $controller->deleteTeams('test');
        $this->assertEquals([
            'status' => 'success',
            'data' => 'Successfully deleted 1 teams. Skipped 0 teams with submissions. Skipped 0 teams with instructor-level users. Skipped 1 teams with existing records: 00002_accessed.',
        ], $response);
    }

    public function testDeleteTeamsAllowsPendingInstructorInvite(): void {
        $student = $this->createTestUser('s1');
        $instructor = $this->createTestUser('inst', '1', 1, '', User::GROUP_INSTRUCTOR);
        $team = new Team($this->core, [
            'team_id' => '00001_invited_inst',
            'registration_section' => '1',
            'rotating_section' => 1,
            'team_name' => null,
            'users' => [
                [
                    'state' => 1,
                    'user_id' => $student->getId(),
                    'user_givenname' => $student->getLegalGivenName(),
                    'user_familyname' => $student->getLegalFamilyName(),
                    'user_pronouns' => '',
                    'display_pronouns' => false,
                    'user_email' => $student->getEmail(),
                    'user_email_secondary' => null,
                    'user_email_secondary_notify' => false,
                    'user_group' => $student->getGroup(),
                ],
                [
                    'state' => 0,
                    'user_id' => $instructor->getId(),
                    'user_givenname' => $instructor->getLegalGivenName(),
                    'user_familyname' => $instructor->getLegalFamilyName(),
                    'user_pronouns' => '',
                    'display_pronouns' => false,
                    'user_email' => $instructor->getEmail(),
                    'user_email_secondary' => null,
                    'user_email_secondary_notify' => false,
                    'user_group' => $instructor->getGroup(),
                ],
            ],
        ]);

        $this->core->getQueries()->method('getTeamsByGradeableId')->with('test')->willReturn([$team]);
        $this->core->getQueries()->method('getTeamIdsWithSubmissions')->with('test')->willReturn([]);
        $this->core->getQueries()->expects($this->once())
            ->method('deleteTeams')
            ->with('test', ['00001_invited_inst'])
            ->willReturn(['deleted' => ['00001_invited_inst'], 'blocked' => []]);

        $controller = new TeamController($this->core);
        $response = $controller->deleteTeams('test');
        $this->assertEquals([
            'status' => 'success',
            'data' => 'Successfully deleted 1 teams. Skipped 0 teams with submissions. Skipped 0 teams with instructor-level users.',
        ], $response);
    }

    public function testDeleteTeamsNoTeams(): void {
        $this->core->getQueries()->expects($this->once())
            ->method('getTeamsByGradeableId')
            ->with('test')
            ->willReturn([]);
        $this->core->getQueries()->expects($this->never())->method('deleteTeams');

        $controller = new TeamController($this->core);
        $response = $controller->deleteTeams('test');
        $this->assertEquals([
            'status' => 'fail',
            'message' => 'No teams exist to delete.',
        ], $response);
    }

    public function testDeleteTeamsHandlesException(): void {
        $teams = [
            $this->createTestTeam('00001_delete', [$this->createTestUser('s1')]),
        ];

        $this->core->getQueries()->method('getTeamsByGradeableId')->with('test')->willReturn($teams);
        $this->core->getQueries()->method('getTeamIdsWithSubmissions')->with('test')->willReturn([]);
        $this->core->getQueries()->method('deleteTeams')
            ->willThrowException(new \Exception('An error occurred while attempting to delete teams.'));

        $controller = new TeamController($this->core);
        $response = $controller->deleteTeams('test');
        $this->assertEquals([
            'status' => 'fail',
            'message' => 'An error occurred while attempting to delete teams.',
        ], $response);
    }
}
