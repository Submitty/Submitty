<?php

namespace tests\app\controllers\admin;

use app\controllers\admin\AutogradingConfigController;
use app\exceptions\FileWriteException;
use app\libraries\FileUtils;
use app\libraries\Utils;
use app\models\gradeable\Gradeable;
use tests\BaseUnitTest;

class AutogradingConfigControllerTester extends BaseUnitTest {
    use \phpmock\phpunit\PHPMock;

    private string $course_path;
    private string $upload_dir;
    private AutogradingConfigController $controller;

    public static function setUpBeforeClass(): void {
        self::defineFunctionMock('app\\controllers\\admin', 'mkdir');
    }

    public function setUp(): void {
        $this->course_path = FileUtils::joinPaths(sys_get_temp_dir(), Utils::generateRandomString());
        $this->upload_dir = FileUtils::joinPaths($this->course_path, 'config_upload');
        FileUtils::createDir($this->upload_dir, true);
        $core = $this->createMockCore(
            ['course_path' => $this->course_path],
            [],
            ['getGradeableConfig' => $this->createMock(Gradeable::class)]
        );
        $this->controller = new AutogradingConfigController($core);
    }

    public function tearDown(): void {
        FileUtils::recursiveRmdir($this->course_path);
        $_FILES = [];
    }

    /**
     * @param array<string, string> $entries zip entry name => contents, a trailing slash marks a directory
     * @return array<string, mixed> the JSON response
     */
    private function postZip(array $entries): array {
        $zip_path = FileUtils::joinPaths($this->course_path, 'upload.zip');
        $zip = new \ZipArchive();
        $zip->open($zip_path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        foreach ($entries as $name => $contents) {
            if (str_ends_with($name, '/')) {
                $zip->addEmptyDir($name);
            }
            else {
                $zip->addFromString($name, $contents);
            }
        }
        $zip->close();
        $_FILES['config_upload'] = ['name' => 'upload.zip', 'tmp_name' => $zip_path];
        return $this->controller->uploadConfig('hw1')->json_response->json;
    }

    /**
     * @param array<string, string> $entries zip entry name => contents, a trailing slash marks a directory
     */
    private function uploadZip(array $entries): string {
        $json = $this->postZip($entries);
        $this->assertSame('success', $json['status']);
        return $json['data']['config_path'];
    }

    /**
     * @return string[]
     */
    private function listDir(string $dir): array {
        return array_values(array_diff(scandir($dir), ['.', '..']));
    }

    public function testZipWithConfigAtRoot(): void {
        $path = $this->uploadZip([
            'config.json' => '{}',
            'provided_code/' => '',
            'provided_code/main.cpp' => 'int main() {}',
        ]);
        $this->assertSame(['config.json', 'provided_code'], $this->listDir($path));
    }

    public function testZipWithConfigInsideSingleFolder(): void {
        $path = $this->uploadZip([
            'hw1/' => '',
            'hw1/config.json' => '{}',
            'hw1/provided_code/' => '',
            'hw1/provided_code/main.cpp' => 'int main() {}',
            'hw1/test_output/' => '',
            'hw1/test_output/out.txt' => 'out',
        ]);
        $this->assertSame(['config.json', 'provided_code', 'test_output'], $this->listDir($path));
        $this->assertSame('{}', file_get_contents(FileUtils::joinPaths($path, 'config.json')));
        $this->assertFileExists(FileUtils::joinPaths($path, 'test_output', 'out.txt'));
    }

    public function testZipFromMacFinderIgnoresMetadata(): void {
        $path = $this->uploadZip([
            'hw1/config.json' => '{}',
            'hw1/.DS_Store' => '',
            'hw1/test_input/in.txt' => 'in',
            '__MACOSX/hw1/._config.json' => '',
            '.DS_Store' => '',
        ]);
        $this->assertSame(['.DS_Store', 'config.json', 'test_input'], $this->listDir($path));
    }

    public function testZipWithFolderNamedLikeParent(): void {
        $path = $this->uploadZip([
            'hw1/config.json' => '{}',
            'hw1/hw1/notes.txt' => 'notes',
        ]);
        $this->assertSame(['config.json', 'hw1'], $this->listDir($path));
        $this->assertFileExists(FileUtils::joinPaths($path, 'hw1', 'notes.txt'));
    }

    public function testZipWithoutConfigIsLeftAsIs(): void {
        $path = $this->uploadZip([
            'hw1/main.cpp' => 'int main() {}',
        ]);
        $this->assertSame(['hw1'], $this->listDir($path));
    }

    public function testZipWithSeveralFoldersIsLeftAsIs(): void {
        $path = $this->uploadZip([
            'a/config.json' => '{}',
            'b/config.json' => '{}',
        ]);
        $this->assertSame(['a', 'b'], $this->listDir($path));
    }

    public function testZipWithOtherTopLevelFolderIsLeftAsIs(): void {
        $path = $this->uploadZip([
            'hw1/config.json' => '{}',
            '.idea/workspace.xml' => '<project/>',
        ]);
        $this->assertSame(['.idea', 'hw1'], $this->listDir($path));
    }

    public function testZipThatFailsToExtractIsRejected(): void {
        // hw1/a is a file, so hw1/a/b.txt cannot be written after hw1/config.json has been.
        $json = $this->postZip([
            'hw1/config.json' => '{}',
            'hw1/a' => 'file',
            'hw1/a/b.txt' => 'text',
        ]);
        $this->assertSame('error', $json['status']);
        $this->assertSame('Upload failed: Could not extract the zip', $json['message']);
        $this->assertSame([], $this->listDir($this->upload_dir));
    }

    public function testUnwrapReportsFailedMove(): void {
        $dir = FileUtils::joinPaths($this->upload_dir, '1');
        $locked = FileUtils::joinPaths($dir, 'hw1', 'test_input');
        FileUtils::createDir($locked, true);
        file_put_contents(FileUtils::joinPaths($dir, 'hw1', 'config.json'), '{}');
        // A directory without write permission cannot be moved to a new parent.
        chmod($locked, 0555);
        $unwrap = new \ReflectionMethod(AutogradingConfigController::class, 'unwrapSingleConfigFolder');
        try {
            $this->assertFalse($unwrap->invoke($this->controller, $dir));
            // config.json moves last, so a partial move never looks like a complete config.
            $this->assertFileDoesNotExist(FileUtils::joinPaths($dir, 'config.json'));
        }
        finally {
            foreach (glob(FileUtils::joinPaths($dir, '.unwrap_*', 'test_input')) as $path) {
                chmod($path, 0755);
            }
        }
    }

    public function testCreateConfigDirectorySkipsDirectoryTakenByAnotherUpload(): void {
        $other_upload = FileUtils::joinPaths($this->upload_dir, '1', 'config.json');
        $mkdir = $this->getFunctionMock('app\\controllers\\admin', 'mkdir');
        $mkdir->expects($this->exactly(2))->willReturnCallback(function (string $dir) use ($other_upload): bool {
            if (!file_exists($other_upload)) {
                // Another upload creates the directory between this request choosing it and creating it.
                \mkdir($dir);
                file_put_contents($other_upload, '{}');
                return false;
            }
            return \mkdir($dir);
        });

        $path = $this->controller->createConfigDirectory();
        $this->assertSame(FileUtils::joinPaths($this->upload_dir, '2'), $path);
        $this->assertSame([], $this->listDir($path));
        $this->assertSame(['config.json'], $this->listDir(dirname($other_upload)));
    }

    public function testCreateConfigDirectoryRetriesDirectoryRemovedAfterFailedMkdir(): void {
        $calls = 0;
        $mkdir = $this->getFunctionMock('app\\controllers\\admin', 'mkdir');
        $mkdir->expects($this->exactly(2))->willReturnCallback(function (string $dir) use (&$calls): bool {
            // The first attempt fails, but the directory is gone by the time the failure is checked.
            return $calls++ > 0 && \mkdir($dir);
        });

        $path = $this->controller->createConfigDirectory();
        $this->assertSame(FileUtils::joinPaths($this->upload_dir, '1'), $path);
        $this->assertDirectoryExists($path);
    }

    public function testCreateConfigDirectoryThrowsWhenItCannotCreate(): void {
        $mkdir = $this->getFunctionMock('app\\controllers\\admin', 'mkdir');
        $mkdir->expects($this->exactly(3))->willReturn(false);

        $this->expectException(FileWriteException::class);
        $this->controller->createConfigDirectory();
    }

    public function testUploadReportsDirectoryThatCannotBeCreated(): void {
        $mkdir = $this->getFunctionMock('app\\controllers\\admin', 'mkdir');
        $mkdir->expects($this->exactly(3))->willReturn(false);

        $json = $this->postZip(['config.json' => '{}']);
        $this->assertSame('error', $json['status']);
        $this->assertSame('Upload failed: Could not create a directory for the upload', $json['message']);
    }

    public function testSingleConfigFileUpload(): void {
        $file = FileUtils::joinPaths($this->course_path, 'tmp_upload');
        file_put_contents($file, '{"testcases": []}');
        $_FILES['config_upload'] = ['name' => 'config.json', 'tmp_name' => $file];
        $response = $this->controller->uploadConfig('hw1');
        $path = $response->json_response->json['data']['config_path'];
        $this->assertSame(['config.json'], $this->listDir($path));
    }
}
