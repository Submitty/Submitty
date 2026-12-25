<?php

namespace tests\app\libraries;

use app\libraries\ForumUtils;

class ForumUtilsTester extends \PHPUnit\Framework\TestCase {
    public function testNotificationNameUsesFamilyInitial(): void {
        $this->assertSame('Joe S.', ForumUtils::getNotificationName('Joe', 'Student', false));
    }

    public function testNotificationNameUsesFullNameWhenAllowed(): void {
        $this->assertSame('Quinn Instructor', ForumUtils::getNotificationName('Quinn', 'Instructor', true));
    }

    public function testNotificationNameHandlesMultibyteFamilyName(): void {
        $this->assertSame('Ana Á.', ForumUtils::getNotificationName('Ana', 'Álvarez', false));
    }
}
