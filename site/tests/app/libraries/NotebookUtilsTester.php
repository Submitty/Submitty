<?php

namespace tests\app\libraries;

use app\libraries\FileUtils;
use app\libraries\NotebookUtils;
use app\libraries\Utils;
use PHPUnit\Framework\TestCase;

class NotebookUtilsTester extends TestCase {
    private const NOTEBOOK_SIZE_LIMIT = 10 * 1024 * 1024;
    private const IMAGE_SIZE_LIMIT = 2 * 1024 * 1024;
    private const TEXT_SIZE_LIMIT = 5 * 1024;
    private const LINE_LIMIT = 250;

    private $temp_files = [];

    public function tearDown(): void {
        foreach ($this->temp_files as $path) {
            if (file_exists($path)) {
                $this->assertTrue(unlink($path), "Could not remove temporary file {$path}");
            }
        }
        $this->temp_files = [];
    }

    public function testMarkdownAndCodeCellsAreParsed(): void {
        $result = NotebookUtils::jupyterToSubmittyNotebook($this->getNotebookPath('basic.ipynb'));

        $this->assertFalse($result['size_exceeded']);
        $this->assertSame(0, $result['skipped_content_count']);
        $this->assertSame(0, $result['skipped_output_count']);
        $this->assertCount(3, $result['cells']);

        $this->assertSame(
            [
                'type' => 'markdown',
                'markdown_data' => "# Title\nSome **markdown** text.",
            ],
            $result['cells'][0]
        );

        $this->assertSame(
            [
                'type' => 'short_answer',
                'label' => '',
                'programming_language' => 'python',
                'initial_value' => 'print("hello world")',
                'rows' => 1,
                'filename' => 'cell-1',
                'recent_submission' => '',
                'version_submission' => '',
                'codemirror_mode' => 'ipython',
            ],
            $result['cells'][1]
        );

        $this->assertSame(
            [
                'type' => 'output',
                'output_text' => "hello world\n",
            ],
            $result['cells'][2]
        );
    }

    public function testEmptyCellsAreSkipped(): void {
        $result = NotebookUtils::jupyterToSubmittyNotebook($this->getNotebookPath('empty_cells.ipynb'));

        $this->assertCount(1, $result['cells']);
        $this->assertSame(
            [
                'type' => 'markdown',
                'markdown_data' => 'Visible markdown',
            ],
            $result['cells'][0]
        );
    }

    public function testNotebookWithoutCellsReturnsNoCells(): void {
        $result = NotebookUtils::jupyterToSubmittyNotebook($this->getNotebookPath('empty_notebook.ipynb'));

        $this->assertFalse($result['size_exceeded']);
        $this->assertSame([], $result['cells']);
        $this->assertSame(0, $result['skipped_content_count']);
        $this->assertSame(0, $result['skipped_output_count']);
    }

    public function testMarkdownAttachmentsAreInlinedOrSkipped(): void {
        $result = NotebookUtils::jupyterToSubmittyNotebook($this->getNotebookPath('markdown_attachment.ipynb'));

        $this->assertCount(1, $result['cells']);
        $this->assertSame(
            "An image: data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==\n"
            . 'A vector: Image skipped: image type not supported.',
            $result['cells'][0]['markdown_data']
        );
        $this->assertSame(1, $result['skipped_content_count']);
        $this->assertSame(0, $result['skipped_output_count']);
    }

    public function testMarkdownAttachmentOverSizeLimitIsSkipped(): void {
        $base64 = str_repeat('A', self::IMAGE_SIZE_LIMIT + 1);
        $path = $this->writeNotebook([
            [
                'attachments' => [
                    'large.png' => [
                        'image/png' => $base64,
                    ],
                ],
                'cell_type' => 'markdown',
                'metadata' => [],
                'source' => 'An image: attachment:large.png',
            ],
        ]);

        $result = NotebookUtils::jupyterToSubmittyNotebook($path);

        $this->assertCount(1, $result['cells']);
        $this->assertSame(
            'An image: Image skipped: exceeds size limit of 2 MB. Download the notebook to view the image.',
            $result['cells'][0]['markdown_data']
        );
        $this->assertSame(1, $result['skipped_content_count']);
    }

    public function testImageOutputIsConvertedToImageCell(): void {
        $result = NotebookUtils::jupyterToSubmittyNotebook($this->getNotebookPath('code_output_image.ipynb'));

        $this->assertCount(2, $result['cells']);
        $this->assertSame('short_answer', $result['cells'][0]['type']);
        $this->assertSame(
            [
                'type' => 'image',
                'image' => 'data:image/png;base64, iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==',
                'width' => 0,
                'height' => 0,
                'alt_text' => '<Figure>',
            ],
            $result['cells'][1]
        );
    }

    public function testImageOutputOverSizeLimitIsSkipped(): void {
        $path = $this->writeNotebook([
            $this->codeCell([
                [
                    'data' => [
                        'image/png' => str_repeat('A', self::IMAGE_SIZE_LIMIT + 1),
                        'text/plain' => ['A large image'],
                    ],
                    'metadata' => [],
                    'output_type' => 'display_data',
                ],
            ]),
        ]);

        $result = NotebookUtils::jupyterToSubmittyNotebook($path);

        $this->assertCount(2, $result['cells']);
        $this->assertSame(
            [
                'type' => 'output',
                'output_text' => 'Image skipped: exceeds size limit of 2 MB. Download the notebook to view the full image.',
            ],
            $result['cells'][1]
        );
        $this->assertSame(1, $result['skipped_output_count']);
    }

    public function testTextOutputIsDisplayedAsText(): void {
        $result = NotebookUtils::jupyterToSubmittyNotebook($this->getNotebookPath('code_output_text.ipynb'));

        $this->assertCount(2, $result['cells']);
        $this->assertSame(
            [
                'type' => 'output',
                'output_text' => "42\n",
            ],
            $result['cells'][1]
        );
        $this->assertSame(0, $result['skipped_output_count']);
    }

    public function testUnsupportedOutputTypesAreIgnored(): void {
        $result = NotebookUtils::jupyterToSubmittyNotebook($this->getNotebookPath('unsupported_outputs.ipynb'));

        $this->assertCount(2, $result['cells']);
        $this->assertSame(
            [
                'type' => 'output',
                'output_text' => 'Hello',
            ],
            $result['cells'][1]
        );
        $this->assertSame(0, $result['skipped_output_count']);
    }

    public function testMissingCellIdentifierUsesGeneratedFilename(): void {
        $result = NotebookUtils::jupyterToSubmittyNotebook($this->getNotebookPath('generated_filename.ipynb'));

        $this->assertCount(1, $result['cells']);
        $cell = $result['cells'][0];
        $this->assertSame('short_answer', $cell['type']);
        $this->assertStringStartsWith('notebook-cell-', $cell['filename']);
        $this->assertSame('print("no identifier")', $cell['initial_value']);
        $this->assertSame(1, $cell['rows']);
        $this->assertSame('ipython', $cell['codemirror_mode']);
        $this->assertSame('python', $cell['programming_language']);
    }

    public function testCodemirrorModeIsReadFromMetadataLanguageInfo(): void {
        $path = $this->writeNotebookData([
            'cells' => [
                $this->codeCell(),
            ],
            'metadata' => [
                'language_info' => [
                    'codemirror_mode' => [
                        'name' => 'r',
                    ],
                    'name' => 'r',
                ],
            ],
            'nbformat' => 4,
            'nbformat_minor' => 5,
        ]);

        $result = NotebookUtils::jupyterToSubmittyNotebook($path);

        $this->assertCount(1, $result['cells']);
        $this->assertSame('r', $result['cells'][0]['codemirror_mode']);
        $this->assertSame('r', $result['cells'][0]['programming_language']);
    }

    public function testCodemirrorModeSupportsStringValue(): void {
        $path = $this->writeNotebookData([
            'cells' => [
                $this->codeCell(),
            ],
            'metadata' => [
                'language_info' => [
                    'codemirror_mode' => 'r',
                    'name' => 'r',
                ],
            ],
            'nbformat' => 4,
            'nbformat_minor' => 5,
        ]);

        $result = NotebookUtils::jupyterToSubmittyNotebook($path);

        $this->assertCount(1, $result['cells']);
        $this->assertSame('r', $result['cells'][0]['codemirror_mode']);
    }

    public function testCodemirrorModeSupportsMimeTypeString(): void {
        $path = $this->writeNotebookData([
            'cells' => [
                $this->codeCell(),
            ],
            'metadata' => [
                'language_info' => [
                    'codemirror_mode' => 'text/x-r',
                    'name' => 'r',
                ],
            ],
            'nbformat' => 4,
            'nbformat_minor' => 5,
        ]);

        $result = NotebookUtils::jupyterToSubmittyNotebook($path);

        $this->assertSame('text/x-r', $result['cells'][0]['codemirror_mode']);
    }

    public function testCodemirrorModeFallsBackForUnsafeValue(): void {
        $path = $this->writeNotebookData([
            'cells' => [
                $this->codeCell(),
            ],
            'metadata' => [
                'language_info' => [
                    'codemirror_mode' => "r\nconfig_0.mode = 'text/x-python'",
                    'name' => 'r',
                ],
            ],
            'nbformat' => 4,
            'nbformat_minor' => 5,
        ]);

        $result = NotebookUtils::jupyterToSubmittyNotebook($path);

        $this->assertSame('ipython', $result['cells'][0]['codemirror_mode']);
    }

    public function testCodemirrorModeFallsBackForTrailingNewline(): void {
        $path = $this->writeNotebookData([
            'cells' => [
                $this->codeCell(),
            ],
            'metadata' => [
                'language_info' => [
                    'codemirror_mode' => "r\n",
                    'name' => 'r',
                ],
            ],
            'nbformat' => 4,
            'nbformat_minor' => 5,
        ]);

        $result = NotebookUtils::jupyterToSubmittyNotebook($path);

        $this->assertSame('ipython', $result['cells'][0]['codemirror_mode']);
    }

    public function testCodemirrorModeFallsBackForNestedValue(): void {
        $path = $this->writeNotebookData([
            'cells' => [
                $this->codeCell(),
            ],
            'metadata' => [
                'language_info' => [
                    'codemirror_mode' => [
                        'name' => ['r'],
                    ],
                    'name' => 'r',
                ],
            ],
            'nbformat' => 4,
            'nbformat_minor' => 5,
        ]);

        $result = NotebookUtils::jupyterToSubmittyNotebook($path);

        $this->assertSame('ipython', $result['cells'][0]['codemirror_mode']);
    }

    public function testNotebookAtExactlyTheSizeLimitIsProcessed(): void {
        $json = json_encode([
            'cells' => [
                [
                    'cell_type' => 'markdown',
                    'metadata' => [],
                    'source' => 'Visible',
                ],
            ],
            'metadata' => [],
            'nbformat' => 4,
            'nbformat_minor' => 5,
        ], JSON_PRETTY_PRINT);
        $this->assertIsString($json);

        $padding = self::NOTEBOOK_SIZE_LIMIT - strlen($json);
        $this->assertGreaterThan(0, $padding);
        $path = $this->writeRawFile($json . str_repeat(' ', $padding));
        $this->assertSame(self::NOTEBOOK_SIZE_LIMIT, filesize($path));

        $result = NotebookUtils::jupyterToSubmittyNotebook($path);

        $this->assertFalse($result['size_exceeded']);
        $this->assertCount(1, $result['cells']);
    }

    public function testNotebookOverTheSizeLimitIsNotProcessed(): void {
        $path = $this->createTempPath();
        $handle = fopen($path, 'wb');
        $this->assertIsResource($handle);
        $this->assertTrue(ftruncate($handle, self::NOTEBOOK_SIZE_LIMIT + 1), "Could not create {$path}");
        $this->assertTrue(fclose($handle));

        $result = NotebookUtils::jupyterToSubmittyNotebook($path);

        $this->assertTrue($result['size_exceeded']);
        $this->assertSame([], $result['cells']);
        $this->assertSame(0, $result['skipped_content_count']);
        $this->assertSame(0, $result['skipped_output_count']);
    }

    public function testShortStreamOutputIsUnchanged(): void {
        $text = "line one\r\nline two\r\n";
        $result = NotebookUtils::jupyterToSubmittyNotebook($this->writeNotebook([
            $this->codeCell([
                [
                    'name' => 'stdout',
                    'output_type' => 'stream',
                    'text' => $text,
                ],
            ]),
        ]));

        $this->assertCount(2, $result['cells']);
        $this->assertSame(
            [
                'type' => 'output',
                'output_text' => $text,
            ],
            $result['cells'][1]
        );
        $this->assertSame(0, $result['skipped_output_count']);
    }

    public function testStreamOutputOverTextSizeLimitIsTruncated(): void {
        $text = str_repeat('a', self::TEXT_SIZE_LIMIT + 500);
        $result = NotebookUtils::jupyterToSubmittyNotebook($this->writeNotebook([
            $this->codeCell([
                [
                    'name' => 'stdout',
                    'output_type' => 'stream',
                    'text' => $text,
                ],
            ]),
        ]));

        $this->assertCount(2, $result['cells']);
        $this->assertSame(
            str_repeat('a', self::TEXT_SIZE_LIMIT) . $this->truncationMessage(),
            $result['cells'][1]['output_text']
        );
        $this->assertSame(1, $result['skipped_output_count']);
    }

    public function testStreamOutputAtExactlyTheTextSizeLimitIsUnchanged(): void {
        $text = str_repeat('a', self::TEXT_SIZE_LIMIT);
        $result = NotebookUtils::jupyterToSubmittyNotebook($this->writeNotebook([
            $this->codeCell([
                [
                    'name' => 'stdout',
                    'output_type' => 'stream',
                    'text' => $text,
                ],
            ]),
        ]));

        $this->assertSame($text, $result['cells'][1]['output_text']);
        $this->assertSame(0, $result['skipped_output_count']);
    }

    public function testStreamOutputOverLineLimitIsTruncated(): void {
        $result = NotebookUtils::jupyterToSubmittyNotebook($this->writeNotebook([
            $this->codeCell([
                [
                    'name' => 'stdout',
                    'output_type' => 'stream',
                    'text' => str_repeat("line\n", self::LINE_LIMIT + 50),
                ],
            ]),
        ]));

        $this->assertCount(2, $result['cells']);
        $this->assertSame(
            str_repeat("line\n", self::LINE_LIMIT - 1) . 'line' . $this->truncationMessage(),
            $result['cells'][1]['output_text']
        );
        $this->assertSame(1, $result['skipped_output_count']);
    }

    public function testStreamOutputWithWindowsLineEndingsOverLineLimitIsTruncated(): void {
        $result = NotebookUtils::jupyterToSubmittyNotebook($this->writeNotebook([
            $this->codeCell([
                [
                    'name' => 'stdout',
                    'output_type' => 'stream',
                    'text' => str_repeat("line\r\n", self::LINE_LIMIT + 50),
                ],
            ]),
        ]));

        $this->assertCount(2, $result['cells']);
        $this->assertSame(
            str_repeat("line\n", self::LINE_LIMIT - 1) . 'line' . $this->truncationMessage(),
            $result['cells'][1]['output_text']
        );
        $this->assertSame(1, $result['skipped_output_count']);
    }

    public function testInvalidJsonNotebookReturnsNoCells(): void {
        set_error_handler(static function (int $severity, string $message): never {
            throw new \ErrorException($message, 0, $severity);
        });
        try {
            $path = $this->writeRawFile('{"cells": [');

            $result = NotebookUtils::jupyterToSubmittyNotebook($path);

            $this->assertFalse($result['size_exceeded']);
            $this->assertSame([], $result['cells']);
            $this->assertSame(0, $result['skipped_content_count']);
            $this->assertSame(0, $result['skipped_output_count']);
        }
        finally {
            restore_error_handler();
        }
    }

    private function getNotebookPath(string $filename): string {
        return FileUtils::joinPaths(__TEST_DATA__, 'notebooks', $filename);
    }

    private function truncationMessage(): string {
        return PHP_EOL . '...' . PHP_EOL
            . '[Output truncated: exceeds size or line limit. Download the notebook to view the full output.]';
    }

    private function writeNotebook(array $cells): string {
        return $this->writeNotebookData([
            'cells' => $cells,
            'metadata' => [],
            'nbformat' => 4,
            'nbformat_minor' => 5,
        ]);
    }

    private function writeNotebookData(array $notebook): string {
        $json = json_encode($notebook, JSON_PRETTY_PRINT);
        $this->assertIsString($json);
        return $this->writeRawFile($json);
    }

    private function writeRawFile(string $contents): string {
        $path = $this->createTempPath();
        $this->assertNotFalse(file_put_contents($path, $contents), "Could not write temporary file {$path}");
        return $path;
    }

    private function createTempPath(): string {
        $path = FileUtils::joinPaths(
            sys_get_temp_dir(),
            'submitty_notebook_' . Utils::generateRandomString() . '.ipynb'
        );
        $this->temp_files[] = $path;
        return $path;
    }

    private function codeCell(array $outputs = []): array {
        return [
            'cell_type' => 'code',
            'execution_count' => 1,
            'id' => 'test-cell',
            'metadata' => [],
            'outputs' => $outputs,
            'source' => ['print("test")'],
        ];
    }
}
