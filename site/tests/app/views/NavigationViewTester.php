<?php

declare(strict_types=1);

namespace tests\app\views;

use app\libraries\GradeableType;
use app\models\Button;
use app\models\gradeable\Gradeable;
use app\models\gradeable\GradeableList;
use app\views\NavigationView;
use tests\BaseUnitTest;

class NavigationViewTester extends BaseUnitTest {
    private function getPeerGradeButton(float $peer_progress, ?\DateTime $peer_due_date, int $list_section = GradeableList::GRADED): Button {
        $core = $this->createMockCore(
            ['use_mock_time' => true, 'semester' => 'f26', 'course' => 'sample'],
            ['access_grading' => false]
        );
        $core->method('buildCourseUrl')->willReturn('/courses/f26/sample/gradeable/peer_hw/grading/details');

        /** @var Gradeable&\PHPUnit\Framework\MockObject\MockObject $gradeable */
        $gradeable = $this->createMock(Gradeable::class);
        $gradeable->method('getId')->willReturn('peer_hw');
        $gradeable->method('getType')->willReturn(GradeableType::ELECTRONIC_FILE);
        $gradeable->method('hasAutogradingConfig')->willReturn(true);
        $gradeable->method('hasPeerComponent')->willReturn(true);
        $gradeable->method('getAssignedPeerGradingProgress')->willReturn($peer_progress);
        $gradeable->method('getPeerGradeDueDate')->willReturn($peer_due_date);

        $view = new NavigationView($core, $core->getOutput());
        $method = new \ReflectionMethod(NavigationView::class, 'getGradeButton');
        $method->setAccessible(true);

        /** @var Button $button */
        $button = $method->invoke($view, $gradeable, $list_section);
        return $button;
    }

    public function testPeerGradeButtonBlueWhenIncompleteBeforeDueDate(): void {
        $due = new \DateTime('2001-01-10 23:59:59', new \DateTimeZone('America/New_York'));
        $button = $this->getPeerGradeButton(0.5, $due);

        $this->assertSame('PEER GRADE', $button->getTitle());
        $this->assertSame('due', $button->getSubtitle());
        $this->assertSame($due, $button->getDate());
        $this->assertSame(50.0, $button->getPeerProgress());
        $this->assertStringContainsString('btn-primary', $button->getClass());
    }

    public function testPeerGradeButtonRedWhenIncompleteAfterDueDate(): void {
        $due = new \DateTime('2000-12-25 23:59:59', new \DateTimeZone('America/New_York'));
        $button = $this->getPeerGradeButton(0.5, $due);

        $this->assertSame('PEER GRADE', $button->getTitle());
        $this->assertSame('due', $button->getSubtitle());
        $this->assertSame($due, $button->getDate());
        $this->assertStringContainsString('btn-danger', $button->getClass());
    }

    public function testPeerGradeButtonWhiteWhenCompleteBeforeDueDate(): void {
        $due = new \DateTime('2001-01-10 23:59:59', new \DateTimeZone('America/New_York'));
        $button = $this->getPeerGradeButton(1.0, $due);

        $this->assertSame('PEER GRADE', $button->getTitle());
        $this->assertSame('due', $button->getSubtitle());
        $this->assertSame($due, $button->getDate());
        $this->assertSame(100.0, $button->getPeerProgress());
        $this->assertStringContainsString('btn-default', $button->getClass());
    }

    public function testPeerGradeButtonWhiteWhenCompleteAfterDueDate(): void {
        $due = new \DateTime('2000-12-25 23:59:59', new \DateTimeZone('America/New_York'));
        $button = $this->getPeerGradeButton(1.0, $due);

        $this->assertSame('PEER GRADE', $button->getTitle());
        $this->assertSame('due', $button->getSubtitle());
        $this->assertSame($due, $button->getDate());
        $this->assertStringContainsString('btn-default', $button->getClass());
    }

    public function testPeerGradeButtonBlueWhenIncompleteAndNoDueDate(): void {
        $button = $this->getPeerGradeButton(0.0, null);

        $this->assertSame('PEER GRADE', $button->getTitle());
        $this->assertNull($button->getSubtitle());
        $this->assertNull($button->getDate());
        $this->assertSame(0.0, $button->getPeerProgress());
        $this->assertStringContainsString('btn-primary', $button->getClass());
    }

    public function testPeerGradeButtonWhiteWhenCompleteAndNoDueDate(): void {
        $button = $this->getPeerGradeButton(1.0, null);

        $this->assertSame('PEER GRADE', $button->getTitle());
        $this->assertNull($button->getSubtitle());
        $this->assertNull($button->getDate());
        $this->assertStringContainsString('btn-default', $button->getClass());
    }

    public function testPeerGradeButtonWhiteWhenNoActivePeersAssigned(): void {
        $due = new \DateTime('2000-12-25 23:59:59', new \DateTimeZone('America/New_York'));
        $button = $this->getPeerGradeButton(NAN, $due);

        $this->assertSame('PEER GRADE', $button->getTitle());
        $this->assertNull($button->getPeerProgress());
        $this->assertStringContainsString('btn-default', $button->getClass());
    }
}
