<?php

namespace tests\app\libraries\database;

use app\libraries\database\AbstractDatabase;
use app\libraries\database\DatabaseQueries;
use app\models\gradeable\Gradeable;
use tests\BaseUnitTest;

class DatabaseQueriesTester extends BaseUnitTest {
    public static function activeVersionLockProvider(): array {
        return [
            'individual assignment' => [false, 'user_id'],
            'team assignment' => [true, 'team_id'],
        ];
    }

    /**
     * @dataProvider activeVersionLockProvider
     */
    public function testGetActiveVersionsForUpdate(bool $team_assignment, string $column): void {
        $core = $this->createMockCore(['semester' => 's20', 'course' => 'sample']);
        $db = $this->createMock(AbstractDatabase::class);
        $db->method('inTransaction')->willReturn(true);
        $core->method('getCourseDB')->willReturn($db);
        $gradeable = $this->createMockModel(Gradeable::class);
        $gradeable->method('getId')->willReturn('hw1');
        $gradeable->method('isTeamAssignment')->willReturn($team_assignment);
        $db->expects($this->once())->method('query')->with(
            $this->callback(fn ($query) => str_contains($query, "WHERE g_id = ? AND {$column} IN (?,?,?)")
                && str_contains($query, "ORDER BY {$column}")
                && str_contains($query, 'FOR UPDATE')),
            ['hw1', 'member-b', 'member-a', 'missing']
        );
        $db->method('rows')->willReturn([
            ['id' => 'member-a', 'active_version' => '2'],
            ['id' => 'member-b', 'active_version' => 0],
        ]);

        $queries = new DatabaseQueries($core);
        $this->assertSame(
            ['member-a' => 2, 'member-b' => 0],
            $queries->getActiveVersionsForUpdate($gradeable, ['member-b', 'member-a', 'missing'])
        );
    }

    public function testGetActiveVersionsForUpdateRequiresTransaction(): void {
        $core = $this->createMockCore(['semester' => 's20', 'course' => 'sample']);
        $db = $this->createMock(AbstractDatabase::class);
        $db->method('inTransaction')->willReturn(false);
        $db->expects($this->never())->method('query');
        $core->method('getCourseDB')->willReturn($db);
        $gradeable = $this->createMockModel(Gradeable::class);

        $this->expectException(\LogicException::class);
        (new DatabaseQueries($core))->getActiveVersionsForUpdate($gradeable, ['member-a']);
    }
}
