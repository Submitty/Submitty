<?php

declare(strict_types=1);

namespace tests\app\libraries\database;

use app\libraries\Core;
use app\libraries\database\DatabaseQueries;
use app\libraries\database\SqliteDatabase;
use app\models\Config;
use tests\BaseUnitTest;

class DatabaseQueriesPeerProgressTester extends BaseUnitTest {
    private SqliteDatabase $db;
    private DatabaseQueries $queries;

    protected function setUp(): void {
        $this->db = new SqliteDatabase(['memory' => true]);
        $this->db->connect();

        $this->db->query('CREATE TABLE users (user_id TEXT, registration_type TEXT)');
        $this->db->query('CREATE TABLE peer_assign (g_id TEXT, grader_id TEXT, user_id TEXT)');
        $this->db->query('CREATE TABLE teams (team_id TEXT, user_id TEXT, state INTEGER)');
        $this->db->query('CREATE TABLE gradeable_data (gd_id INTEGER, g_id TEXT, gd_user_id TEXT, gd_team_id TEXT)');
        $this->db->query('CREATE TABLE gradeable_component (gc_id INTEGER, g_id TEXT, gc_is_peer INTEGER)');
        $this->db->query('CREATE TABLE gradeable_component_data (gd_id INTEGER, gc_id INTEGER, gcd_grader_id TEXT)');

        $config = $this->createMockModel(Config::class);
        $config->method('isCourseLoaded')->willReturn(true);

        $core = $this->createMock(Core::class);
        $core->method('getConfig')->willReturn($config);
        $core->method('getSubmittyDB')->willReturn($this->db);
        $core->method('getCourseDB')->willReturn($this->db);

        $this->queries = new DatabaseQueries($core);
    }

    public function testIndividualPeerGradingCompletedReturnsOne(): void {
        $this->db->query("INSERT INTO users VALUES ('student1', 'graded')");
        $this->db->query("INSERT INTO peer_assign VALUES ('hw1', 'grader1', 'student1')");
        $this->db->query("INSERT INTO gradeable_component VALUES (1, 'hw1', 1)");
        $this->db->query("INSERT INTO gradeable_component VALUES (2, 'hw1', 1)");
        $this->db->query("INSERT INTO gradeable_data VALUES (10, 'hw1', 'student1', NULL)");
        $this->db->query("INSERT INTO gradeable_component_data VALUES (10, 1, 'grader1')");
        $this->db->query("INSERT INTO gradeable_component_data VALUES (10, 2, 'grader1')");

        $this->assertSame(1.0, $this->queries->getAssignedPeerGradingProgress('hw1', 'grader1'));
    }

    public function testTeamPeerGradingCompletedReturnsOne(): void {
        $this->db->query("INSERT INTO users VALUES ('student1', 'graded')");
        $this->db->query("INSERT INTO peer_assign VALUES ('team_hw', 'grader1', 'student1')");
        $this->db->query("INSERT INTO teams VALUES ('team1', 'student1', 1)");
        $this->db->query("INSERT INTO gradeable_component VALUES (1, 'team_hw', 1)");
        $this->db->query("INSERT INTO gradeable_component VALUES (2, 'team_hw', 1)");
        $this->db->query("INSERT INTO gradeable_data VALUES (20, 'team_hw', NULL, 'team1')");
        $this->db->query("INSERT INTO gradeable_component_data VALUES (20, 1, 'grader1')");
        $this->db->query("INSERT INTO gradeable_component_data VALUES (20, 2, 'grader1')");

        $this->assertSame(1.0, $this->queries->getAssignedPeerGradingProgress('team_hw', 'grader1'));
    }

    public function testTeamPeerGradingRequiresAllComponentsBySameGrader(): void {
        $this->db->query("INSERT INTO users VALUES ('student1', 'graded')");
        $this->db->query("INSERT INTO peer_assign VALUES ('team_hw', 'grader1', 'student1')");
        $this->db->query("INSERT INTO teams VALUES ('team1', 'student1', 1)");
        $this->db->query("INSERT INTO gradeable_component VALUES (1, 'team_hw', 1)");
        $this->db->query("INSERT INTO gradeable_component VALUES (2, 'team_hw', 1)");
        $this->db->query("INSERT INTO gradeable_data VALUES (20, 'team_hw', NULL, 'team1')");
        $this->db->query("INSERT INTO gradeable_component_data VALUES (20, 1, 'grader1')");
        $this->db->query("INSERT INTO gradeable_component_data VALUES (20, 2, 'grader2')");

        $this->assertSame(0.0, $this->queries->getAssignedPeerGradingProgress('team_hw', 'grader1'));
    }

    public function testInvitedTeamMemberNotCountedAsCompleted(): void {
        $this->db->query("INSERT INTO users VALUES ('student1', 'graded')");
        $this->db->query("INSERT INTO peer_assign VALUES ('team_hw', 'grader1', 'student1')");
        $this->db->query("INSERT INTO teams VALUES ('team1', 'student1', 0)");
        $this->db->query("INSERT INTO gradeable_component VALUES (1, 'team_hw', 1)");
        $this->db->query("INSERT INTO gradeable_data VALUES (20, 'team_hw', NULL, 'team1')");
        $this->db->query("INSERT INTO gradeable_component_data VALUES (20, 1, 'grader1')");

        $this->assertSame(0.0, $this->queries->getAssignedPeerGradingProgress('team_hw', 'grader1'));
    }
}
