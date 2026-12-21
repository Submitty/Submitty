<?php

declare(strict_types=1);

namespace tests\app\models\gradeable;

use app\models\gradeable\Component;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ComponentPageTester extends TestCase {
    public static function validPageProvider(): array {
        return [
            'student assigned' => ['-1', '-1'],
            'none' => ['0', '0'],
            'single page' => ['3', '3'],
            'range' => ['3-4', '3-4'],
            'longer range' => ['3-5', '3-5'],
            'list' => ['3,5', '3,5'],
            'range and page' => ['3-4,10', '3-4,10'],
            'whitespace ignored' => [' 3 - 4 , 10 ', '3-4,10'],
            'leading zeros' => ['03', '3'],
            'int input' => [7, '7'],
            'int below -1 clamps' => [-5, '-1'],
            'string below -1 clamps' => ['-5', '-1'],
        ];
    }

    public static function invalidPageProvider(): array {
        return [
            'empty' => [''],
            'non numeric' => ['abc'],
            'reversed range' => ['5-3'],
            'empty segment' => ['3,,5'],
            'trailing comma' => ['3,'],
            'leading comma' => [',3'],
            'zero in list' => ['0,3'],
            'zero range start' => ['0-3'],
            'negative in list' => ['-1,3'],
            'open range' => ['3-'],
            'double dash' => ['3--4'],
            'decimal' => ['3.5'],
        ];
    }

    #[DataProvider('validPageProvider')]
    public function testNormalizeValidPages(int|string $input, string $expected): void {
        $this->assertSame($expected, Component::normalizePage($input));
    }

    #[DataProvider('invalidPageProvider')]
    public function testNormalizeInvalidPages(string $input): void {
        $this->assertNull(Component::normalizePage($input));
    }

    public function testGetFirstPage(): void {
        $this->assertSame(3, Component::getFirstPage('3-4,10'));
        $this->assertSame(5, Component::getFirstPage('5,2'));
        $this->assertSame(-1, Component::getFirstPage('-1'));
        $this->assertSame(0, Component::getFirstPage('0'));
    }

    public function testConstantsAreNormalized(): void {
        $this->assertSame(Component::PDF_PAGE_STUDENT, Component::normalizePage(Component::PDF_PAGE_STUDENT));
        $this->assertSame(Component::PDF_PAGE_NONE, Component::normalizePage(Component::PDF_PAGE_NONE));
    }
}