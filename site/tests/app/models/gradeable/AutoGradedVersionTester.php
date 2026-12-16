<?php

declare(strict_types=1);

namespace tests\app\models\gradeable;

use app\libraries\Core;
use app\libraries\FileUtils;
use app\libraries\Utils;
use app\models\gradeable\AutoGradedVersion;
use app\models\gradeable\Gradeable;
use app\models\gradeable\GradedGradeable;
use app\models\gradeable\Submitter;
use tests\BaseUnitTest;

class AutoGradedVersionTester extends BaseUnitTest {
    /** @var string */
    private $course_path;
    /** @var Core&\PHPUnit\Framework\MockObject\MockObject */
    private $core;

    public function setUp(): void {
        $this->course_path = FileUtils::joinPaths(sys_get_temp_dir(), Utils::generateRandomString());
        FileUtils::createDir($this->course_path);
        $this->core = $this->createMockCore(['course_path' => $this->course_path]);
    }

    public function tearDown(): void {
        if (is_dir($this->course_path)) {
            FileUtils::recursiveRmdir($this->course_path);
        }
    }

    private function createVersion(int $version = 1): AutoGradedVersion {
        $gradeable = $this->createMockModel(Gradeable::class);
        $gradeable->method('getId')->willReturn('hw1');

        $submitter = $this->createMockModel(Submitter::class);
        $submitter->method('getId')->willReturn('student');

        $graded_gradeable = $this->createMockModel(GradedGradeable::class);
        $graded_gradeable->method('getGradeable')->willReturn($gradeable);
        $graded_gradeable->method('getSubmitter')->willReturn($submitter);

        return new AutoGradedVersion(
            $this->core,
            $graded_gradeable,
            [
                'version' => $version,
                'non_hidden_non_extra_credit' => 0,
                'non_hidden_extra_credit' => 0,
                'hidden_non_extra_credit' => 0,
                'hidden_extra_credit' => 0,
                'submission_time' => '2024-01-15 10:00:00-0500',
                'autograding_complete' => false,
            ]
        );
    }

    private function writeErrorFile(int $version, string $contents): void {
        $results_dir = FileUtils::joinPaths(
            $this->course_path,
            'results',
            'hw1',
            'student',
            (string) $version
        );
        if (!is_dir($results_dir)) {
            FileUtils::createDir($results_dir, true);
        }
        file_put_contents(FileUtils::joinPaths($results_dir, 'autograding_error.json'), $contents);
    }

    private function validPayload(array $overrides = []): array {
        return array_merge([
            'schema_version' => 1,
            'source' => 'worker',
            'error_type' => 'worker_crash',
            'message' => 'The autograder crashed while processing this submission. Please contact your instructor.',
            'detail' => 'ValueError: simulated crash',
            'timestamp' => '2026-12-16 12:00:00-0500',
            'job_id' => 'abc123',
        ], $overrides);
    }

    public function testMissingFileYieldsNull(): void {
        $version = $this->createVersion();
        $this->assertNull($version->getAutogradingError());
        $this->assertNull($version->getAutogradingErrorMessage());
        $this->assertNull($version->getAutogradingErrorDetail());
    }

    public function testValidPayloadIsReturned(): void {
        $payload = $this->validPayload();
        $this->writeErrorFile(1, json_encode($payload));

        $version = $this->createVersion();
        $this->assertSame($payload, $version->getAutogradingError());
        $this->assertSame($payload['message'], $version->getAutogradingErrorMessage());
        $this->assertSame($payload['detail'], $version->getAutogradingErrorDetail());
    }

    public function testInvalidJsonYieldsNull(): void {
        $this->writeErrorFile(1, '{not valid json');
        $version = $this->createVersion();
        $this->assertNull($version->getAutogradingError());
        $this->assertNull($version->getAutogradingErrorMessage());
    }

    public function testNonArrayJsonYieldsNull(): void {
        $this->writeErrorFile(1, '42');
        $version = $this->createVersion();
        $this->assertNull($version->getAutogradingError());
    }

    public function testMissingSchemaVersionYieldsNull(): void {
        $payload = $this->validPayload();
        unset($payload['schema_version']);
        $this->writeErrorFile(1, json_encode($payload));
        $this->assertNull($this->createVersion()->getAutogradingError());
    }

    public function testUnknownSchemaVersionYieldsNull(): void {
        foreach ([2, 99] as $schema_version) {
            $this->writeErrorFile(
                1,
                json_encode($this->validPayload(['schema_version' => $schema_version]))
            );
            $this->assertNull($this->createVersion()->getAutogradingError());
        }
    }

    public function testNonIntegerSchemaVersionYieldsNull(): void {
        $this->writeErrorFile(1, json_encode($this->validPayload(['schema_version' => '1'])));
        $this->assertNull($this->createVersion()->getAutogradingError());
    }

    public function testEmptyMessageYieldsNull(): void {
        foreach (['', '   '] as $message) {
            $this->writeErrorFile(1, json_encode($this->validPayload(['message' => $message])));
            $this->assertNull($this->createVersion()->getAutogradingError());
        }
    }

    public function testNonStringMessageYieldsNull(): void {
        $this->writeErrorFile(1, json_encode($this->validPayload(['message' => ['evil']])));
        $version = $this->createVersion();
        $this->assertNull($version->getAutogradingError());
        $this->assertNull($version->getAutogradingErrorMessage());
    }

    public function testAbsentDetailYieldsNullDetailButUsableMessage(): void {
        $payload = $this->validPayload();
        unset($payload['detail']);
        $this->writeErrorFile(1, json_encode($payload));
        $version = $this->createVersion();
        $this->assertSame($payload['message'], $version->getAutogradingErrorMessage());
        $this->assertNull($version->getAutogradingErrorDetail());
    }

    public function testNonStringDetailYieldsNullDetail(): void {
        $this->writeErrorFile(1, json_encode($this->validPayload(['detail' => ['x']])));
        $this->assertNull($this->createVersion()->getAutogradingErrorDetail());
    }

    public function testBlankDetailYieldsNullDetail(): void {
        foreach (['', '   '] as $detail) {
            $this->writeErrorFile(1, json_encode($this->validPayload(['detail' => $detail])));
            $this->assertNull($this->createVersion()->getAutogradingErrorDetail());
        }
    }

    public function testNonPositiveAndNonIntSchemaVersionsYieldNull(): void {
        foreach ([0, -1, true, 1.5] as $schema_version) {
            $this->writeErrorFile(
                1,
                json_encode($this->validPayload(['schema_version' => $schema_version]))
            );
            $this->assertNull($this->createVersion()->getAutogradingError());
        }
    }

    public function testErrorReportIsCachedPerVersionInstance(): void {
        $payload = $this->validPayload();
        $this->writeErrorFile(1, json_encode($payload));

        $version = $this->createVersion();
        $this->assertSame($payload['message'], $version->getAutogradingErrorMessage());

        // Removing the file after first read proves subsequent reads use the instance cache.
        unlink(
            FileUtils::joinPaths(
                $this->course_path,
                'results',
                'hw1',
                'student',
                '1',
                'autograding_error.json'
            )
        );
        $this->assertSame($payload['detail'], $version->getAutogradingErrorDetail());
        $this->assertSame($payload, $version->getAutogradingError());
    }

    public function testReadsOnlyThisVersionsDirectory(): void {
        $this->writeErrorFile(1, json_encode($this->validPayload()));
        $this->assertNull($this->createVersion(3)->getAutogradingError());

        $this->writeErrorFile(3, json_encode($this->validPayload(['error_type' => 'fetch_failure'])));
        $payload = $this->createVersion(3)->getAutogradingError();
        $this->assertNotNull($payload);
        $this->assertSame('fetch_failure', $payload['error_type']);
    }
}
