<?php

namespace app\controllers\course;

use app\controllers\AbstractController;
use app\controllers\MiscController;
use app\entities\course\CourseMaterialAccess;
use app\entities\course\CourseMaterialSection;
use app\libraries\CourseMaterialsUtils;
use app\libraries\DateUtils;
use app\libraries\FileUtils;
use app\libraries\response\JsonResponse;
use app\libraries\response\RedirectResponse;
use app\libraries\response\WebResponse;
use app\libraries\Utils;
use app\entities\course\CourseMaterial;
use app\repositories\course\CourseMaterialRepository;
use app\views\course\CourseMaterialsView;
use app\views\ErrorView;
use app\views\MiscView;
use Symfony\Component\Routing\Annotation\Route;
use app\libraries\routers\AccessControl;

const DIR = 2;

class CourseMaterialsController extends AbstractController {
    private const MAX_PATH_LENGTH = 255;
    private const DEFAULT_PRIORITY = 0.0;
    private const DEFAULT_HIDE_FROM_STUDENTS = false;
    private const DEFAULT_FUTURE_RELEASE_DATE = '9999-12-31 23:59:59';

    #[Route("/courses/{_semester}/{_course}/course_materials")]
    public function viewCourseMaterialsPage(): WebResponse {
        $repo = $this->core->getCourseEntityManager()->getRepository(CourseMaterial::class);
        /** @var CourseMaterialRepository $repo */
        $course_materials = $repo->getCourseMaterials();
        return new WebResponse(
            CourseMaterialsView::class,
            'listCourseMaterials',
            $course_materials
        );
    }

    #[Route("/courses/{_semester}/{_course}/course_material/{path}", requirements: ["path" => ".+"])]
    public function viewCourseMaterial(string $path) {
        $full_path = $this->core->getConfig()->getCoursePath() . "/uploads/course_materials/" . $path;
        $cm = $this->core->getCourseEntityManager()->getRepository(CourseMaterial::class)
            ->findOneBy(['path' => $full_path]);
        if ($cm === null || !$this->core->getAccess()->canI("path.read", ["dir" => "course_materials", "path" => $full_path])) {
            return new WebResponse(
                ErrorView::class,
                "errorPage",
                MiscController::GENERIC_NO_ACCESS_MSG
            );
        }
        if (!$this->core->getUser()->accessGrading()) {
            $access_failure = CourseMaterialsUtils::finalAccessCourseMaterialCheck($this->core, $cm);
            if ($access_failure) {
                return new WebResponse(
                    ErrorView::class,
                    "errorPage",
                    $access_failure
                );
            }
        }
        CourseMaterialsUtils::insertCourseMaterialAccess($this->core, $full_path);
        $file_name = basename($full_path);
        $corrected_name = pathinfo($full_path, PATHINFO_DIRNAME) . "/" .  $file_name;
        $mime_type = mime_content_type($corrected_name);
        $file_type = FileUtils::getContentType($file_name);
        $this->core->getOutput()->useHeader(false);
        $this->core->getOutput()->useFooter(false);

        if ($mime_type === "application/pdf" || (str_starts_with($mime_type, "image/") && $mime_type !== "image/svg+xml")) {
            header("Content-type: " . $mime_type);
            header('Content-Disposition: inline; filename="' . $file_name . '"');
            readfile($corrected_name);
            $this->core->getOutput()->renderString($full_path);
        }
        else {
            $contents = file_get_contents($corrected_name);
            return new WebResponse(
                MiscView::class,
                "displayFile",
                $contents
            );
        }
    }

    #[Route("/courses/{_semester}/{_course}/course_materials/view", methods: ["POST"])]
    public function markViewed(): JsonResponse {
        $ids = $_POST['ids'];
        if (!is_array($ids)) {
            $ids = [$ids];
        }
        $cms = $this->core->getCourseEntityManager()->getRepository(CourseMaterial::class)
            ->findBy(['id' => $ids]);
        foreach ($cms as $cm) {
            $cm_access = new CourseMaterialAccess($cm, $this->core->getUser()->getId(), $this->core->getDateTimeNow());
            $cm->addAccess($cm_access);
        }
        $this->core->getCourseEntityManager()->flush();
        return JsonResponse::getSuccessResponse();
    }

    #[Route("/courses/{_semester}/{_course}/course_materials/viewAll", methods: ["POST"])]
    public function setAllViewed(): JsonResponse {
        $cms = $this->core->getCourseEntityManager()->getRepository(CourseMaterial::class)
            ->findAll();
        foreach ($cms as $cm) {
            if ($cm->isHiddenFromStudents() || $cm->getReleaseDate() > $this->core->getDateTimeNow() || $cm->isDir()) {
                continue;
            }
            $cm_access = new CourseMaterialAccess($cm, $this->core->getUser()->getId(), $this->core->getDateTimeNow());
            $cm->addAccess($cm_access);
        }
        $this->core->getCourseEntityManager()->flush();
        return JsonResponse::getSuccessResponse();
    }

    #[AccessControl(role: "INSTRUCTOR")]
    #[Route("/courses/{_semester}/{_course}/course_materials/delete", methods: ["POST"])]
    public function deleteCourseMaterial($id) {
        $cm = $this->core->getCourseEntityManager()->getRepository(CourseMaterial::class)
            ->findOneBy(['id' => $id]);
        if ($cm === null) {
            $this->core->addErrorMessage("Failed to delete course material");
            return new RedirectResponse($this->core->buildCourseUrl(['course_materials']));
        }
        // security check
        $dir = "course_materials";
        $path = $this->core->getAccess()->resolveDirPath($dir, $cm->getPath());
        if ($path === false) {
            $message = "You do not have access to that page.";
            $this->core->addErrorMessage($message);
            return new RedirectResponse($this->core->buildCourseUrl(['course_materials']));
        }
        // check to prevent the deletion of course_materials folder
        if ($path === FileUtils::joinPaths($this->core->getConfig()->getCoursePath(), "uploads", "course_materials")) {
            $this->core->addErrorMessage(basename($path) . " can't be removed.");
            return new RedirectResponse($this->core->buildCourseUrl(['course_materials']));
        }
        if (!$this->core->getAccess()->canI("path.write", ["path" => $path, "dir" => $dir])) {
            $message = "You do not have access to that page.";
            $this->core->addErrorMessage($message);
            return new RedirectResponse($this->core->buildCourseUrl(['course_materials']));
        }

        if ($cm->getType() === DIR) {
            $all_files = $this->core->getCourseEntityManager()->getRepository(CourseMaterial::class)->findAll();
            // Directory-boundary check (path + '/') to avoid prefix collisions
            // to only remove DB entries that are the directory itself or descendants
            $normalized_path = rtrim($path, '/') . '/';

            foreach ($all_files as $file) {
                $file_dir = pathinfo($file->getPath(), PATHINFO_DIRNAME);

                if ($file->getPath() === $path || str_starts_with($file_dir . '/', $normalized_path)) {
                    $this->core->getCourseEntityManager()->remove($file);
                }
            }
        }
        else {
            $this->core->getCourseEntityManager()->remove($cm);
        }
        $success = false;
        if (is_dir($path)) {
            $success = FileUtils::recursiveRmdir($path);
        }
        else {
            $success = unlink($path);
        }

        $this->cleanupEmptyDirectoriesAfterDeletion($path);

        $this->core->getCourseEntityManager()->flush();
        if ($success) {
            $this->core->addSuccessMessage(basename($path) . " has been successfully removed.");
        }
        else {
            $this->core->addErrorMessage("Failed to remove " . basename($path));
        }

        return new RedirectResponse($this->core->buildCourseUrl(['course_materials']));
    }

    #[Route("/courses/{_semester}/{_course}/course_materials/download_zip")]
    public function downloadCourseMaterialZip($course_material_id) {
        $cm = $this->core->getCourseEntityManager()->getRepository(CourseMaterial::class)
            ->findOneBy(['id' => $course_material_id]);
        if ($cm === null) {
            $this->core->addErrorMessage("Invalid course material ID");
            return new RedirectResponse($this->core->buildCourseUrl(['course_materials']));
        }
        $root_path = $cm->getPath();
        $dir_name = explode("/", $root_path);
        $dir_name = array_pop($dir_name);

        // check if the user has access to course materials
        if (!$this->core->getAccess()->canI("path.read", ["dir" => 'course_materials', "path" => $root_path])) {
            $this->core->getOutput()->showError("You do not have access to this folder");
            return false;
        }

        $zip_file_name = preg_replace('/\s+/', '_', $dir_name) . ".zip";

        $isFolderEmptyForMe = true;
        // iterate over the files inside the requested directory
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root_path),
            \RecursiveIteratorIterator::LEAVES_ONLY
        );

        // create a new zipstream object
        $zip_stream = new \ZipStream\ZipStream(
            outputName: $zip_file_name,
            sendHttpHeaders: true,
            enableZip64: false,
        );

        foreach ($files as $name => $file) {
            if (!$file->isDir()) {
                $file_path = $file->getRealPath();
                $course_material = $this->core->getCourseEntityManager()->getRepository(CourseMaterial::class)
                    ->findOneBy(['path' => $file_path]);
                if ($course_material !== null) {
                    if (!$this->core->getUser()->accessGrading()) {
                        // only add the file if it's not hidden, the section of student is allowed and course material is released!
                        if (!$course_material->isHiddenFromStudents() && $course_material->isSectionAllowed($this->core->getUser()->getRegistrationSection()) && $course_material->getReleaseDate() < $this->core->getDateTimeNow()) {
                            $relativePath = substr($file_path, strlen($root_path) + 1);
                            $isFolderEmptyForMe = false;
                            $zip_stream->addFileFromPath($relativePath, $file_path);
                            $course_material_access = new CourseMaterialAccess($course_material, $this->core->getUser()->getId(), $this->core->getDateTimeNow());
                            $course_material->addAccess($course_material_access);
                        }
                    }
                    else {
                        // For graders and instructors, download the course-material unconditionally!
                        $relativePath = substr($file_path, strlen($root_path) + 1);
                        $isFolderEmptyForMe = false;
                        $zip_stream->addFileFromPath($relativePath, $file_path);
                        $course_material_access = new CourseMaterialAccess($course_material, $this->core->getUser()->getId(), $this->core->getDateTimeNow());
                        $course_material->addAccess($course_material_access);
                    }
                }
            }
        }

        // If the Course Material Folder Does not contain anything for current user display an error message.
        if ($isFolderEmptyForMe) {
            $this->core->getOutput()->showError("You do not have access to this folder");
            return false;
        }
        $this->core->getCourseEntityManager()->flush();
        $zip_stream->finish();
    }

    #[AccessControl(role: "INSTRUCTOR")]
    #[Route("/courses/{_semester}/{_course}/course_materials/release_all", methods: ["POST"])]
    public function setReleaseAll(): JsonResponse {
        $newdatetime = $_POST['newdatatime'];
        $newdatetime = htmlspecialchars($newdatetime);
        $new_date_time = DateUtils::parseDateTime($newdatetime, $this->core->getDateTimeNow()->getTimezone());

        $course_materials = $this->core->getCourseEntityManager()->getRepository(CourseMaterial::class)
            ->findAll();
        foreach ($course_materials as $course_material) {
            if (!$course_material->isDir()) {
                $course_material->setReleaseDate($new_date_time);
            }
        }
        $this->core->getCourseEntityManager()->flush();
        return JsonResponse::getSuccessResponse();
    }

    private function setFileTimeStamp(CourseMaterial $courseMaterial, array $courseMaterials, \DateTime $dateTime): void {
        if ($courseMaterial->isDir()) {
            foreach ($courseMaterials as $cm) {
                // Directory-boundary matching to avoid prefix collisions
                $normalized_main = rtrim($courseMaterial->getPath(), '/') . '/';

                if (str_starts_with($cm->getPath(), $normalized_main) && $cm->getPath() !== $courseMaterial->getPath()) {
                    $this->setFileTimeStamp($cm, $courseMaterials, $dateTime);
                }
            }
        }
        else {
            $courseMaterial->setReleaseDate($dateTime);
        }
    }

    #[AccessControl(role: "INSTRUCTOR")]
    #[Route("/courses/{_semester}/{_course}/course_materials/modify_timestamp")]
    public function modifyCourseMaterialsFileTimeStamp($newdatatime): JsonResponse {
        if (!isset($_POST['id'])) {
            return JsonResponse::getErrorResponse("You must specify an ID");
        }
        $id = $_POST['id'];

        if (!isset($newdatatime)) {
            $this->core->redirect($this->core->buildCourseUrl(['course_materials']));
        }

        $new_data_time = htmlspecialchars($newdatatime);
        $new_data_time = DateUtils::parseDateTime($new_data_time, $this->core->getDateTimeNow()->getTimezone());

        $has_error = false;
        $success = false;

        $courseMaterial = $this->core->getCourseEntityManager()->getRepository(CourseMaterial::class)
            ->findOneBy(['id' => $id]);
        $courseMaterials = $this->core->getCourseEntityManager()->getRepository(CourseMaterial::class)
            ->findAll();

        if ($courseMaterial === null || count($courseMaterials) === 0) {
            $has_error = true;
        }
        else {
            $this->setFileTimeStamp($courseMaterial, $courseMaterials, $new_data_time);
            $this->core->getCourseEntityManager()->flush();
        }

        if ($has_error) {
            return JsonResponse::getErrorResponse("Failed to find one of the course materials.");
        }
        return JsonResponse::getSuccessResponse("Time successfully set.");
    }

    private function recursiveEditFolder(array $course_materials, CourseMaterial $main_course_material): void {
        $main_path =  $main_course_material->getPath();

        foreach ($course_materials as $course_material) {
            $course_material_path = $course_material->getPath();
            // Normalize the main path to ensure an exact directory boundary when checking descendants
            $normalized_main = rtrim($main_path, '/') . '/';
            $is_descendant = str_starts_with($course_material_path, $normalized_main);

            if ($is_descendant) {
                $this->handleSectionLock($course_material, $_POST);
                $this->updateCourseMaterial($course_material, $_POST['hide_from_students'] ?? null, $_POST['sort_priority'] ?? null, $_POST['release_time'] ?? null);
            }
        }
    }

    #[AccessControl(role: "INSTRUCTOR")]
    #[Route("/courses/{_semester}/{_course}/course_materials/edit", methods: ["POST"])]
    public function ajaxEditCourseMaterialsFiles(bool $flush = true): JsonResponse {
        $id = $_POST['id'] ?? '';
        if ($id === '') {
            return JsonResponse::getErrorResponse("Id cannot be empty");
        }
        /** @var CourseMaterial $course_material */
        $course_material = $this->core->getCourseEntityManager()->getRepository(CourseMaterial::class)
            ->findOneBy(['id' => $id]);
        if ($course_material === null) {
            return JsonResponse::getErrorResponse("Course material not found");
        }
        if (!Utils::isSafeLink($_POST['link_url'] ?? '')) {
            return JsonResponse::getErrorResponse("Invalid url");
        }

        if ($course_material->isDir()) {
            if (isset($_POST['sort_priority'])) {
                $course_material->setPriority($_POST['sort_priority']);
                unset($_POST['sort_priority']);
            }
            if (
                (isset($_POST['sections_lock'])
                || isset($_POST['hide_from_students'])
                || isset($_POST['release_time']))
                && isset($_POST['folder_update'])
                && $_POST['folder_update'] === 'true'
            ) {
                $course_materials = $this->core->getCourseEntityManager()->getRepository(CourseMaterial::class)
                    ->findAll();
                $this->recursiveEditFolder($course_materials, $course_material);
            }
            $this->core->getCourseEntityManager()->flush();
            return JsonResponse::getSuccessResponse("Success");
        }

        $section_result = $this->handleSectionLock($course_material, $_POST);
        if (!$section_result['success']) {
            return JsonResponse::getErrorResponse($section_result['error']);
        }
        $this->updateCourseMaterial($course_material, $_POST['hide_from_students'] ?? null, $_POST['sort_priority'] ?? null, $_POST['release_time'] ?? null);
        $course_material->setLastEditBy($this->core->getUser()->getId());
        $course_material->setLastEditDate(DateUtils::parseDateTime($this->core->getDateTimeNow(), $this->core->getDateTimeNow()->getTimezone()));

        if (isset($_POST['file_path']) || isset($_POST['title'])) {
            $path = $course_material->getPath();
            $upload_path = FileUtils::joinPaths($this->core->getConfig()->getCoursePath(), "uploads", "course_materials");
            $requested_path = $_POST['file_path'] ?? '';

            if (strpos($requested_path, '/') === 0) {
                return JsonResponse::getErrorResponse("File paths cannot start with the root directory '/', use relative paths.");
            }
            if (strpos($requested_path, '.') !== false) {
                return JsonResponse::getErrorResponse("Directory paths cannot contain '.' character.");
            }
            $target_directory = FileUtils::joinPaths($upload_path, $requested_path);

            if (isset($_POST['title'])) {
                $file_name = $_POST['title'];

                if ($file_name === '') {
                    return JsonResponse::getErrorResponse("Filename cannot be empty.");
                }
                $new_file_path = FileUtils::joinPaths($target_directory, $file_name);
            }
            else {
                $file_name = basename($path);
                $new_file_path = FileUtils::joinPaths($target_directory, $file_name);
            }

            if ($path !== $new_file_path) {
                // Older links can have a path that leads to another directory
                if (!str_starts_with($path, $upload_path . '/') || in_array('..', explode('/', $path), true)) {
                    return JsonResponse::getErrorResponse("Only files in the course materials folder can be moved");
                }

                if (!FileUtils::ValidPath($new_file_path)) {
                    return JsonResponse::getErrorResponse("Invalid path or filename");
                }

                if (dirname($new_file_path) === $path) {
                    return JsonResponse::getErrorResponse("Cannot move a file into a directory with the same name as the file.");
                }

                if (($overflow = strlen($new_file_path) - self::MAX_PATH_LENGTH) > 0) {
                    return JsonResponse::getErrorResponse("The new path is too long. Please reduce it by {$overflow} characters.");
                }

                // Ensure target directory exists
                if (!is_dir($target_directory)) {
                    if (!FileUtils::createDir($target_directory, true)) {
                        return JsonResponse::getErrorResponse("Failed to create target directory");
                    }
                }
                $requested_path = explode("/", $requested_path);

                if (count($requested_path) > 0 && $requested_path[0] !== '') {
                    $requested_path_string = implode("/", $requested_path);
                    $full_dir_path = explode("/", $new_file_path);
                    array_pop($full_dir_path);
                    $full_dir_path = implode("/", $full_dir_path);

                    // Add new directory to database if new.
                    $dirs_to_make = [];
                    $this->addDirs($requested_path_string, $upload_path, $dirs_to_make);

                    if ($dirs_to_make != null) {
                        $new_paths = [];
                        foreach ($dirs_to_make as $dir) {
                            $cm = $this->core->getCourseEntityManager()->getRepository(CourseMaterial::class)->findOneBy(
                                ['path' => $dir]
                            );
                            if ($cm === null && !in_array($dir, $new_paths)) {
                                $course_material_dir = new CourseMaterial(
                                    2,
                                    $dir,
                                    $course_material->getReleaseDate(),
                                    $course_material->isHiddenFromStudents(),
                                    $course_material->getPriority(),
                                    null,
                                    null,
                                    $course_material->getUploadedBy(),
                                    $course_material->getUploadedDate(),
                                    null,
                                    null
                                );
                                $this->core->getCourseEntityManager()->persist($course_material_dir);
                                $all_sections = $course_material->getSections()->getValues();

                                if (count($all_sections) > 0) {
                                    foreach ($all_sections as $section) {
                                        $course_material_section = new CourseMaterialSection($section->getSectionID(), $course_material_dir);
                                        $course_material_dir->addSection($course_material_section);
                                    }
                                }
                                $new_paths[] = $dir;
                            }
                        }
                    }
                }
                $overwrite = false;
                if (isset($_POST['overwrite']) && $_POST['overwrite'] === 'true') {
                    $overwrite = true;
                }
                $dir = dirname($new_file_path);
                $clash_resolution = $this->resolveClashingMaterials($dir, [$file_name], $overwrite);

                if ($clash_resolution !== true) {
                    return JsonResponse::getErrorResponse(
                        'Name clash',
                        $clash_resolution
                    );
                }

                if (!rename($course_material->getPath(), $new_file_path)) {
                    return JsonResponse::getErrorResponse("Failure to rename filepath.");
                }
                $course_material->setPath($new_file_path);

                if (isset($_POST['original_title'])) {
                    $course_material->setTitle($_POST['original_title']);
                }

                // Clean up empty directories after moving the file
                try {
                    $this->cleanupEmptyDirectoriesAfterDeletion($path);
                }
                catch (\Exception $e) {
                    // Log the error but do not fail the operation
                    $this->core->addErrorMessage("Warning: Failed to cleanup empty directories: " . $e->getMessage());
                }
            }
        }


        if (isset($_POST['link_url']) && isset($_POST['title']) && $course_material->isLink()) {
            $course_material->setUrl($_POST['link_url']);
        }

        if ($flush) {
            $this->core->getCourseEntityManager()->flush();
        }

        return JsonResponse::getSuccessResponse("Successfully uploaded!");
    }

    #[AccessControl(role: "INSTRUCTOR")]
    #[Route("/courses/{_semester}/{_course}/course_materials/upload", methods: ["POST"])]
    public function ajaxUploadCourseMaterialsFiles(): JsonResponse {
        $details = [];
        $expand_zip = "";
        if (isset($_POST['expand_zip'])) {
            $expand_zip = $_POST['expand_zip'];
        }

        // Configure upload and requested paths
        $upload_path = FileUtils::joinPaths($this->core->getConfig()->getCoursePath(), "uploads", "course_materials");

        $path = $this->getRequestedPath($upload_path, $_POST['requested_path']);
        if ($path === null) {
            return JsonResponse::getErrorResponse("Invalid requested path");
        }
        if (strpos($path, '.') !== false) {
            return JsonResponse::getErrorResponse("Directory paths cannot contain '.' character.");
        }
        $details['path'][0] = $path;
        $requested_path = $details['path'][0];

        $overwrite_all = false;
        if (isset($_POST['overwrite_all']) && $_POST['overwrite_all'] === 'true') {
            $overwrite_all = true;
        }

        $n = strpos($requested_path, '..');
        if ($n !== false) {
            return JsonResponse::getErrorResponse("Invalid filepath.");
        }

        $title = null;
        if (isset($_POST['title'])) {
            $title = $_POST['title'];
        }

        $title_name = $title;
        if (isset($_POST['original_title'])) {
            $title_name = $_POST['original_title'];
        }
        $dirs_to_make = [];

        $url_url = null;
        if (isset($_POST['url_url'])) {
            if (!filter_var($_POST['url_url'], FILTER_VALIDATE_URL) || !Utils::isSafeLink($_POST['url_url'])) {
                return JsonResponse::getErrorResponse("Invalid url");
            }
            $url_url = $_POST['url_url'];
            if ($requested_path !== "") {
                $this->addDirs($requested_path, $upload_path, $dirs_to_make);
            }
        }

        if (isset($title) && isset($url_url)) {
            // The title is used as a file name, so it can't lead to another directory
            if (in_array($title, ['', '.', '..'], true) || str_contains($title, '/')) {
                return JsonResponse::getErrorResponse("Invalid title");
            }
            $details['type'][0] = CourseMaterial::LINK;
            $final_path = FileUtils::joinPaths($this->core->getConfig()->getCoursePath(), "uploads", "course_materials");
            if ($requested_path !== '') {
                $final_path = FileUtils::joinPaths($final_path, $requested_path);
                if (!FileUtils::createDir($final_path)) {
                    return JsonResponse::getErrorResponse("Failed to make path.");
                }
            }
            $file_name = $title;
            $clash_resolution = $this->resolveClashingMaterials($final_path, [$file_name], $overwrite_all);
            if ($clash_resolution !== true) {
                return JsonResponse::getErrorResponse(
                    'Name clash',
                    $clash_resolution
                );
            }
            $details['path'][0] = FileUtils::joinPaths($final_path, $file_name);

            if (($overflow = strlen($details['path'][0]) - self::MAX_PATH_LENGTH) > 0) {
                return JsonResponse::getErrorResponse("The path is too long. Please reduce it by {$overflow} characters.");
            }

            if (!FileUtils::writeFile($details['path'][0], "")) {
                return JsonResponse::getErrorResponse("Failure to write file");
            }
        }
        else {
            $uploaded_files = [];
            if (isset($_FILES["files1"])) {
                $uploaded_files[1] = $_FILES["files1"];
            }

            if (count($uploaded_files) === 0 && !(isset($url_url) && isset($title))) {
                return JsonResponse::getErrorResponse("No files were submitted.");
            }

            $status = FileUtils::validateUploadedFiles($_FILES["files1"]);
            if (array_key_exists("failed", $status)) {
                return JsonResponse::getErrorResponse("Failed to validate uploads " . $status['failed']);
            }

            $file_size = 0;
            foreach ($status as $stat) {
                $file_size += $stat['size'];
                if ($stat['success'] === false) {
                    return JsonResponse::getErrorResponse($stat['error']);
                }
                if (!$stat['is_zip'] && $stat['size'] === 0) {
                    return JsonResponse::getErrorResponse("The file \"{$stat['name']}\" is empty. Please check that you selected the correct file.");
                }
            }

            // Retrieve the max size allowed from the course config
            $max_size_mb = $this->core->getConfig()->getCourseMaterialFileUploadLimitMb();
            $max_size = $max_size_mb * 1024 * 1024;

            if ($file_size > $max_size) {
                return JsonResponse::getErrorResponse("File(s) uploaded too large. Maximum size is " . Utils::formatBytes("mb", $max_size)  . ". Uploaded file(s) was " . Utils::formatBytes("mb", $file_size, true) . ". Please contact the system administrator if you need to increase the upload limit.");
            }

            if (!FileUtils::createDir($upload_path)) {
                return JsonResponse::getErrorResponse("Failed to make image path.");
            }
            // create nested path
            if ($requested_path !== '') {
                $upload_nested_path = FileUtils::joinPaths($upload_path, $requested_path);
                if (!FileUtils::createDir($upload_nested_path, true)) {
                    return JsonResponse::getErrorResponse("Failed to make image path.");
                }
                $dirs_to_make = [];
                $this->addDirs($requested_path, $upload_path, $dirs_to_make);
                $upload_path = $upload_nested_path;
            }

            $count_item = count($status);
            if (isset($uploaded_files[1])) {
                $clash_resolution = $this->resolveClashingMaterials($upload_path, $uploaded_files[1]['name'], $overwrite_all);
                if ($clash_resolution !== true) {
                    return JsonResponse::getErrorResponse(
                        'Name clash',
                        $clash_resolution
                    );
                }
                $index = 0;
                for ($j = 0; $j < $count_item; $j++) {
                    if (is_uploaded_file($uploaded_files[1]["tmp_name"][$j])) {
                        $dst = FileUtils::joinPaths($upload_path, $uploaded_files[1]["name"][$j]);

                        if (strlen($dst) > self::MAX_PATH_LENGTH) {
                            return JsonResponse::getErrorResponse("Path cannot have a string length of more than " . self::MAX_PATH_LENGTH . " chars.");
                        }

                        $is_zip_file = false;

                        if (mime_content_type($uploaded_files[1]["tmp_name"][$j]) === "application/zip") {
                            if (FileUtils::checkFileInZipName($uploaded_files[1]["tmp_name"][$j]) === false) {
                                return JsonResponse::getErrorResponse("You may not use quotes, backslashes, or angle brackets in your filename for files inside " . $uploaded_files[1]['name'][$j] . ".");
                            }
                            $is_zip_file = true;
                        }
                        //cannot check if there are duplicates inside zip file, will overwrite
                        //it is convenient for bulk uploads
                        if ($expand_zip === 'on' && $is_zip_file === true) {
                            //get the file names inside the zip to write to the JSON file

                            $zip = new \ZipArchive();
                            $res = $zip->open($uploaded_files[1]["tmp_name"][$j]);

                            if (!$res) {
                                return JsonResponse::getErrorResponse("Failed to open zip archive");
                            }

                            $entries = [];
                            $disallowed_folders = [".svn", ".git", ".idea", "__macosx"];
                            $disallowed_files = ['.ds_store'];
                            $double_dot = ["../","..\\","/..","\\.."];
                            for ($i = 0; $i < $zip->numFiles; $i++) {
                                $entries[] = $zip->getNameIndex($i);
                                //check to ensure that entry name doesn't have ..
                                $dot_check = array_filter($double_dot, function ($dot) use ($entries) {
                                    if (strpos($entries[count($entries) - 1], $dot) !== false) {
                                        return true;
                                    }
                                    return false;
                                });
                                if (count($dot_check) !== 0) {
                                    return JsonResponse::getErrorResponse("Uploaded zip archive contains at least one file with invalid name.");
                                }
                            }
                            $entries = array_filter($entries, function ($entry) use ($disallowed_folders, $disallowed_files) {
                                $name = strtolower($entry);
                                foreach ($disallowed_folders as $folder) {
                                    if (str_starts_with($folder, $name)) {
                                        return false;
                                    }
                                }
                                if (substr($name, -1) !== '/') {
                                    foreach ($disallowed_files as $file) {
                                        if (basename($name) === $file) {
                                            return false;
                                        }
                                    }
                                }
                                return true;
                            });
                            $zfiles = array_filter($entries, function ($entry) {
                                return substr($entry, -1) !== '/';
                            });

                            $clash_resolution = $this->resolveClashingMaterials($upload_path, $zfiles, $overwrite_all);
                            if ($clash_resolution !== true) {
                                return JsonResponse::getErrorResponse(
                                    'Name clash',
                                    $clash_resolution
                                );
                            }

                            if (!$zip->extractTo($upload_path, $entries)) {
                                return JsonResponse::getErrorResponse('Failed to extract zip');
                            }

                            foreach ($zfiles as $zfile) {
                                $path = FileUtils::joinPaths($upload_path, $zfile);
                                $details['type'][$index] = CourseMaterial::FILE;
                                $details['path'][$index] = $path;
                                if ($dirs_to_make == null) {
                                    $dirs_to_make = [];
                                }
                                $dirs = explode('/', $zfile);
                                array_pop($dirs);
                                $j = count($dirs);
                                $count = count($dirs_to_make);
                                foreach ($dirs as $dir) {
                                    for ($i = $count; $i < $j + $count; $i++) {
                                        if (!isset($dirs_to_make[$i])) {
                                            $dirs_to_make[$i] = $upload_path . '/' . $dir;
                                        }
                                        else {
                                            $dirs_to_make[$i] .= '/' . $dir;
                                        }
                                    }
                                    $j--;
                                }
                                $index++;
                            }
                        }
                        else {
                            if (!@copy($uploaded_files[1]["tmp_name"][$j], $dst)) {
                                return JsonResponse::getErrorResponse("Failed to copy uploaded file {$uploaded_files[1]['name'][$j]} to current location.");
                            }
                            else {
                                $details['type'][$index] = CourseMaterial::FILE;
                                $details['path'][$index] = $dst;
                                $index++;
                            }
                        }
                    }
                    else {
                        return JsonResponse::getErrorResponse("The tmp file '{$uploaded_files[1]['name'][$j]}' was not properly uploaded.");
                    }
                    // Is this really an error we should fail on?
                    if (!@unlink($uploaded_files[1]["tmp_name"][$j])) {
                        return JsonResponse::getErrorResponse("Failed to delete the uploaded file {$uploaded_files[1]['name'][$j]} from temporary storage.");
                    }
                }
            }
        }

        if ($dirs_to_make != null) {
            $i = -1;
            $new_paths = [];
            foreach ($dirs_to_make as $dir) {
                $cm = $this->core->getCourseEntityManager()->getRepository(CourseMaterial::class)->findOneBy(
                    ['path' => $dir]
                );
                if ($cm === null && !in_array($dir, $new_paths)) {
                    $details['type'][$i] = CourseMaterial::DIR;
                    $details['path'][$i] = $dir;
                    $i--;
                    $new_paths[] = $dir;
                }
            }
        }

        foreach ($details['type'] as $key => $value) {
            $course_material = new CourseMaterial(
                $value,
                $details['path'][$key],
                new \DateTime(self::DEFAULT_FUTURE_RELEASE_DATE),
                self::DEFAULT_HIDE_FROM_STUDENTS,
                self::DEFAULT_PRIORITY,
                $value === CourseMaterial::LINK ? $url_url : null,
                $value === CourseMaterial::LINK ? $title_name : null,
                uploaded_by: $this->core->getUser()->getId(),
                uploaded_date: DateUtils::parseDateTime($this->core->getDateTimeNow(), $this->core->getDateTimeNow()->getTimezone()),
                last_edit_by: null,
                last_edit_date: null
            );
            $section_result = $this->handleSectionLock($course_material, $_POST);
            if (!$section_result['success']) {
                return JsonResponse::getErrorResponse($section_result['error']);
            }
            $this->updateCourseMaterial($course_material, $_POST['hide_from_students'] ?? null, $_POST['sort_priority'] ?? null, $_POST['release_time'] ?? null);
            $this->core->getCourseEntityManager()->persist($course_material);
        }
        $this->core->getCourseEntityManager()->flush();
        return JsonResponse::getSuccessResponse("Successfully uploaded!");
    }

    private function addDirs(string $requested_path, string $upload_path, array &$dirs_to_make): void {
        $dirs = explode('/', $requested_path);
        $j = count($dirs);
        foreach ($dirs as $dir) {
            for ($i = 0; $i < $j; $i++) {
                if (!isset($dirs_to_make[$i])) {
                    $dirs_to_make[$i] = $upload_path . '/' . $dir;
                }
                else {
                    $dirs_to_make[$i] .= '/' . $dir;
                }
            }
            $j--;
        }
    }

    /**
     * @return array<int, string>|bool true
     */
    private function resolveClashingMaterials(string $upload_path, array $file_names, bool $overwrite_all) {
        $prepend_path = function ($elem) use ($upload_path) {
            return FileUtils::joinPaths($upload_path, $elem);
        };
        $file_names = array_map($prepend_path, $file_names);
        $c_materials = $this->core->getCourseEntityManager()->getRepository(CourseMaterial::class)->
            findBy(['path' => $file_names]);
        $clashing_materials = [];
        foreach ($c_materials as $cm) {
            $clashing_materials[$cm->getId()] = $cm->getPath();
        }
        if ($clashing_materials !== []) {
            if ($overwrite_all) {
                $em = $this->core->getCourseEntityManager();
                foreach ($clashing_materials as $id => $path) {
                    $cm_ref = $em->getReference(CourseMaterial::class, $id);
                    $em->remove($cm_ref);
                    unlink($path);
                }
                $em->flush();
                return true;
            }
            return array_values($clashing_materials);
        }
        return true;
    }

    private function updateCourseMaterial(CourseMaterial $course_material, ?string $hide_from_students, ?string $sort_priority, ?string $release_time = null): void {
        // Update visibility
        if ($hide_from_students !== null) {
            $course_material->setHiddenFromStudents($hide_from_students === 'on');
        }

        // Update sorting priority
        if ($sort_priority !== null) {
            $course_material->setPriority((float) $sort_priority);
        }

        // Update release time if provided
        if ($release_time !== null && $release_time !== '') {
            $date_time = DateUtils::parseDateTime($release_time, $this->core->getDateTimeNow()->getTimezone());
            $course_material->setReleaseDate($date_time);
        }
    }

    /**
     * @param array<string, mixed> $post_data The POST data to process.
     * @return array{
     * 'success': bool,
     * 'error': string|null,
     * 'section_lock': bool,
     * 'sections': array<int, string>|null
     * }
     */
    private function handleSectionLock(CourseMaterial $course_material, array $post_data): array {
        // Default section lock to false
        $sections_lock = isset($post_data['sections_lock']) && $post_data['sections_lock'] === "true";
        $result = [
            'success' => true,
            'error' => null,
            'section_lock' => $sections_lock,
            'sections' => null
        ];

        // Handle sections if section lock is enabled
        if ($sections_lock) {
            // Handle sections from POST data
            if (isset($post_data['sections'])) {
                $sections = explode(",", $post_data['sections']);

                // If no sections are selected
                if (count($sections) === 0 || $sections[0] === '') {
                    $result['success'] = false;
                    $result['error'] = "Select at least one section";
                    return $result;
                }

                // Populate result with exploded sections
                $result['sections'] = $sections;

                // Handle section addition and removal with keeping, removing, and overall section sets
                $keep_ids = array_fill_keys($sections, true);
                $section_ids = array_fill_keys(array_map(fn($s) => $s->getSectionId(), $course_material->getSections()->toArray()), true);
                $partial_sections = isset($post_data['partial_sections']) ? array_fill_keys(explode(",", $post_data['partial_sections']), true) : [];

                // Add new sections to course material
                foreach ($sections as $section) {
                    if (!isset($section_ids[$section])) {
                        $course_material->addSection(new CourseMaterialSection($section, $course_material));
                    }
                }

                // Remove sections that are no longer valid
                foreach ($course_material->getSections() as $section) {
                    if (!isset($keep_ids[$section->getSectionId()]) && !isset($partial_sections[$section->getSectionId()])) {
                        $course_material->removeSection($section);
                    }
                }
            }
        }
        else {
            // If section lock is disabled, clear all sections
            $course_material->getSections()->clear();
        }

        return $result;
    }

    /**
     * Cleans up empty directories after a file or directory deletion.
     * This method handles the removal of empty parent directories and updates the database accordingly.
     *
     * @param string $deleted_path The path that was deleted
     */
    private function cleanupEmptyDirectoriesAfterDeletion(string $deleted_path): void {
        $base_path = FileUtils::joinPaths($this->core->getConfig()->getCoursePath(), "uploads", "course_materials");

        // Delete the topmost parent folder that's empty (contains no files)
        if (pathinfo($deleted_path, PATHINFO_DIRNAME) !== $base_path) {
            $empty_folders = [];
            FileUtils::getTopEmptyDir($deleted_path, $base_path, $empty_folders);

            if (count($empty_folders) > 0) {
                $empty_path = $empty_folders[0];
                FileUtils::recursiveRmdir($empty_path);

                // Remove database entries for the empty folders
                $all_files = $this->core->getCourseEntityManager()->getRepository(CourseMaterial::class)->findAll();
                $normalized_empty = rtrim($empty_path, '/') . '/';

                foreach ($all_files as $file) {
                    // Ensure only exact or descendant paths are removed (avoid prefix collisions)
                    if ($file->getPath() === $empty_path || str_starts_with($file->getPath(), $normalized_empty)) {
                        $this->core->getCourseEntityManager()->remove($file);
                    }
                }
            }
        }
    }

    /**
     * Helper function to get the requested path.
     *
     * @param string $upload_path The path to the upload directory.
     * @param string|null $path The requested path from the POST data.
     * @return string|null
     */
    private function getRequestedPath(string $upload_path, string|null $path) {
        $requested_path = "";
        if (isset($path) && $path !== "") {
            $requested_path = $path;
            $tmp_path = $upload_path . "/" . $requested_path;
            $dirs = explode("/", $tmp_path);
            for ($i = 1; $i < count($dirs); $i++) {
                if ($dirs[$i] === "") {
                    return null;
                }
            }
        }
        return $requested_path;
    }
}
