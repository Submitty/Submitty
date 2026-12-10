<?php

namespace app\controllers\image_submission_files;

use app\libraries\Core;
use app\controllers\AbstractController;
use app\libraries\FileUtils;
use app\libraries\PdfAnnotationFiles;
use app\libraries\response\JsonResponse;
use Symfony\Component\Routing\Annotation\Route;

class PDFController extends AbstractController {
    private const MAX_PENDING_PDF_CONVERSIONS = 2;
    public function __construct(Core $core) {
        parent::__construct($core);
    }

    #[Route("/courses/{_semester}/{_course}/gradeable/{gradeable_id}/grading/pdf/pages", methods: ["POST"])]
    public function splitSubmissionPdf(string $gradeable_id): JsonResponse {
        $anon_id = $_POST['user_id'] ?? '';
        $relative_pdf = $_POST['relative_path'] ?? '';
        $version = filter_var($_POST['version'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $start = filter_var($_POST['start'] ?? false, FILTER_VALIDATE_BOOL);
        if (
            !$this->core->checkCsrfToken() || !$this->core->getUser()->accessGrading()
            || !is_string($anon_id) || $anon_id === '' || !is_string($relative_pdf) || $version === false
        ) {
            return JsonResponse::getFailResponse('Cannot split this PDF');
        }

        $gradeable = $this->tryGetGradeable($gradeable_id, false);
        if ($gradeable === false) {
            return JsonResponse::getFailResponse('Cannot split this PDF');
        }
        $submitter_id = $this->core->getQueries()->getSubmitterIdFromAnonId($anon_id, $gradeable_id);
        if (!is_string($submitter_id)) {
            return JsonResponse::getFailResponse('Cannot split this PDF');
        }
        $graded_gradeable = $this->tryGetGradedGradeable($gradeable, $submitter_id, false);
        if ($graded_gradeable === false || !PdfAnnotationFiles::canAnnotate($this->core, $graded_gradeable, basename($relative_pdf))) {
            return JsonResponse::getFailResponse('Cannot split this PDF');
        }

        $submission_version = $graded_gradeable->getAutoGradedGradeable()->getAutoGradedVersionInstance($version);
        $config = $this->core->getConfig();
        $course_path = $config->getCoursePath();
        $submission_dir = realpath(FileUtils::joinPaths($course_path, 'submissions', $gradeable_id, $submitter_id, $version));
        $pdf_path = false;
        foreach ($submission_version?->getFiles()['submissions'] ?? [] as $file) {
            if ($file['relative_name'] === $relative_pdf && PdfAnnotationFiles::isPdf($file['name'])) {
                $pdf_path = realpath($file['path']);
                break;
            }
        }
        if (
            $submission_dir === false || $pdf_path === false || !is_file($pdf_path)
            || !str_starts_with($pdf_path, $submission_dir . DIRECTORY_SEPARATOR)
        ) {
            return JsonResponse::getFailResponse('Submitted PDF could not be found');
        }

        $staging_dir = FileUtils::joinPaths($course_path, 'submissions_processed');
        $processed_dir = FileUtils::joinPaths($staging_dir, $gradeable_id, $submitter_id, $version);
        $output_dir = PdfAnnotationFiles::getOutputDirectory($processed_dir, $relative_pdf);
        $queue_dir = FileUtils::joinPaths($config->getSubmittyPath(), 'daemon_job_queue');
        $job_path = FileUtils::joinPaths($queue_dir, 'pdf_annotation_' . hash('sha256', $output_dir) . '.json');
        $pending = is_file($job_path);
        $pages = PdfAnnotationFiles::getPages($processed_dir, $version, $relative_pdf);
        if ($pages !== []) {
            return JsonResponse::getSuccessResponse(['pages' => $pages]);
        }
        if ($pending) {
            return JsonResponse::getSuccessResponse(['pages' => []]);
        }
        if (!$start) {
            return JsonResponse::getFailResponse('Could not split this PDF. Check that it opens. Large or complex PDFs may exceed conversion limits.');
        }

        // The daemon watches only the queue directory itself, so stage job JSON in a subdirectory.
        $queue_staging = FileUtils::joinPaths($queue_dir, '.staging');
        if (!is_dir($queue_staging) && !@mkdir($queue_staging, 0700) && !is_dir($queue_staging)) {
            return JsonResponse::getErrorResponse('Could not start PDF conversion');
        }
        $queue_lock = @fopen(FileUtils::joinPaths($queue_staging, 'pdf_queue.lock'), 'c');
        if ($queue_lock === false) {
            return JsonResponse::getErrorResponse('Could not start PDF conversion');
        }
        $temp_path = false;
        try {
            if (!flock($queue_lock, LOCK_EX)) {
                return JsonResponse::getErrorResponse('Could not start PDF conversion');
            }
            clearstatcache(true, $job_path);
            if (is_file($job_path) || is_dir($output_dir)) {
                return JsonResponse::getSuccessResponse(['pages' => []]);
            }
            // The daemon keeps the original job file until the job finishes, so this counts running jobs too.
            $pending_jobs = glob(FileUtils::joinPaths($queue_dir, 'pdf_annotation_*.json'));
            if ($pending_jobs === false) {
                return JsonResponse::getErrorResponse('Could not start PDF conversion');
            }
            if (count($pending_jobs) >= self::MAX_PENDING_PDF_CONVERSIONS) {
                return JsonResponse::getFailResponse('PDF conversion is busy. Try again in a moment.');
            }
            $temp_path = tempnam($queue_staging, 'pdf_');
            if ($temp_path === false) {
                return JsonResponse::getErrorResponse('Could not start PDF conversion');
            }
            $job = [
                'job' => 'GeneratePdfAnnotationPages',
                'pdf_file_path' => $pdf_path,
                'output_dir' => $output_dir,
                'staging_dir' => $staging_dir,
            ];
            // Moving from the unwatched staging directory publishes only complete JSON.
            if (
                !FileUtils::writeJsonFile($temp_path, $job) || !chmod($temp_path, 0644)
                || !@rename($temp_path, $job_path)
            ) {
                return JsonResponse::getErrorResponse('Could not start PDF conversion');
            }
            $temp_path = false;
        }
        finally {
            if ($temp_path !== false) {
                unlink($temp_path);
            }
            fclose($queue_lock);
        }
        return JsonResponse::getSuccessResponse(['pages' => []]);
    }

    // also update in ImageController.php
    /**
     * If $real is false, given the real file path and the gradeable id,
     * returns the anonymous file path to the submitted file, which contains
     * the student's anonymous id. If $real is true, given the anonymous path
     * and the student's id, returns the real file path to the submitted file.
     * @param string $file_path the path to the submission file
     * @param string $id
     * - if $real is false, the gradeable id of the submitted file we're getting the path of
     * - if $real is true, the user id of the user whose submitted file we are finding the path of
     * @param bool $real whether the output string should be the real or anonymous file path
     * @return string
     */
    public function getSubmittedFilePath(string $file_path, string $id, bool $real): string {
        $path = "";
        $file_path_parts = explode("/", $file_path);

        if ($real && str_contains($file_path, "..")) {
            return "INVALID FILE PATH";
        }

        for ($index = 1; $index < count($file_path_parts); $index++) {
            if ($index === 9) {
                if ($real) {
                    $path .= "/" . $id;
                }
                else {
                    $user_id = $file_path_parts[$index];
                    $anon_ids = $this->core->getQueries()->getSubmitterIdFromAnonId($user_id, $id);
                    $path .= "/" . (empty($anon_ids) ? $user_id : $anon_ids[$user_id]);
                }
            }
            else {
                $path = $path . "/" . $file_path_parts[$index];
            }
        }
        return $path;
    }

    #[Route("/courses/{_semester}/{_course}/gradeable/{gradeable_id}/grading/pdf", methods: ["POST"])]
    public function showGraderPDFEmbedded(string $gradeable_id) {
        // User can be a team
        $id = $_POST['user_id'] ?? null;
        $filename = $_POST['filename'] ?? null;
        $page_num = $_POST['page_num'] ?? null;
        // Explicit boolean parsing for is_anon
        $is_anon = filter_var($_POST['is_anon'] ?? false, FILTER_VALIDATE_BOOL);
        $filename = html_entity_decode($filename);
        $file_path = urldecode($_POST['file_path']);

        if ($is_anon) {
            $id = $this->core->getQueries()->getSubmitterIdFromAnonId($id, $gradeable_id);
        }

        $gradeable = $this->tryGetGradeable($gradeable_id);
        if ($gradeable === false) {
            return JsonResponse::getErrorResponse('Could not get gradeable');
        }

        $graded_gradeable = $this->tryGetGradedGradeable($gradeable, $id);
        if ($graded_gradeable === false) {
            return JsonResponse::getErrorResponse('Could not get graded gradeable');
        }

        if (!$this->core->getAccess()->canI("grading.electronic.grade", ["gradeable" => $gradeable, "graded_gradeable" => $graded_gradeable])) {
            return JsonResponse::getErrorResponse('You do not have permission to grade this student');
        }

        $real_path = $is_anon ? $this->getSubmittedFilePath($file_path, $id, true) : $file_path;
        if (!FileUtils::isInSubmitterDirectory($real_path, $this->core->getConfig()->getCoursePath(), $gradeable_id, $id)) {
            return JsonResponse::getErrorResponse('The PDF file could not be found');
        }

        $this->core->getOutput()->renderOutput(['PDF'], 'showPDFEmbedded', $gradeable_id, $id, $filename, $file_path, $page_num, false);
    }
}
