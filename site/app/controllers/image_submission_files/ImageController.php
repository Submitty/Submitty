<?php

namespace app\controllers\image_submission_files;

use app\libraries\Core;
use app\controllers\AbstractController;
use app\libraries\FileUtils;
use app\libraries\PdfAnnotationFiles;
use app\libraries\response\JsonResponse;
use Symfony\Component\Routing\Annotation\Route;
use app\models\User;
use app\models\gradeable\Gradeable;
use app\models\gradeable\GradedGradeable;

class ImageController extends AbstractController {
    public function __construct(Core $core) {
        parent::__construct($core);
    }

    // also update in PDFController.php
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

    /**
     * Load annotation JSON data for a given file path from the annotation directory
     * @param string $annotation_dir The directory containing annotation files
     * @param string $file_path The file path to generate MD5 hash for matching
     * @param int|false|null $latest_timestamp Reference to track latest modification time (optional)
     * @return array<mixed> Array of annotation JSONs keyed by grader_id
     */
    private function loadAnnotationJsons(string $annotation_dir, string $file_path, &$latest_timestamp = null): array {
        $annotation_jsons = [];
        $file_path_md5 = md5($file_path);

        if (is_dir($annotation_dir)) {
            $dir_iter = new \FilesystemIterator($annotation_dir);
            foreach ($dir_iter as $annotation_file) {
                if (explode('_', $annotation_file->getFilename())[0] === $file_path_md5) {
                    $file_contents = file_get_contents($annotation_file->getPathname());
                    $annotation_decoded = json_decode($file_contents, true);
                    if ($annotation_decoded !== null) {
                        $grader_id = $annotation_decoded["grader_id"];
                        $annotation_jsons[$grader_id] = json_encode($annotation_decoded['annotations']);

                        // Track latest timestamp if requested
                        if ($latest_timestamp !== null && $latest_timestamp < $annotation_file->getMTime()) {
                            $latest_timestamp = $annotation_file->getMTime();
                        }
                    }
                }
            }
        }

        return $annotation_jsons;
    }

    private function getStudentGradeable(Gradeable $gradeable): GradedGradeable|false {
        $id = $this->core->getUser()->getId();
        if ($gradeable->isTeamAssignment()) {
            $team = $this->core->getQueries()->getTeamByGradeableAndUser($gradeable->getId(), $id);
            if ($team === null) {
                return false;
            }
            $id = $team->getId();
        }
        return $this->tryGetGradedGradeable($gradeable, $id, false);
    }

    /** @return array{version: int, name: string, real_path: string}|null */
    private function resolvePdfPage(GradedGradeable $graded_gradeable, string $reference, bool $as_grader): ?array {
        $page = PdfAnnotationFiles::parsePage($reference);
        if ($page === null) {
            return null;
        }
        $gradeable = $graded_gradeable->getGradeable();
        $auto_graded = $graded_gradeable->getAutoGradedGradeable();
        if (!$as_grader && !PdfAnnotationFiles::canViewFeedback($graded_gradeable, $page['version'])) {
            return null;
        }
        $version = $auto_graded->getAutoGradedVersionInstance($page['version']);
        foreach ($version?->getFiles()['submissions'] ?? [] as $file) {
            if (PdfAnnotationFiles::isPdf($file['name']) && hash('sha256', $file['relative_name']) === $page['pdf']) {
                if ($as_grader && !PdfAnnotationFiles::canAnnotate($this->core, $graded_gradeable, $file['name'])) {
                    return null;
                }
                $storage_dir = PdfAnnotationFiles::getStorageDirectory(
                    $this->core->getConfig()->getCoursePath(),
                    $gradeable->getId(),
                    $graded_gradeable->getSubmitter()->getId(),
                    $page['version']
                );
                $output_dir = PdfAnnotationFiles::getOutputDirectory($storage_dir, $file['relative_name']);
                $real_path = FileUtils::joinPaths($output_dir, $page['name']);
                if (is_file($real_path) && !is_link($real_path)) {
                    return ['version' => $page['version'], 'name' => $page['name'], 'real_path' => $real_path];
                }
                return null;
            }
        }
        return null;
    }

    private function getPdfPageUrl(string $gradeable_id, string $path, ?string $anon_id = null): string {
        return $this->core->buildCourseUrl(['gradeable', $gradeable_id, 'img', 'pdf-page'])
            . '?' . http_build_query(['path' => $path, 'anon_id' => $anon_id]);
    }

    #[Route("/courses/{_semester}/{_course}/gradeable/{gradeable_id}/img/pdf-page", methods: ["GET"])]
    public function showPdfPage(string $gradeable_id, string $path, ?string $anon_id = null): void {
        $this->core->getOutput()->useHeader(false);
        $this->core->getOutput()->useFooter(false);
        $gradeable = $this->tryGetGradeable($gradeable_id, false);
        if ($gradeable === false) {
            http_response_code(404);
            return;
        }
        if ($anon_id === null) {
            $graded_gradeable = $this->getStudentGradeable($gradeable);
        }
        else {
            $id = $this->core->getQueries()->getSubmitterIdFromAnonId($anon_id, $gradeable_id);
            $graded_gradeable = is_string($id) ? $this->tryGetGradedGradeable($gradeable, $id, false) : false;
        }
        $page = $graded_gradeable === false ? null : $this->resolvePdfPage($graded_gradeable, $path, $anon_id !== null);
        if ($page === null) {
            http_response_code(404);
            return;
        }
        header('Content-Type: image/jpeg');
        header('Cache-Control: no-store');
        readfile($page['real_path']);
    }

    #[Route("/courses/{_semester}/{_course}/gradeable/{gradeable_id}/img")]
    public function showStudentImg(string $gradeable_id, string $filename, string $path, string $anon_path): JsonResponse {
        $id = $this->core->getUser()->getId();
        $gradeable = $this->tryGetGradeable($gradeable_id);
        if ($gradeable === false) {
            return JsonResponse::getErrorResponse('Could not get gradeable');
        }
        if (str_starts_with($path, PdfAnnotationFiles::DIRECTORY . '/')) {
            $graded_gradeable = $this->getStudentGradeable($gradeable);
            $page = $graded_gradeable === false ? null : $this->resolvePdfPage($graded_gradeable, $path, false);
            if ($page === null) {
                return JsonResponse::getFailResponse('Annotated page could not be found');
            }
            $id = $graded_gradeable->getSubmitter()->getId();
            $annotation_dir = FileUtils::joinPaths($this->core->getConfig()->getCoursePath(), 'annotations', $gradeable_id, $id, $page['version']);
            return JsonResponse::getSuccessResponse([
                'image_url' => $this->getPdfPageUrl($gradeable_id, $path),
                'filename' => $page['name'],
                'annotations' => $this->loadAnnotationJsons($annotation_dir, $path),
                'gradeable_id' => $gradeable_id,
                'user_id' => $id,
            ]);
        }
        if ($gradeable->isTeamAssignment()) {
            $id = $this->core->getQueries()->getTeamByGradeableAndUser($gradeable_id, $id)->getId();
        }
        $submitter = $this->core->getQueries()->getSubmitterById($id);
        $graded_gradeable = $this->core->getQueries()->getGradedGradeableForSubmitter($gradeable, $submitter);
        $active_version = $graded_gradeable->getAutoGradedGradeable()->getActiveVersion();

        $annotation_path = FileUtils::joinPaths($this->core->getConfig()->getCoursePath(), 'annotations', $gradeable_id, $id, $active_version);
        $annotation_jsons = $this->loadAnnotationJsons($annotation_path, $path);

        // Label each grader's annotations with their abbreviated name (e.g. "Alice S."). Anyone without grading
        // access is left unnamed. Sorted by grader ID so the order stays the same, and the IDs themselves are
        // not sent to the student.
        ksort($annotation_jsons);
        $annotations = [];
        $unnamed_count = 0;
        foreach ($annotation_jsons as $grader_id => $annotation_json) {
            $grader = $this->core->getQueries()->getUserById((string) $grader_id);
            if ($grader !== null && $grader->accessGrading()) {
                $label = $grader->getDisplayAbbreviatedName();
            }
            else {
                $label = 'Grader ' . (++$unnamed_count);
            }
            $annotations[] = ['label' => $label, 'annotations' => $annotation_json];
        }

        // Construct the image URL for display_file endpoint
        $image_url = $this->core->buildCourseUrl(['display_file']) .
            '?dir=submissions_processed' .
            '&file=' . urlencode($filename) .
            '&path=' . urlencode($path) .
            '&ta_grading=true' .
            '&view_annotated_file=true';

        return JsonResponse::getSuccessResponse([
            'image_url' => $image_url,
            'filename' => $filename,
            'annotations' => $annotations,
            'gradeable_id' => $gradeable_id,
            'user_id' => $id
        ]);
    }

    #[Route(path: "/courses/{_semester}/{_course}/gradeable/{gradeable_id}/grading/img", methods: ["POST"])]
    public function showGraderImageEmbedded(string $gradeable_id): void {
        // User can be a team
        $anon_id = $_POST['user_id'] ?? '';
        $filename = $_POST['filename'] ?? '';
        $file_path = $_POST['file_path'] ?? '';
        if (!is_string($anon_id) || !is_string($filename) || !is_string($file_path)) {
            $this->core->getOutput()->renderJsonFail('The image file could not be found');
            return;
        }
        $filename = html_entity_decode($filename);
        // this file_path is assumed to be an anonymous path
        $file_path = urldecode($file_path);

        $id = $this->core->getQueries()->getSubmitterIdFromAnonId($anon_id, $gradeable_id);

        $gradeable = $this->tryGetGradeable($gradeable_id);
        if ($gradeable === false || !is_string($id)) {
            $this->core->getOutput()->renderJsonFail('Could not get gradeable');
            return;
        }

        $graded_gradeable = $this->tryGetGradedGradeable($gradeable, $id);
        if ($graded_gradeable === false) {
            $this->core->getOutput()->renderJsonFail('Could not get graded gradeable');
            return;
        }

        if (!$this->core->getAccess()->canI("grading.electronic.grade", ["gradeable" => $gradeable, "graded_gradeable" => $graded_gradeable])) {
            $this->core->getOutput()->renderJsonFail('You do not have permission to grade this student');
            return;
        }

        if (str_starts_with($file_path, PdfAnnotationFiles::DIRECTORY . '/')) {
            $page = $this->resolvePdfPage($graded_gradeable, $file_path, true);
            if ($page === null) {
                $this->core->getOutput()->renderJsonFail('The image file could not be found');
                return;
            }
            $annotation_dir = FileUtils::joinPaths($this->core->getConfig()->getCoursePath(), 'annotations', $gradeable_id, $id, $page['version']);
            $annotations = $this->loadAnnotationJsons($annotation_dir, $file_path);
            $image_url = $this->getPdfPageUrl($gradeable_id, $file_path, $anon_id);
            $this->core->getOutput()->renderOutput(['Image'], 'showImageEmbedded', $gradeable_id, $id, $page['name'], $file_path, $file_path, $file_path, $annotations, false, false, $image_url);
            return;
        }

        $real_path = $this->getSubmittedFilePath($file_path, $id, true);
        if (!FileUtils::isInSubmitterDirectory($real_path, $this->core->getConfig()->getCoursePath(), $gradeable_id, $id)) {
            $this->core->getOutput()->renderJsonFail('The image file could not be found');
            return;
        }

        // We've already verified that we can grade this assignment.  We just check to see if this a peer grader
        // to determine if we should show a button to download the image.
        $is_peer_grader = $this->core->getUser()->getGroup() === User::GROUP_STUDENT && $gradeable->hasPeerComponent();

        $active_version = $graded_gradeable->getAutoGradedGradeable()->getActiveVersion();
        $annotation_dir = FileUtils::joinPaths($this->core->getConfig()->getCoursePath(), 'annotations', $gradeable_id, $id, $active_version);
        $annotation_jsons = $this->loadAnnotationJsons($annotation_dir, $file_path);

        $this->core->getOutput()->renderOutput(['Image'], 'showImageEmbedded', $gradeable_id, $id, $filename, $file_path, $file_path, $file_path, $annotation_jsons, false, $is_peer_grader);
    }

    #[Route("/courses/{_semester}/{_course}/gradeable/{gradeable_id}/img/{target_dir}", methods: ["POST"])]
    public function saveImageAnnotation(string $gradeable_id, string $target_dir): JsonResponse {
        // Save image annotations similar to PDF annotations
        $grader_id = $this->core->getUser()->getId();
        $course_path = $this->core->getConfig()->getCoursePath();
        $user_id = $_POST['user_id'] ?? null;
        $filename = $_POST['filename'] ?? null;
        $file_path = $_POST['file_path'] ?? null;
        $annotations = $_POST['annotations'] ?? '[]';

        if (!is_string($user_id) || !is_string($filename) || !is_string($file_path) || !is_string($annotations)) {
            return JsonResponse::getErrorResponse('Missing required parameters');
        }

        $gradeable = $this->tryGetGradeable($gradeable_id);
        if ($gradeable === false) {
            return JsonResponse::getErrorResponse('Could not get gradeable');
        }

        $graded_gradeable = $this->tryGetGradedGradeable($gradeable, $user_id);
        if ($graded_gradeable === false) {
            return JsonResponse::getErrorResponse('Could not get graded gradeable');
        }

        // Leaving the target_dir parameter gives us flexibility in the future, but it is currently only allowed to
        // ever have one value ("annotations").
        if ($target_dir !== 'annotations') {
            return JsonResponse::getErrorResponse("Invalid target directory $target_dir");
        }

        if (!$this->core->getAccess()->canI("grading.electronic.grade", ["gradeable" => $gradeable, "graded_gradeable" => $graded_gradeable])) {
            return JsonResponse::getErrorResponse('You do not have permission to grade this student');
        }

        $active_version = $graded_gradeable->getAutoGradedGradeable()->getActiveVersion();

        if (str_starts_with($file_path, PdfAnnotationFiles::DIRECTORY . '/')) {
            $page = $this->resolvePdfPage($graded_gradeable, $file_path, true);
            if ($page === null || !$this->core->checkCsrfToken()) {
                return JsonResponse::getFailResponse('The image file could not be found or annotated');
            }
            $active_version = $page['version'];
        }

        $annotation_gradeable_path = FileUtils::joinPaths($course_path, $target_dir, $gradeable_id);
        if (!is_dir($annotation_gradeable_path) && !FileUtils::createDir($annotation_gradeable_path)) {
            return JsonResponse::getErrorResponse('Creating annotation gradeable folder failed');
        }
        $annotation_user_path = FileUtils::joinPaths($annotation_gradeable_path, $user_id);
        if (!is_dir($annotation_user_path) && !FileUtils::createDir($annotation_user_path)) {
            return JsonResponse::getErrorResponse('Creating annotation user folder failed');
        }
        $annotation_version_path = FileUtils::joinPaths($annotation_user_path, $active_version);
        if (!is_dir($annotation_version_path) && !FileUtils::createDir($annotation_version_path)) {
            return JsonResponse::getErrorResponse('Creating annotation version folder failed');
        }

        $decoded_annotations = json_decode($annotations, true) ?? [];
        $annotation_file_path = FileUtils::joinPaths($annotation_version_path, md5($file_path) . "_" . $grader_id . '.json');

        // Check if annotations have no markers (empty annotations)
        $has_markers = isset($decoded_annotations['markers']) && is_array($decoded_annotations['markers']) && count($decoded_annotations['markers']) > 0;

        if (!$has_markers) {
            // No markers found - delete the annotation file if it exists
            if (file_exists($annotation_file_path)) {
                if (unlink($annotation_file_path)) {
                    return JsonResponse::getSuccessResponse('Empty annotation removed successfully!');
                }
                else {
                    return JsonResponse::getErrorResponse('Failed to remove empty annotation file');
                }
            }
            // File doesn't exist and there are no markers - nothing to do
            return JsonResponse::getSuccessResponse('No annotations to save');
        }

        // Has markers - save the annotation file
        $annotation_body = [
            'file_path' => $file_path,
            'grader_id' => $grader_id,
            'annotations' => $decoded_annotations
        ];

        $annotation_json = json_encode($annotation_body);

        if (file_put_contents($annotation_file_path, $annotation_json) === false) {
            return JsonResponse::getErrorResponse('Failed to save annotation file');
        }

        // Annotation added or updated, and the student hasn't seen it yet
        $ta_graded_gradeable = $graded_gradeable->getOrCreateTaGradedGradeable();
        $ta_graded_gradeable->resetUserViewedDate();
        // save this change to the database
        $this->core->getQueries()->saveTaGradedGradeable($ta_graded_gradeable);
        $submitter = $ta_graded_gradeable->getGradedGradeable()->getSubmitter();
        if ($submitter->isTeam()) {
            $this->core->getQueries()->clearTeamViewedTime($submitter->getId());
        }

        return JsonResponse::getSuccessResponse('Image annotation saved successfully!');
    }
}
