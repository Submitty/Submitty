<?php

namespace tests\app\libraries\database;

use app\libraries\Core;
use app\libraries\database\DatabaseQueries;
use app\libraries\database\SqliteDatabase;
use app\models\Config;
use app\models\User;
use app\models\gradeable\Component;
use app\models\gradeable\Gradeable;
use app\models\gradeable\Mark;
use tests\BaseUnitTest;

class DatabaseQueriesMarkStatsTester extends BaseUnitTest {
    private SqliteDatabase $db;
    private DatabaseQueries $queries;

    protected function setUp(): void {
        parent::setUp();
        $this->db = new SqliteDatabase(['memory' => true]);
        $this->db->connect();
        $this->createSchema();
        $this->seedData();

        $config = $this->createMockModel(Config::class);
        $config->method('isCourseLoaded')->willReturn(true);

        $core = $this->createMock(Core::class);
        $core->method('getConfig')->willReturn($config);
        $core->method('getSubmittyDB')->willReturn($this->db);
        $core->method('getCourseDB')->willReturn($this->db);

        $this->queries = new DatabaseQueries($core);
    }

    protected function tearDown(): void {
        $this->db->disconnect();
        parent::tearDown();
    }

    private function createSchema(): void {
        $statements = [
            'CREATE TABLE users (user_id TEXT PRIMARY KEY, registration_section TEXT, rotating_section INTEGER, registration_type TEXT DEFAULT \'graded\')',
            'CREATE TABLE gradeable_teams (team_id TEXT PRIMARY KEY, g_id TEXT NOT NULL, anon_id TEXT, registration_section TEXT, rotating_section INTEGER)',
            'CREATE TABLE teams (team_id TEXT NOT NULL, user_id TEXT NOT NULL, state INTEGER NOT NULL)',
            'CREATE TABLE peer_assign (grader_id TEXT NOT NULL, user_id TEXT NOT NULL, g_id TEXT NOT NULL)',
            'CREATE TABLE gradeable_anon (user_id TEXT NOT NULL, g_id TEXT NOT NULL, anon_id TEXT NOT NULL)',
            'CREATE TABLE grading_registration (sections_registration_id TEXT NOT NULL, user_id TEXT NOT NULL)',
            'CREATE TABLE grading_rotating (sections_rotating_id INTEGER NOT NULL, user_id TEXT NOT NULL, g_id TEXT NOT NULL)',
            'CREATE TABLE gradeable_data (gd_id INTEGER PRIMARY KEY, g_id TEXT NOT NULL, gd_user_id TEXT, gd_team_id TEXT)',
            'CREATE TABLE gradeable_component_data (gc_id INTEGER NOT NULL, gd_id INTEGER NOT NULL, gcd_grader_id TEXT NOT NULL)',
            'CREATE TABLE gradeable_component_mark_data (gc_id INTEGER NOT NULL, gd_id INTEGER NOT NULL, gcd_grader_id TEXT NOT NULL, gcm_id INTEGER NOT NULL)',
        ];
        foreach ($statements as $sql) {
            $this->db->query($sql);
        }
    }

    private function seedData(): void {
        // Students across registration sections 1 and 2, rotating sections 1 and 2
        $this->db->query("INSERT INTO users VALUES ('s1', '1', 1, 'graded'), ('s2', '1', 2, 'graded'), ('s3', '2', 1, 'graded'), ('s4', '2', 2, 'withdrawn'), ('s5', '1', 1, 'graded'), ('s6', '1', 1, 'graded')");
        $this->db->query("INSERT INTO peer_assign VALUES ('ta1', 's1', 'exam1'), ('ta1', 's3', 'exam1'), ('ta1', 's4', 'exam1'), ('ta1', 's2', 'other_exam')");
        $this->db->query("INSERT INTO gradeable_anon VALUES ('s1', 'exam1', 'anon_1'), ('s1', 'other_exam', 'other_anon_1'), ('s2', 'exam1', 'anon_2'), ('s3', 'exam1', 'anon_3'), ('s4', 'exam1', 'anon_4'), ('s5', 'exam1', 'anon_5')");
        $this->db->query("INSERT INTO grading_registration VALUES ('1', 'ta1')");
        $this->db->query("INSERT INTO grading_rotating VALUES (1, 'ta1', 'exam1'), (2, 'ta1', 'other_exam')");

        // Submissions for exam1 (gd_id 1..5) and other_exam (gd_id 6)
        $this->db->query("INSERT INTO gradeable_data VALUES (1, 'exam1', 's1', NULL), (2, 'exam1', 's2', NULL), (3, 'exam1', 's3', NULL), (4, 'exam1', 's4', NULL), (5, 'exam1', 's5', NULL), (6, 'other_exam', 's1', NULL)");

        // Graded component gc_id=10 for s1..s5 (s6 is ungraded on gc_id=10, s1 also graded on gc_id=20)
        $this->db->query("INSERT INTO gradeable_component_data VALUES (10, 1, 'ta1'), (10, 2, 'ta2'), (10, 3, 'ta1'), (10, 4, 'ta2'), (10, 5, 'ta1'), (20, 1, 'ta1')");

        // Marks on gc_id=10:
        // s1 (ta1): received mark 100 AND mark 101 (multiple marks including target mark 100)
        // s2 (ta2): received mark 100
        // s3 (ta1): received mark 101 AND mark 102 (multiple marks, NOT mark 100)
        // s4 (ta2): received NO marks (e.g., custom mark or score only)
        // s5 (ta1): received mark 102 (NOT mark 100)
        // s6: ungraded on gc_id=10 -> must NOT appear in either list
        $this->db->query("INSERT INTO gradeable_component_mark_data VALUES (10, 1, 'ta1', 100), (10, 1, 'ta1', 101), (10, 2, 'ta2', 100), (10, 3, 'ta1', 101), (10, 3, 'ta1', 102), (10, 5, 'ta1', 102)");

        // Team assignment data for team_exam
        $this->db->query("INSERT INTO gradeable_teams VALUES ('teamA', 'team_exam', 'ta_anon', '1', 1), ('teamB', 'team_exam', 'tb_anon', '2', 2)");
        // s1 is an accepted member of teamA (state=1) and only has an unaccepted invite to teamB (state=0)
        $this->db->query("INSERT INTO teams VALUES ('teamA', 's1', 1), ('teamB', 's2', 1), ('teamB', 's1', 0)");
        $this->db->query("INSERT INTO peer_assign VALUES ('ta1', 's1', 'team_exam')");
        $this->db->query("INSERT INTO gradeable_data VALUES (101, 'team_exam', NULL, 'teamA'), (102, 'team_exam', NULL, 'teamB')");
        $this->db->query("INSERT INTO gradeable_component_data VALUES (30, 101, 'ta1'), (30, 102, 'ta2')");
        $this->db->query("INSERT INTO gradeable_component_mark_data VALUES (30, 101, 'ta1', 300), (30, 102, 'ta2', 301)");
    }

    private function createTarget(string $g_id, int $gc_id, int $gcm_id, bool $is_team = false, bool $by_reg = true): array {
        $gradeable = $this->createMockModel(Gradeable::class);
        $gradeable->method('getId')->willReturn($g_id);
        $gradeable->method('isTeamAssignment')->willReturn($is_team);
        $gradeable->method('isGradeByRegistration')->willReturn($by_reg);

        $component = $this->createMockModel(Component::class);
        $component->method('getId')->willReturn($gc_id);
        $component->method('getGradeable')->willReturn($gradeable);

        $mark = $this->createMockModel(Mark::class);
        $mark->method('getId')->willReturn($gcm_id);
        $mark->method('getComponent')->willReturn($component);

        $grader = $this->createMockModel(User::class);
        $grader->method('getId')->willReturn('ta1');

        return [$mark, $grader, $gradeable];
    }

    public function testFullAccessCategorizesMultipleMarksAndNoMarksWithoutDuplicates(): void {
        [$mark_a, $grader, $gradeable] = $this->createTarget('exam1', 10, 100);
        $rows_a = $this->queries->getGradedComponentSubmitters($mark_a, $grader, $gradeable, 'unblind', true);

        // s1 has A (100) + B (101), s2 has only A, s3 has B + C, s4 has no marks, s5 has only C
        $this->assertEquals([
            ['submitter_id' => 's1', 'gcd_grader_id' => 'ta1', 'has_mark' => 1],
            ['submitter_id' => 's2', 'gcd_grader_id' => 'ta2', 'has_mark' => 1],
            ['submitter_id' => 's3', 'gcd_grader_id' => 'ta1', 'has_mark' => 0],
            ['submitter_id' => 's4', 'gcd_grader_id' => 'ta2', 'has_mark' => 0],
            ['submitter_id' => 's5', 'gcd_grader_id' => 'ta1', 'has_mark' => 0],
        ], $rows_a);

        // Inspecting Mark B (101): s1 (A + B) and s3 (B + C) must both have has_mark = 1;
        // s2 (only A), s4 (no marks), and s5 (only C) must have has_mark = 0.
        [$mark_b] = $this->createTarget('exam1', 10, 101);
        $rows_b = $this->queries->getGradedComponentSubmitters($mark_b, $grader, $gradeable, 'unblind', true);

        $this->assertEquals([
            ['submitter_id' => 's1', 'gcd_grader_id' => 'ta1', 'has_mark' => 1],
            ['submitter_id' => 's2', 'gcd_grader_id' => 'ta2', 'has_mark' => 0],
            ['submitter_id' => 's3', 'gcd_grader_id' => 'ta1', 'has_mark' => 1],
            ['submitter_id' => 's4', 'gcd_grader_id' => 'ta2', 'has_mark' => 0],
            ['submitter_id' => 's5', 'gcd_grader_id' => 'ta1', 'has_mark' => 0],
        ], $rows_b);
    }

    public function testSubmitterGradedByMultipleGradersCarriesPerGraderHasMark(): void {
        $this->db->query("INSERT INTO users VALUES ('s7', '1', 1, 'graded')");
        $this->db->query("INSERT INTO gradeable_anon VALUES ('s7', 'exam1', 'anon_7')");
        $this->db->query("INSERT INTO gradeable_data VALUES (7, 'exam1', 's7', NULL)");
        $this->db->query("INSERT INTO gradeable_component_data VALUES (10, 7, 'ta1'), (10, 7, 'ta2')");
        $this->db->query("INSERT INTO gradeable_component_mark_data VALUES (10, 7, 'ta1', 100)");

        [$mark_a, $grader, $gradeable] = $this->createTarget('exam1', 10, 100);
        $rows = $this->queries->getGradedComponentSubmitters($mark_a, $grader, $gradeable, 'unblind', true);
        $s7_rows = array_values(array_filter(
            $rows,
            static fn(array $row): bool => $row['submitter_id'] === 's7'
        ));
        usort(
            $s7_rows,
            static fn(array $a, array $b): int => strcmp($a['gcd_grader_id'], $b['gcd_grader_id'])
        );

        $this->assertEquals([
            ['submitter_id' => 's7', 'gcd_grader_id' => 'ta1', 'has_mark' => 1],
            ['submitter_id' => 's7', 'gcd_grader_id' => 'ta2', 'has_mark' => 0],
        ], $s7_rows);
    }

    public function testRegistrationSectionFilteringAndBlindAnonIds(): void {
        [$mark, $grader, $gradeable] = $this->createTarget('exam1', 10, 100, false, true);
        $rows = $this->queries->getGradedComponentSubmitters($mark, $grader, $gradeable, 'single', false);

        // Only registration section 1 (s1, s2, s5), mapped to anon_ids
        $this->assertEquals([
            ['submitter_id' => 'anon_1', 'gcd_grader_id' => 'ta1', 'has_mark' => 1],
            ['submitter_id' => 'anon_2', 'gcd_grader_id' => 'ta2', 'has_mark' => 1],
            ['submitter_id' => 'anon_5', 'gcd_grader_id' => 'ta1', 'has_mark' => 0],
        ], $rows);
    }

    public function testRotatingSectionFilteringRespectsGradeableId(): void {
        [$mark, $grader, $gradeable] = $this->createTarget('exam1', 10, 100, false, false);
        $rows = $this->queries->getGradedComponentSubmitters($mark, $grader, $gradeable, 'unblind', false);

        // ta1 only has rotating section 1 in exam1 (section 2 is in other_exam)
        $this->assertEquals([
            ['submitter_id' => 's1', 'gcd_grader_id' => 'ta1', 'has_mark' => 1],
            ['submitter_id' => 's3', 'gcd_grader_id' => 'ta1', 'has_mark' => 0],
            ['submitter_id' => 's5', 'gcd_grader_id' => 'ta1', 'has_mark' => 0],
        ], $rows);
    }

    public function testTeamAssignmentFullAndSectionAccess(): void {
        [$mark, $grader, $gradeable] = $this->createTarget('team_exam', 30, 300, true, true);

        $full_rows = $this->queries->getGradedComponentSubmitters($mark, $grader, $gradeable, 'unblind', true);
        $this->assertEquals([
            ['submitter_id' => 'teamA', 'gcd_grader_id' => 'ta1', 'has_mark' => 1],
            ['submitter_id' => 'teamB', 'gcd_grader_id' => 'ta2', 'has_mark' => 0],
        ], $full_rows);

        $section_rows = $this->queries->getGradedComponentSubmitters($mark, $grader, $gradeable, 'unblind', false);
        $this->assertEquals([
            ['submitter_id' => 'teamA', 'gcd_grader_id' => 'ta1', 'has_mark' => 1],
        ], $section_rows);
    }

    public function testTeamAssignmentBlindModeReturnsTeamAnonIds(): void {
        [$mark, $grader, $gradeable] = $this->createTarget('team_exam', 30, 300, true, true);

        $blind_full_rows = $this->queries->getGradedComponentSubmitters($mark, $grader, $gradeable, 'single', true);
        $this->assertEquals([
            ['submitter_id' => 'ta_anon', 'gcd_grader_id' => 'ta1', 'has_mark' => 1],
            ['submitter_id' => 'tb_anon', 'gcd_grader_id' => 'ta2', 'has_mark' => 0],
        ], $blind_full_rows);

        $blind_section_rows = $this->queries->getGradedComponentSubmitters($mark, $grader, $gradeable, 'single', false);
        $this->assertEquals([
            ['submitter_id' => 'ta_anon', 'gcd_grader_id' => 'ta1', 'has_mark' => 1],
        ], $blind_section_rows);

        $all_team_anon_ids = $this->queries->getAllSubmittersWhoGotMark($mark, 'single');
        $this->assertSame(['ta_anon'], $all_team_anon_ids);
    }

    public function testGetAllSubmittersWhoGotMarkSingleBlindRespectsGradeableId(): void {
        [$mark] = $this->createTarget('exam1', 10, 100);
        $anon_ids = $this->queries->getAllSubmittersWhoGotMark($mark, 'single');

        sort($anon_ids);
        $this->assertSame(['anon_1', 'anon_2'], $anon_ids);
    }

    public function testPeerOnlyFilteringScopesToAssignedActiveUsersAndTeams(): void {
        [$mark, $grader, $gradeable] = $this->createTarget('exam1', 10, 100, false, true);
        // ta1 is peer-assigned s1 (active), s3 (active, different section), and s4 (withdrawn) for exam1
        // s2 is only peer-assigned for other_exam, s5 is unassigned
        $rows = $this->queries->getGradedComponentSubmitters($mark, $grader, $gradeable, 'unblind', true, true);
        $this->assertEquals([
            ['submitter_id' => 's1', 'gcd_grader_id' => 'ta1', 'has_mark' => 1],
            ['submitter_id' => 's3', 'gcd_grader_id' => 'ta1', 'has_mark' => 0],
        ], $rows);

        [$blind_rows_mark, $blind_grader, $blind_gradeable] = $this->createTarget('exam1', 10, 100, false, true);
        $blind_rows = $this->queries->getGradedComponentSubmitters($blind_rows_mark, $blind_grader, $blind_gradeable, 'single', false, true);
        $this->assertEquals([
            ['submitter_id' => 'anon_1', 'gcd_grader_id' => 'ta1', 'has_mark' => 1],
            ['submitter_id' => 'anon_3', 'gcd_grader_id' => 'ta1', 'has_mark' => 0],
        ], $blind_rows);

        // ta1 is peer-assigned s1: accepted in teamA (included), unaccepted invite in teamB (excluded)
        [$team_mark, $team_grader, $team_gradeable] = $this->createTarget('team_exam', 30, 300, true, true);
        $team_rows = $this->queries->getGradedComponentSubmitters($team_mark, $team_grader, $team_gradeable, 'unblind', true, true);
        $this->assertEquals([
            ['submitter_id' => 'teamA', 'gcd_grader_id' => 'ta1', 'has_mark' => 1],
        ], $team_rows);

        $limited_team_rows = $this->queries->getGradedComponentSubmitters($team_mark, $team_grader, $team_gradeable, 'unblind', false, true);
        $this->assertEquals([
            ['submitter_id' => 'teamA', 'gcd_grader_id' => 'ta1', 'has_mark' => 1],
        ], $limited_team_rows);
    }
}
