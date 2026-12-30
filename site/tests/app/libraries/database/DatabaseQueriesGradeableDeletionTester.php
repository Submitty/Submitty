<?php

namespace tests\app\libraries\database;

use app\libraries\database\AbstractDatabase;
use app\libraries\database\DatabaseQueries;
use app\libraries\database\SqliteDatabase;
use tests\BaseUnitTest;

class DatabaseQueriesGradeableDeletionTester extends BaseUnitTest {
    private function createInMemoryCourseDatabase(): SqliteDatabase {
        $database = new SqliteDatabase(['memory' => true]);
        $database->connect();
        $database->query('CREATE TABLE gradeable (g_id TEXT PRIMARY KEY)');
        $database->query(
            'CREATE TABLE electronic_gradeable (
                g_id TEXT PRIMARY KEY,
                eg_depends_on TEXT,
                eg_depends_on_points INTEGER
            )'
        );
        return $database;
    }

    private function createQueriesWithDatabase(AbstractDatabase $course_db): DatabaseQueries {
        $core = $this->createMockCore([
            'semester' => 'f26',
            'course' => 'sample',
        ]);
        $core->method('getCourseDB')->willReturn($course_db);
        $core->method('getSubmittyDB')->willReturn($this->createMock(AbstractDatabase::class));

        return new DatabaseQueries($core);
    }

    public function testDeleteGradeableRemovesRowAndClearsDependencies(): void {
        $database = $this->createInMemoryCourseDatabase();
        $database->query('INSERT INTO gradeable (g_id) VALUES (?)', ['hw1']);
        $database->query('INSERT INTO gradeable (g_id) VALUES (?)', ['hw2']);
        $database->query('INSERT INTO gradeable (g_id) VALUES (?)', ['hw3']);
        $database->query(
            'INSERT INTO electronic_gradeable (g_id, eg_depends_on, eg_depends_on_points) VALUES (?, ?, ?)',
            ['hw2', 'hw1', 10]
        );
        $database->query(
            'INSERT INTO electronic_gradeable (g_id, eg_depends_on, eg_depends_on_points) VALUES (?, ?, ?)',
            ['hw3', 'hw2', 5]
        );

        $queries = $this->createQueriesWithDatabase($database);
        $queries->deleteGradeable('hw1');

        $database->query('SELECT g_id FROM gradeable ORDER BY g_id');
        $this->assertSame(
            [
                ['g_id' => 'hw2'],
                ['g_id' => 'hw3'],
            ],
            $database->rows()
        );

        $database->query('SELECT g_id, eg_depends_on, eg_depends_on_points FROM electronic_gradeable ORDER BY g_id');
        $rows = $database->rows();
        $this->assertCount(2, $rows);
        $this->assertSame('hw2', $rows[0]['g_id']);
        $this->assertNull($rows[0]['eg_depends_on']);
        $this->assertNull($rows[0]['eg_depends_on_points']);
        $this->assertSame('hw3', $rows[1]['g_id']);
        $this->assertSame('hw2', $rows[1]['eg_depends_on']);
        $this->assertEquals(5, $rows[1]['eg_depends_on_points']);
    }

    public function testDeleteGradeableNonExistentLeavesDatabaseUnchanged(): void {
        $database = $this->createInMemoryCourseDatabase();
        $database->query('INSERT INTO gradeable (g_id) VALUES (?)', ['hw1']);
        $database->query(
            'INSERT INTO electronic_gradeable (g_id, eg_depends_on, eg_depends_on_points) VALUES (?, ?, ?)',
            ['hw2', 'hw1', 15]
        );

        $queries = $this->createQueriesWithDatabase($database);
        $queries->deleteGradeable('does_not_exist');

        $database->query('SELECT g_id FROM gradeable');
        $this->assertSame([['g_id' => 'hw1']], $database->rows());

        $database->query('SELECT g_id, eg_depends_on, eg_depends_on_points FROM electronic_gradeable');
        $rows = $database->rows();
        $this->assertCount(1, $rows);
        $this->assertSame('hw2', $rows[0]['g_id']);
        $this->assertSame('hw1', $rows[0]['eg_depends_on']);
        $this->assertEquals(15, $rows[0]['eg_depends_on_points']);
    }

    public function testDeleteGradeableExecutesInsideTransaction(): void {
        $events = [];
        $mock_db = $this->createMock(AbstractDatabase::class);
        $mock_db->expects($this->once())
            ->method('beginTransaction')
            ->willReturnCallback(function () use (&$events): void {
                $events[] = 'beginTransaction';
            });
        $mock_db->expects($this->exactly(2))
            ->method('query')
            ->willReturnCallback(function (string $sql, array $params = []) use (&$events): void {
                $events[] = [$sql, $params];
            });
        $mock_db->expects($this->once())
            ->method('commit')
            ->willReturnCallback(function () use (&$events): void {
                $events[] = 'commit';
            });

        $queries = $this->createQueriesWithDatabase($mock_db);
        $queries->deleteGradeable('hw1');

        $this->assertCount(4, $events);
        $this->assertSame('beginTransaction', $events[0]);
        $this->assertStringContainsString('UPDATE electronic_gradeable', $events[1][0]);
        $this->assertSame(['hw1'], $events[1][1]);
        $this->assertStringContainsString('DELETE FROM gradeable', $events[2][0]);
        $this->assertSame(['hw1'], $events[2][1]);
        $this->assertSame('commit', $events[3]);
    }
}
