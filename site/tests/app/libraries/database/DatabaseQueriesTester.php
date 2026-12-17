<?php

namespace tests\app\libraries\database;

use app\libraries\Core;
use app\libraries\database\AbstractDatabase;
use app\libraries\database\DatabaseQueries;
use app\models\Config;
use app\models\Team;
use app\models\gradeable\Gradeable;
use app\models\gradeable\GradedGradeable;
use app\models\gradeable\Submitter;
use tests\BaseUnitTest;

class DatabaseQueriesTester extends BaseUnitTest {
    public function testLatestValidTeamVersionUsesEachMembersLateDayBalance() {
        $config = $this->createMockModel(Config::class);
        $config->method('isCourseLoaded')->willReturn(true);

        $core = $this->createMock(Core::class);
        $core->method('getConfig')->willReturn($config);
        $core->method('getSubmittyDB')->willReturn($this->createMock(AbstractDatabase::class));

        $course_db = $this->createMock(AbstractDatabase::class);
        $core->method('getCourseDB')->willReturn($course_db);

        $query = '';
        $parameters = [];
        $course_db->expects($this->once())
            ->method('query')
            ->willReturnCallback(function ($sql, $params) use (&$query, &$parameters) {
                $query = $sql;
                $parameters = $params;
            });
        $course_db->method('rows')->willReturn([
            ['g_version' => 2, 'user_id' => 'alice'],
            ['g_version' => 2, 'user_id' => 'bob'],
            ['g_version' => 3, 'user_id' => 'bob'],
        ]);

        $gradeable = $this->createMockModel(Gradeable::class);
        $gradeable->method('isTeamAssignment')->willReturn(true);

        $team = $this->createMockModel(Team::class);
        $team->method('getMembers')->willReturn(['alice', 'bob']);

        $submitter = $this->createMock(Submitter::class);
        $submitter->method('getTeam')->willReturn($team);

        $graded_gradeable = $this->createMockModel(GradedGradeable::class);
        $graded_gradeable->method('getGradeable')->willReturn($gradeable);
        $graded_gradeable->method('getGradeableId')->willReturn('g1');
        $graded_gradeable->method('getSubmitter')->willReturn($submitter);

        $queries = new DatabaseQueries($core);
        $version = $queries->getLatestValidGradeableVersion(
            $graded_gradeable,
            'team-1',
            ['alice' => 0, 'bob' => 2]
        );

        $this->assertSame(2, $version);
        $this->assertSame(['alice', 0, 'bob', 2, 'g1', 'team-1'], $parameters);
        $this->assertStringContainsString('ON member_late_days.user_id=u.user_id', $query);
        $this->assertStringContainsString('member_late_days.late_days_remaining', $query);
    }
}
