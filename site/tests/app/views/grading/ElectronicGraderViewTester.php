<?php

namespace tests\app\views\grading;

use app\libraries\Core;
use app\libraries\database\DatabaseQueries;
use app\libraries\Output;
use app\models\Config;
use app\models\gradeable\AutoGradedGradeable;
use app\models\gradeable\AutogradingConfig;
use app\models\gradeable\Gradeable;
use app\models\gradeable\GradedGradeable;
use app\models\gradeable\LateDayInfo;
use app\models\gradeable\Submitter;
use app\models\GradingSection;
use app\models\Team;
use app\models\User;
use app\views\grading\ElectronicGraderView;
use tests\BaseUnitTest;

class ElectronicGraderViewTester extends BaseUnitTest {
    public static function peerGraders(): array {
        return [
            'peer-only TA, individual' => [User::GROUP_FULL_ACCESS_GRADER, User::GROUP_INSTRUCTOR, false, false],
            'peer-only TA, team' => [User::GROUP_FULL_ACCESS_GRADER, User::GROUP_INSTRUCTOR, true, false],
            'authorized TA' => [User::GROUP_FULL_ACCESS_GRADER, User::GROUP_FULL_ACCESS_GRADER, true, true],
            'authorized limited grader' => [User::GROUP_LIMITED_ACCESS_GRADER, User::GROUP_LIMITED_ACCESS_GRADER, true, true],
            'student' => [User::GROUP_STUDENT, User::GROUP_LIMITED_ACCESS_GRADER, true, false],
        ];
    }

    /**
     * @dataProvider peerGraders
     */
    public function testPeerParticipationRequiresGradingPrivilege(int $group, int $minimum, bool $team, bool $visible): void {
        $core = new Core();
        $config = new Config($core);
        $config->setDebug(true);
        $core->setConfig($config);
        $grader = new User($core);
        $grader->setId('grader');
        $grader->setGroup($group);
        $core->setUser($grader);
        $queries = $this->createMock(DatabaseQueries::class);
        $queries->method('getPeerAssignment')->willReturnMap([['hw', 'grader', ['student']], ['hw', 'student', []]]);
        $core->setQueries($queries);

        $gradeable = $this->createMockModel(Gradeable::class);
        $gradeable->method('getId')->willReturn('hw');
        $gradeable->method('hasPeerComponent')->willReturn(true);
        $gradeable->method('getPeerRubric')->willReturn(true);
        $gradeable->method('isTaGrading')->willReturn(true);
        $gradeable->method('getGradeStartDate')->willReturn(new \DateTime('yesterday'));
        $gradeable->method('getMinGradingGroup')->willReturn($minimum);
        $gradeable->method('isTeamAssignment')->willReturn($team);
        $autograding = $this->createMockModel(AutogradingConfig::class);
        $autograding->method('isNotebookGradeable')->willReturn(false);
        $gradeable->method('getAutogradingConfig')->willReturn($autograding);
        $gradeable->method('getPeerComponents')->willReturn([]);
        $owner = $this->createMockModel($team ? Team::class : User::class);
        $owner->method('getId')->willReturn($team ? 'team' : 'student');
        if ($team) {
            $owner->method('getMemberUserIds')->willReturn(['student']);
            $section = $this->createMock(GradingSection::class);
            $section->method('containsTeam')->willReturn(true);
            $gradeable->method('getGradingSectionsForUser')->willReturn([$section]);
        }
        else {
            $owner->method('getRegistrationSection')->willReturn('1');
        }
        $graded = new GradedGradeable($core, $gradeable, new Submitter($core, $owner), []);
        $graded->setAutoGradedGradeable(new AutoGradedGradeable($core, $graded, []));
        $this->assertTrue($core->getAccess()->canI('grading.electronic.grade', ['graded_gradeable' => $graded]));

        // Render the real toolbar and participation panel without loading unrelated panels or assets.
        $output = $this->getMockBuilder(Output::class)->setConstructorArgs([$core])
            ->onlyMethods(['renderTemplate', 'timestampResource'])->getMock();
        $core->setOutput($output);
        $output->loadTwig();
        $output->method('timestampResource')->willReturn('');
        $view = new ElectronicGraderView($core, $output);
        $output->method('renderTemplate')->willReturnCallback(static function ($name, $method, ...$args) use ($view) {
            return in_array($method, ['renderGradingPanelHeader', 'renderPeerParticipationPanel'], true)
                ? $view->$method(...$args) : '';
        });
        $html = $view->hwGradingPage($gradeable, $graded, 0, 0, false, false, false, false, false, LateDayInfo::STATUS_GOOD, 0, 'id', 'ASC', '', [], [], false, 'unblind');
        $this->assertStringContainsString('data-testid="grading-rubric-btn"', $html);
        $this->assertSame([$visible, $visible], [
            str_contains($html, 'data-testid="peer-participation-btn"'),
            str_contains($html, 'data-testid="peer-participation"'),
        ]);
    }
}
