<?php

declare(strict_types=1);

namespace tests\app\views\submission;

use app\libraries\Core;
use app\libraries\database\DatabaseQueries;
use app\libraries\FileUtils;
use app\libraries\Output;
use app\models\Config;
use app\models\gradeable\Gradeable;
use app\views\submission\HomeworkView;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

class HomeworkViewTester extends TestCase {
    private string $temp_dir;

    protected function setUp(): void {
        $this->temp_dir = FileUtils::joinPaths(sys_get_temp_dir(), uniqid('homework_view_test_', true));
        mkdir($this->temp_dir, 0777, true);
    }

    protected function tearDown(): void {
        if (is_dir($this->temp_dir)) {
            FileUtils::recursiveRmdir($this->temp_dir);
        }
    }

    private function invokeRemoveLowConfidenceDigits(?array $confidences, string $id): string {
        $core = $this->createMock(Core::class);
        $output = $this->createMock(Output::class);
        $view = new HomeworkView($core, $output);

        $method = new ReflectionMethod(HomeworkView::class, 'removeLowConfidenceDigits');
        return $method->invoke($view, $confidences, $id);
    }

    public function testRemoveLowConfidenceDigitsNormal(): void {
        $this->assertSame(
            '_2_4',
            $this->invokeRemoveLowConfidenceDigits([0.2, 0.9, 0.5, 0.85], '1234')
        );
    }

    public function testRemoveLowConfidenceDigitsNullOrEmpty(): void {
        $this->assertSame('123456789', $this->invokeRemoveLowConfidenceDigits(null, '123456789'));
        $this->assertSame('123456789', $this->invokeRemoveLowConfidenceDigits([], '123456789'));
        $this->assertSame('', $this->invokeRemoveLowConfidenceDigits([0.9], ''));
    }

    public function testRemoveLowConfidenceDigitsAllLowReturnsOriginalId(): void {
        $this->assertSame(
            '1234',
            $this->invokeRemoveLowConfidenceDigits([0.1, 0.2, 0.5, 0.4], '1234')
        );
    }

    public function testRemoveLowConfidenceDigitsHandlesLengthMismatchAndNonNumeric(): void {
        $this->assertSame(
            '_234',
            $this->invokeRemoveLowConfidenceDigits([0.2, 0.9], '1234')
        );
        $this->assertSame(
            '1_34',
            $this->invokeRemoveLowConfidenceDigits([0.9, 'bad', 0.8, 0.7, 0.1], '1234')
        );
    }

    public function testRenderBulkUploadBoxHandlesMalformedAndValidConfidences(): void {
        $decoded_path = FileUtils::joinPaths($this->temp_dir, 'decoded.json');
        $decoded_data = [
            'is_qr' => true,
            'use_ocr' => true,
            'scan_000.pdf' => [
                'id' => '1234',
                'confidences' => '[np.float64(0.2), np.float64(0.9), np.float64(0.9), np.float64(0.9)]',
                'page_count' => 1,
            ],
            'scan_001.pdf' => [
                'id' => 'BLANK',
                'page_count' => 1,
            ],
            'scan_002.pdf' => [
                'id' => '5678',
                'confidences' => '[0.3, 0.95, 0.88, 0.91]',
                'page_count' => 1,
            ],
        ];
        file_put_contents($decoded_path, json_encode($decoded_data));

        $split_files = [
            '2026_12_11_12_00_00' => [
                'files' => [
                    'decoded.json' => ['path' => $decoded_path],
                    'scan_000_cover.pdf' => ['path' => FileUtils::joinPaths($this->temp_dir, 'scan_000_cover.pdf')],
                    'scan_001_cover.pdf' => ['path' => FileUtils::joinPaths($this->temp_dir, 'scan_001_cover.pdf')],
                    'scan_002_cover.pdf' => ['path' => FileUtils::joinPaths($this->temp_dir, 'scan_002_cover.pdf')],
                ],
            ],
        ];

        $gradeable = $this->createMock(Gradeable::class);
        $gradeable->method('getSplitPdfFiles')->willReturn($split_files);
        $gradeable->method('getId')->willReturn('bulk_upload_test');
        $gradeable->method('isTeamAssignment')->willReturn(false);
        $gradeable->method('getTeamSizeMax')->willReturn(1);

        $queries = $this->createMock(DatabaseQueries::class);
        $queries->expects($this->once())
            ->method('getSimilarNumericIdMatches')
            ->with('_678')
            ->willReturn(['9678']);
        $queries->method('getUserByNumericId')->willReturn(null);
        $queries->method('getUserById')->willReturn(null);

        $core = $this->createMock(Core::class);
        $config = new Config($core);

        $captured_args = [];
        $output = $this->createMock(Output::class);
        $output->expects($this->once())
            ->method('renderTwigTemplate')
            ->with(
                'submission/homework/BulkUploadBox.twig',
                $this->callback(function (array $args) use (&$captured_args): bool {
                    $captured_args = $args;
                    return true;
                })
            )
            ->willReturn('<div>rendered</div>');

        $core->method('buildCourseUrl')->willReturn('/courses/f26/sample/display_file');
        $core->method('getQueries')->willReturn($queries);
        $core->method('getConfig')->willReturn($config);
        $core->method('getOutput')->willReturn($output);
        $core->method('getCsrfToken')->willReturn('csrf_token');

        $view = new HomeworkView($core, $output);
        $method = new ReflectionMethod(HomeworkView::class, 'renderBulkUploadBox');
        $result = $method->invoke($view, $gradeable);

        $this->assertSame('<div>rendered</div>', $result);
        $this->assertCount(3, $captured_args['files']);
        $this->assertSame([], $captured_args['files'][0]['matches']);
        $this->assertSame([], $captured_args['files'][1]['matches']);
        $this->assertSame(['9678'], $captured_args['files'][2]['matches']);
    }

    public function testRenderBulkUploadBoxSkipsNotReadySplit(): void {
        $decoded_path = FileUtils::joinPaths($this->temp_dir, 'decoded.json');
        $decoded_data = [
            'is_qr' => true,
            'use_ocr' => true,
            'ready' => false,
            'scan_000.pdf' => [
                'id' => '1234',
                'confidences' => '[0.9, 0.9, 0.9, 0.9]',
                'page_count' => 1,
            ],
        ];
        file_put_contents($decoded_path, json_encode($decoded_data));

        $split_files = [
            '2026_12_11_12_00_00' => [
                'files' => [
                    'decoded.json' => ['path' => $decoded_path],
                    'scan_000_cover.pdf' => ['path' => FileUtils::joinPaths($this->temp_dir, 'scan_000_cover.pdf')],
                ],
            ],
        ];

        $gradeable = $this->createMock(Gradeable::class);
        $gradeable->method('getSplitPdfFiles')->willReturn($split_files);
        $gradeable->method('getId')->willReturn('bulk_upload_test');
        $gradeable->method('isTeamAssignment')->willReturn(false);
        $gradeable->method('getTeamSizeMax')->willReturn(1);

        $queries = $this->createMock(DatabaseQueries::class);
        // The split is not ready, so the per-file OCR logic must never run.
        $queries->expects($this->never())->method('getSimilarNumericIdMatches');

        $core = $this->createMock(Core::class);
        $config = new Config($core);
        $captured_args = [];
        $output = $this->createMock(Output::class);
        $output->expects($this->once())
            ->method('renderTwigTemplate')
            ->with(
                'submission/homework/BulkUploadBox.twig',
                $this->callback(function (array $args) use (&$captured_args): bool {
                    $captured_args = $args;
                    return true;
                })
            )
            ->willReturn('<div>rendered</div>');

        $core->method('buildCourseUrl')->willReturn('/courses/f26/sample/display_file');
        $core->method('getQueries')->willReturn($queries);
        $core->method('getConfig')->willReturn($config);
        $core->method('getOutput')->willReturn($output);
        $core->method('getCsrfToken')->willReturn('csrf_token');

        $view = new HomeworkView($core, $output);
        $method = new ReflectionMethod(HomeworkView::class, 'renderBulkUploadBox');
        $result = $method->invoke($view, $gradeable);

        $this->assertSame('<div>rendered</div>', $result);
        $this->assertSame([], $captured_args['files']);
    }

    public function testRenderBulkUploadBoxIncludesReadySplit(): void {
        $decoded_path = FileUtils::joinPaths($this->temp_dir, 'decoded.json');
        $decoded_data = [
            'is_qr' => true,
            'use_ocr' => true,
            'ready' => true,
            'scan_000.pdf' => [
                'id' => '1234',
                'confidences' => '[0.9, 0.9, 0.9, 0.9]',
                'page_count' => 1,
            ],
        ];
        file_put_contents($decoded_path, json_encode($decoded_data));

        $split_files = [
            '2026_12_11_12_00_00' => [
                'files' => [
                    'decoded.json' => ['path' => $decoded_path],
                    'scan_000_cover.pdf' => ['path' => FileUtils::joinPaths($this->temp_dir, 'scan_000_cover.pdf')],
                ],
            ],
        ];

        $gradeable = $this->createMock(Gradeable::class);
        $gradeable->method('getSplitPdfFiles')->willReturn($split_files);
        $gradeable->method('getId')->willReturn('bulk_upload_test');
        $gradeable->method('isTeamAssignment')->willReturn(false);
        $gradeable->method('getTeamSizeMax')->willReturn(1);

        $queries = $this->createMock(DatabaseQueries::class);
        $queries->expects($this->never())->method('getSimilarNumericIdMatches');
        $queries->method('getUserByNumericId')->willReturn(null);
        $queries->method('getUserById')->willReturn(null);

        $core = $this->createMock(Core::class);
        $config = new Config($core);
        $captured_args = [];
        $output = $this->createMock(Output::class);
        $output->expects($this->once())
            ->method('renderTwigTemplate')
            ->with(
                'submission/homework/BulkUploadBox.twig',
                $this->callback(function (array $args) use (&$captured_args): bool {
                    $captured_args = $args;
                    return true;
                })
            )
            ->willReturn('<div>rendered</div>');

        $core->method('buildCourseUrl')->willReturn('/courses/f26/sample/display_file');
        $core->method('getQueries')->willReturn($queries);
        $core->method('getConfig')->willReturn($config);
        $core->method('getOutput')->willReturn($output);
        $core->method('getCsrfToken')->willReturn('csrf_token');

        $view = new HomeworkView($core, $output);
        $method = new ReflectionMethod(HomeworkView::class, 'renderBulkUploadBox');
        $result = $method->invoke($view, $gradeable);

        $this->assertSame('<div>rendered</div>', $result);
        $this->assertCount(1, $captured_args['files']);
    }
}
