<?php

namespace tests\app\libraries;

use app\libraries\FileUtils;
use app\libraries\NotebookUtils;
use app\libraries\Utils;

class NotebookUtilsTester extends \PHPUnit\Framework\TestCase {
    private string $tempDir;

    public function setUp(): void {
        $this->tempDir = FileUtils::joinPaths(sys_get_temp_dir(), Utils::generateRandomString());
        FileUtils::createDir($this->tempDir);
    }

    public function tearDown(): void {
        if (file_exists($this->tempDir)) {
            $this->assertTrue(FileUtils::recursiveRmdir($this->tempDir));
        }
    }

    private function fixturePath(string $filename): string {
        return FileUtils::joinPaths(__DIR__, '..', '..', 'data', 'notebooks', $filename);
    }

    public function testBasicNotebook(): void {
        $result = NotebookUtils::jupyterToSubmittyNotebook($this->fixturePath('basic_notebook.ipynb'));

        $this->assertFalse($result['size_exceeded']);
        $this->assertSame(0, $result['skipped_content_count']);
        $this->assertSame(0, $result['skipped_output_count']);
        $this->assertSame([
            [
                'type' => 'markdown',
                'markdown_data' => "# Sample Notebook\nThis is a test.",
            ],
            [
                'type' => 'short_answer',
                'label' => '',
                'programming_language' => 'python',
                'initial_value' => "print(\"hello\")\nx = 1 + 2",
                'rows' => 2,
                'filename' => 'code-cell-1',
                'recent_submission' => '',
                'version_submission' => '',
                'codemirror_mode' => 'ipython',
            ],
            [
                'type' => 'output',
                'output_text' => "hello\n",
            ],
        ], $result['cells']);
    }

    public function testNonPythonNotebookAndGeneratedCellFilename(): void {
        $result = NotebookUtils::jupyterToSubmittyNotebook($this->fixturePath('non_python_notebook.ipynb'));

        $this->assertFalse($result['size_exceeded']);
        $this->assertCount(1, $result['cells']);
        $cell = $result['cells'][0];
        $this->assertSame('short_answer', $cell['type']);
        $this->assertSame('r', $cell['programming_language']);
        $this->assertSame('x = 42', $cell['initial_value']);
        $this->assertSame(1, $cell['rows']);
        $this->assertStringStartsWith('notebook-cell-', $cell['filename']);
        // NotebookUtils::parseCodeCell reads $filedata['language_info'] instead of
        // $filedata['metadata']['language_info'], so codemirror_mode falls back to 'ipython'.
        $this->assertSame('ipython', $cell['codemirror_mode']);
    }

    public function testEmptyAndRawCellsAreSkipped(): void {
        $result = NotebookUtils::jupyterToSubmittyNotebook($this->fixturePath('empty_and_raw_cells.ipynb'));

        $this->assertFalse($result['size_exceeded']);
        $this->assertSame([
            [
                'type' => 'markdown',
                'markdown_data' => 'Valid cell',
            ],
        ], $result['cells']);
    }

    public function testMarkdownAttachments(): void {
        $result = NotebookUtils::jupyterToSubmittyNotebook($this->fixturePath('markdown_attachments.ipynb'));

        $this->assertFalse($result['size_exceeded']);
        $this->assertSame(1, $result['skipped_content_count']);
        $this->assertSame(0, $result['skipped_output_count']);
        $this->assertSame([
            [
                'type' => 'markdown',
                'markdown_data' => '![valid](data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=) and ![bad](Image skipped: image type not supported.)',
            ],
        ], $result['cells']);
    }

    public function testCodeOutputs(): void {
        $result = NotebookUtils::jupyterToSubmittyNotebook($this->fixturePath('code_outputs.ipynb'));

        $this->assertFalse($result['size_exceeded']);
        $this->assertSame(0, $result['skipped_content_count']);
        $this->assertSame(0, $result['skipped_output_count']);
        $this->assertSame([
            [
                'type' => 'short_answer',
                'label' => '',
                'programming_language' => 'python',
                'initial_value' => 'y = 1',
                'rows' => 1,
                'filename' => 'outputs-cell',
                'recent_submission' => '',
                'version_submission' => '',
                'codemirror_mode' => 'ipython',
            ],
            [
                'type' => 'image',
                'image' => 'data:image/png;base64, iVBORw0KGgo=',
                'width' => 0,
                'height' => 0,
                'alt_text' => '<Figure size 1x1>',
            ],
            [
                'type' => 'output',
                'output_text' => 'hi',
            ],
        ], $result['cells']);
    }

    public function testOversizedNotebookIsRejected(): void {
        $oversizedPath = FileUtils::joinPaths($this->tempDir, 'oversized.ipynb');
        $fp = fopen($oversizedPath, 'wb');
        $this->assertNotFalse($fp);
        $this->assertTrue(ftruncate($fp, (10 * 1024 * 1024) + 1));
        fclose($fp);

        $result = NotebookUtils::jupyterToSubmittyNotebook($oversizedPath);

        $this->assertSame([
            'cells' => [],
            'size_exceeded' => true,
            'skipped_content_count' => 0,
            'skipped_output_count' => 0,
        ], $result);
    }

    public function testOversizedMarkdownAndCodeImagesAreSkipped(): void {
        $largeBase64 = str_repeat('A', (2 * 1024 * 1024) + 1);
        $notebook = [
            'cells' => [
                [
                    'cell_type' => 'markdown',
                    'source' => '![big](attachment:big.png)',
                    'attachments' => [
                        'big.png' => [
                            'image/png' => $largeBase64,
                        ],
                    ],
                ],
                [
                    'cell_type' => 'code',
                    'id' => 'big-img-cell',
                    'source' => 'z = 1',
                    'outputs' => [
                        [
                            'output_type' => 'display_data',
                            'data' => [
                                'image/jpeg' => $largeBase64,
                            ],
                        ],
                    ],
                ],
            ],
        ];
        $path = FileUtils::joinPaths($this->tempDir, 'oversized_images.ipynb');
        file_put_contents($path, json_encode($notebook));

        $result = NotebookUtils::jupyterToSubmittyNotebook($path);

        $this->assertFalse($result['size_exceeded']);
        $this->assertSame(1, $result['skipped_content_count']);
        $this->assertSame(1, $result['skipped_output_count']);
        $this->assertSame(
            '![big](Image skipped: exceeds size limit of 2 MB. Download the notebook to view the image.)',
            $result['cells'][0]['markdown_data']
        );
        $this->assertSame(
            'Image skipped: exceeds size limit of 2 MB. Download the notebook to view the full image.',
            $result['cells'][2]['output_text']
        );
    }

    public function testTextTruncationLimits(): void {
        $exactBytes = str_repeat('a', 5 * 1024);
        $overBytes = str_repeat('a', (5 * 1024) + 1);
        $exactLines = implode("\n", array_fill(0, 250, 'line'));
        $overLines = implode("\n", array_fill(0, 251, 'line'));
        $suffix = PHP_EOL . '...' . PHP_EOL . '[Output truncated: exceeds size or line limit. Download the notebook to view the full output.]';

        $notebook = [
            'cells' => [
                [
                    'cell_type' => 'code',
                    'id' => 'truncation-cell',
                    'source' => 'pass',
                    'outputs' => [
                        ['output_type' => 'stream', 'text' => $exactBytes],
                        ['output_type' => 'stream', 'text' => $overBytes],
                        ['output_type' => 'stream', 'text' => $exactLines],
                        ['output_type' => 'stream', 'text' => $overLines],
                    ],
                ],
            ],
        ];
        $path = FileUtils::joinPaths($this->tempDir, 'truncation.ipynb');
        file_put_contents($path, json_encode($notebook));

        $result = NotebookUtils::jupyterToSubmittyNotebook($path);

        $this->assertFalse($result['size_exceeded']);
        $this->assertSame(0, $result['skipped_content_count']);
        $this->assertSame(2, $result['skipped_output_count']);
        $this->assertSame($exactBytes, $result['cells'][1]['output_text']);
        $this->assertSame($exactBytes . $suffix, $result['cells'][2]['output_text']);
        $this->assertSame($exactLines, $result['cells'][3]['output_text']);
        $this->assertSame($exactLines . $suffix, $result['cells'][4]['output_text']);
    }
}
