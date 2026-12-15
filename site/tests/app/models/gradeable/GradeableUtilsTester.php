<?php

namespace tests\app\models\gradeable;

use app\models\gradeable\GradeableUtils;
use tests\BaseUnitTest;

class GradeableUtilsTester extends BaseUnitTest {
    // Each test uses a gradeable with 4 peer components
    private const PEER_COMPONENTS = 4;

    public function testStudentStatusFollowsGradedComponents(): void {
        $status = GradeableUtils::getPeerGradingStatus(
            ['grader' => ['all', 'some', 'nothing', 'missing']],
            ['grader' => ['all' => 4, 'some' => 1, 'nothing' => 0]],
            self::PEER_COMPONENTS
        );
        $this->assertSame([
            'all' => 'complete',
            'some' => 'started',
            'nothing' => 'none',
            'missing' => 'none',
        ], $status['grader']['students']);
    }

    public function testGraderIsCompleteWhenEveryStudentIsComplete(): void {
        $status = GradeableUtils::getPeerGradingStatus(
            ['grader' => ['a', 'b']],
            ['grader' => ['a' => 4, 'b' => 4]],
            self::PEER_COMPONENTS
        );
        $this->assertSame('complete', $status['grader']['grader']);
    }

    public function testGraderIsNoneWhenNoStudentIsStarted(): void {
        $status = GradeableUtils::getPeerGradingStatus(['grader' => ['a', 'b']], [], self::PEER_COMPONENTS);
        $this->assertSame('none', $status['grader']['grader']);
    }

    public function testGraderIsStartedWhenProgressIsMixed(): void {
        $status = GradeableUtils::getPeerGradingStatus(
            [
                'complete_and_none' => ['a', 'b'],
                'one_partial' => ['a', 'b'],
                'all_partial' => ['a'],
            ],
            [
                'complete_and_none' => ['a' => 4],
                'one_partial' => ['a' => 4, 'b' => 2],
                'all_partial' => ['a' => 3],
            ],
            self::PEER_COMPONENTS
        );
        $this->assertSame('started', $status['complete_and_none']['grader']);
        $this->assertSame('started', $status['one_partial']['grader']);
        $this->assertSame('started', $status['all_partial']['grader']);
    }

    public function testOnlyCountsTheGradersOwnGrading(): void {
        // Another grader finishing a student doesn't change this grader's status for them
        $status = GradeableUtils::getPeerGradingStatus(
            ['grader' => ['a']],
            ['other_grader' => ['a' => 4]],
            self::PEER_COMPONENTS
        );
        $this->assertSame('none', $status['grader']['students']['a']);
    }

    public function testGradersWithNoStudentsAreLeftOut(): void {
        $status = GradeableUtils::getPeerGradingStatus(
            ['grader' => [], 'other_grader' => ['a']],
            [],
            self::PEER_COMPONENTS
        );
        $this->assertSame(['other_grader'], array_keys($status));
    }
}
