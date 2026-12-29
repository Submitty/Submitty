<?php

namespace app\controllers\admin;

use app\controllers\AbstractController;
use app\exceptions\FileWriteException;
use app\libraries\FileUtils;
use app\libraries\Utils;
use app\libraries\response\RedirectResponse;
use app\libraries\routers\AccessControl;
use app\libraries\response\MultiResponse;
use app\libraries\response\WebResponse;
use app\libraries\response\JsonResponse;
use Symfony\Component\Routing\Annotation\Route;

/**
 * Class AutogradingConfigController
 * @package app\controllers\admin
 */
#[AccessControl(role: "INSTRUCTOR")]
class AutogradingConfigController extends AbstractController {
    /**
     * @param string $g_id gradeable Id
     * @return MultiResponse
     */
    #[Route("/courses/{_semester}/{_course}/autograding_config", methods: ["GET"])]
    public function showConfig($g_id = '') {
        $target_dir = FileUtils::joinPaths($this->core->getConfig()->getCoursePath(), "config_upload");
        $all_files = FileUtils::getAllFiles($target_dir);
        $all_paths = [];
        foreach ($all_files as $file) {
            $all_paths[] = $file['path'];
        }
        $inuse_config = [];
        foreach ($this->core->getQueries()->getGradeableConfigs(null) as $gradeable) {
            foreach ($all_paths as $path) {
                if ($gradeable->getAutogradingConfigPath() === $path) {
                    $inuse_config[] = $path;
                }
            }
        }
        return MultiResponse::webOnlyResponse(
            new WebResponse(
                ['admin', 'Gradeable'],
                'uploadConfigForm',
                $target_dir,
                $all_files,
                $g_id,
                $inuse_config
            )
        );
    }

    /**
     * @param string $g_id gradeable Id
     */
    #[Route("/courses/{_semester}/{_course}/autograding_config/upload", methods: ["POST"])]
    public function uploadConfig($g_id = ''): MultiResponse {
        $redirect_url = empty($g_id) ? $this->core->buildCourseUrl((['autograding_config']))
            : $this->core->buildCourseUrl(['autograding_config']) . '?g_id=' . $g_id;
        $gradeable = $this->core->getQueries()->getGradeableConfig($g_id);

        if ($gradeable === null) {
            return new MultiResponse(
                JsonResponse::getErrorResponse('Gradeable not found'),
                null,
                new RedirectResponse($redirect_url)
            );
        }

        if (empty($_FILES) || !isset($_FILES['config_upload'])) {
            $msg = 'Upload failed: No file to upload';
            $this->core->addErrorMessage($msg);
            return new MultiResponse(
                JsonResponse::getErrorResponse($msg),
                null,
                new RedirectResponse($redirect_url)
            );
        }

        $upload = $_FILES['config_upload'];
        if (!isset($upload['tmp_name']) || $upload['tmp_name'] === "") {
            $msg = 'Upload failed: Empty tmp name for file';
            $this->core->addErrorMessage($msg);
            return new MultiResponse(
                JsonResponse::getErrorResponse($msg),
                null,
                new RedirectResponse($redirect_url)
            );
        }

        try {
            $target_dir = $this->createConfigDirectory();
        }
        catch (FileWriteException $e) {
            $msg = 'Upload failed: Could not create a directory for the upload';
            $this->core->addErrorMessage($msg);
            return new MultiResponse(
                JsonResponse::getErrorResponse($msg),
                null,
                new RedirectResponse($redirect_url)
            );
        }

        if (mime_content_type($upload["tmp_name"]) == "application/zip") {
            $zip = new \ZipArchive();
            $res = $zip->open($upload['tmp_name']);
            if ($res === true) {
                $extracted = @$zip->extractTo($target_dir);
                $zip->close();
                if (!$extracted) {
                    FileUtils::recursiveRmdir($target_dir);
                    $msg = 'Upload failed: Could not extract the zip';
                    $this->core->addErrorMessage($msg);
                    return new MultiResponse(
                        JsonResponse::getErrorResponse($msg),
                        null,
                        new RedirectResponse($redirect_url)
                    );
                }
                if (!$this->unwrapSingleConfigFolder($target_dir)) {
                    FileUtils::recursiveRmdir($target_dir);
                    $msg = 'Upload failed: Could not move the files out of the folder in the zip';
                    $this->core->addErrorMessage($msg);
                    return new MultiResponse(
                        JsonResponse::getErrorResponse($msg),
                        null,
                        new RedirectResponse($redirect_url)
                    );
                }
            }
            else {
                FileUtils::recursiveRmdir($target_dir);
                $error_message = ($res == 19) ? "Invalid or uninitialized Zip object" : $zip->getStatusString();
                $msg = "Upload failed: {$error_message}";
                $this->core->addErrorMessage($msg);
                return new MultiResponse(
                    JsonResponse::getErrorResponse($msg),
                    null,
                    new RedirectResponse($redirect_url)
                );
            }
        }
        else {
            if (!@copy($upload['tmp_name'], FileUtils::joinPaths($target_dir, $upload['name']))) {
                FileUtils::recursiveRmdir($target_dir);
                $msg = 'Upload failed: Could not copy file';
                $this->core->addErrorMessage($msg);
                return new MultiResponse(
                    JsonResponse::getErrorResponse($msg),
                    null,
                    new RedirectResponse($redirect_url)
                );
            }
        }
        $msg = 'Gradeable config uploaded';
        $this->core->addSuccessMessage($msg);
        return new MultiResponse(
            JsonResponse::getSuccessResponse([
                'config_path' => $target_dir
            ]),
            null,
            new RedirectResponse($redirect_url)
        );
    }

    /**
     * Zipping a folder puts its contents under one top-level folder, so if config.json is not at the
     * root of the extracted zip but inside that single folder, move the folder's contents up a level.
     *
     * @return bool false if a move failed, leaving the files split between the folder and the root
     */
    private function unwrapSingleConfigFolder(string $dir): bool {
        $entries = array_diff(scandir($dir), ['.', '..']);
        if (in_array('config.json', $entries, true)) {
            return true;
        }
        // Only the metadata macOS Finder adds, so no uploaded folder (such as .git) is deleted.
        $ignored = ['__macosx', '.ds_store'];
        $ignored_entries = array_filter($entries, fn ($entry) => in_array(strtolower($entry), $ignored, true));
        $entries = array_values(array_diff($entries, $ignored_entries));
        if (count($entries) !== 1) {
            return true;
        }
        $inner = FileUtils::joinPaths($dir, $entries[0]);
        if (is_link($inner) || !is_dir($inner) || !is_file(FileUtils::joinPaths($inner, 'config.json'))) {
            return true;
        }
        foreach ($ignored_entries as $entry) {
            $path = FileUtils::joinPaths($dir, $entry);
            if (is_dir($path) && !is_link($path)) {
                FileUtils::recursiveRmdir($path);
            }
            else {
                unlink($path);
            }
        }
        // Rename first so a child with the same name as the folder can't collide with it.
        $tmp = FileUtils::joinPaths($dir, '.unwrap_' . Utils::generateRandomString());
        if (!@rename($inner, $tmp)) {
            return false;
        }
        // Move config.json last: until it is at the root, the upload is rejected if selected.
        $moves = array_diff(scandir($tmp), ['.', '..', 'config.json']);
        $moves[] = 'config.json';
        foreach ($moves as $entry) {
            if (!@rename(FileUtils::joinPaths($tmp, $entry), FileUtils::joinPaths($dir, $entry))) {
                return false;
            }
        }
        return @rmdir($tmp);
    }

    /**
     * Generates a new configuration directory in the course's 'config_upload' directory.  The name for the new
     * directory starts at '1' with additional created directories being named incrementally.
     *
     * @return string The absolute path to/including the new directory
     * @throws FileWriteException if the directory cannot be created
     */
    public function createConfigDirectory(): string {
        $target_dir = FileUtils::joinPaths($this->core->getConfig()->getCoursePath(), "config_upload");
        $counter = count(scandir($target_dir)) - 1;
        $try_dir = FileUtils::joinPaths($target_dir, $counter);
        // mkdir fails if another upload created the directory first, so the one returned belongs to this request.
        $failures = 0;
        while (!@mkdir($try_dir)) {
            if (file_exists($try_dir)) {
                $counter++;
                $try_dir = FileUtils::joinPaths($target_dir, $counter);
            }
            elseif (++$failures >= 3) {
                throw new FileWriteException("Could not create a directory in {$target_dir}");
            }
        }
        return $try_dir;
    }

    /**
     * @param string $g_id gradeable Id
     * @return MultiResponse
     */
    #[Route("/courses/{_semester}/{_course}/autograding_config/rename", methods: ["POST"])]
    public function renameConfig($g_id = '') {
        $config_file_path = $_POST['curr_config_name'] ?? null;
        if ($config_file_path == null) {
            $this->core->addErrorMessage("Unable to find file");
        }
        elseif (strpos($config_file_path, FileUtils::joinPaths($this->core->getConfig()->getCoursePath(), "config_upload")) === false) {
            $this->core->addErrorMessage("This action can't be completed.");
        }
        else {
            $new_name = $_POST['new_config_name'] ?? "";
            if ($new_name === "") {
                $this->core->addErrorMessage("Could not rename upload because no name was entered.");
            }
            elseif (!ctype_alnum(str_replace(['_','-'], '', $new_name))) {
                $this->core->addErrorMessage("Name can only contain alphanumeric characters, dashes, and underscores.");
            }
            else {
                $new_dir = FileUtils::joinPaths(dirname($config_file_path, 1), $new_name);
                if (rename($config_file_path, $new_dir)) {
                    $this->core->addSuccessMessage("Successfully renamed file");
                }
                else {
                    $this->core->addErrorMessage("Directory already exist, please choose another name.");
                }
            }
        }
        $redirect_url = empty($g_id) ? $this->core->buildCourseUrl((['autograding_config']))
            : $this->core->buildCourseUrl(['autograding_config']) . '?g_id=' . $g_id;
        return MultiResponse::RedirectOnlyResponse(
            new RedirectResponse($redirect_url)
        );
    }

    #[Route("/courses/{_semester}/{_course}/autograding_config/download_zip", methods: ["POST"])]
    public function downloadConfigZip(): void {
        $config_dir = $_POST['curr_config_name'] ?? null;

        if ($config_dir === null) {
            $this->core->addErrorMessage("No configuration directory provided.");
            return;
        }

        $course = $this->core->getConfig()->getCourse();
        $config_name = basename($config_dir);
        $zip_filename = "{$course}_{$config_name}.zip";
        $zip_path = FileUtils::joinPaths(sys_get_temp_dir(), $zip_filename);

        $zip = new \ZipArchive();
        if ($zip->open($zip_path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            $this->core->addErrorMessage("Failed to create ZIP archive.");
            return;
        }

        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($config_dir, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY
        );

        $failed_files = [];

        foreach ($files as $file) {
            $file_path = $file->getRealPath();
            $relative_path = substr($file_path, strlen($config_dir) + 1);

            $result = $zip->addFile($file_path, $relative_path);
            if ($result !== true) {
                $failed_files[] = $relative_path;
            }
        }

        if (count($failed_files) > 0) {
            $this->core->addErrorMessage("Failed to add the following files to the ZIP:<br>" . implode('<br>', $failed_files));
            return;
        }

        $zip->close();

        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . $zip_filename . '"');
        header('Content-Length: ' . filesize($zip_path));
        if (readfile($zip_path) === false) {
            $this->core->addErrorMessage("Failed to read ZIP file for download.");
            return;
        }

        if (!unlink($zip_path)) {
            $this->core->addErrorMessage("Failed to delete temporary ZIP file.");
            return;
        }
    }

    /**
     * @param string $g_id gradeable Id
     * @return MultiResponse
     */
    #[Route("/courses/{_semester}/{_course}/autograding_config/delete", methods: ["POST"])]
    public function deleteConfig($g_id = '') {
        $config_path = $_POST['config_path'] ?? null;
        $in_use = false;
        foreach ($this->core->getQueries()->getGradeableConfigs(null) as $gradeable) {
            if ($gradeable->getAutogradingConfigPath() === $config_path) {
                $in_use = true;
                break;
            }
        }
        if ($config_path == null) {
            $this->core->addErrorMessage("Selecting config failed.");
        }
        elseif (strpos($config_path, FileUtils::joinPaths($this->core->getConfig()->getCoursePath(), "config_upload")) === false) {
            $this->core->addErrorMessage("This action can't be completed.");
        }
        elseif ($in_use) {
            $this->core->addErrorMessage("This config is currently in use.");
        }
        else {
            if (FileUtils::recursiveRmdir($config_path)) {
                $this->core->addSuccessMessage("The config folder has been successfully deleted");
            }
            else {
                $this->core->addErrorMessage("Deleting config failed.");
            }
        }
        $redirect_url = empty($g_id) ? $this->core->buildCourseUrl((['autograding_config']))
            : $this->core->buildCourseUrl(['autograding_config']) . '?g_id=' . $g_id;
        return MultiResponse::RedirectOnlyResponse(
            new RedirectResponse($redirect_url)
        );
    }

    /**
     * @param string|null $config_path
     * @return MultiResponse
     */
    #[Route("/courses/{_semester}/{_course}/autograding_config/usage", methods: ["GET"])]
    public function configUsedBy($config_path = null) {
        $config_path = urldecode($config_path);
        // Returns a list of gradeables that are using this config
        if ($config_path) {
            $inuse_config = [];
            foreach ($this->core->getQueries()->getGradeableConfigs(null) as $gradeable) {
                if ($gradeable->getAutogradingConfigPath() === $config_path) {
                    $inuse_config[] = $gradeable->getId();
                }
            }
            return MultiResponse::JsonOnlyResponse(
                JsonResponse::getSuccessResponse($inuse_config)
            );
        }
        return MultiResponse::JsonOnlyResponse(
            JsonResponse::getFailResponse("Config path can't be empty.")
        );
    }
}
