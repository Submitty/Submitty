<?php

namespace app\libraries;

use app\exceptions\FileReadException;

/**
 * Class FileUtils
 *
 * Contains various useful functions for interacting with files and directories.
 */
class FileUtils {
    const IGNORE_FOLDERS = [".svn", ".git", ".idea", "__macosx"];
    const IGNORE_FILES = ['.ds_store'];
    const ALLOWED_IMAGE_TYPES = ['jpg', 'jpeg', 'png', 'gif'];
    // also update in 'file-utils.ts'
    const SUBMISSION_META_FILES = ['.submit.notebook', '.submit.timestamp', '.submit.VCS_CHECKOUT',
    '.user_assignment_access.json', '.bulk_upload_data.json'];
    // Kept from peer graders and blind limited access graders, since they can record who submitted
    const BLIND_GRADER_HIDDEN_FILES = [...self::SUBMISSION_META_FILES, 'queue_file.json', 'user_assignment_settings.json'];

    /**
     * Return all files from a given directory.  All subdirectories
     * are an array pointing to their files (and additional
     * subdirectories pointing to their files, so on and so forth). If
     * passed a file, the function will not return anything. If the
     * $flatten flag is true, any subdirectory arrays are flattened to
     * just be elements of the directory array with they key being
     * {subdirectory}/{entry} giving a one-dimensional array.
     *
     * @param string $dir
     * @param array  $skip_files
     * @param bool   $flatten
     * @return array
     */
    public static function getAllFiles(string $dir, array $skip_files = [], bool $flatten = false): array {
        $skip_files = array_map(function ($str) {
            return strtolower($str);
        }, $skip_files);

        // we ignore these files and folders as they're "junk" folders that are
        // not really useful in the context of our application that potentially
        // would just add a ton of additional files we wouldn't want or use
        $disallowed_folders = FileUtils::IGNORE_FOLDERS;
        $disallowed_files = array_merge(FileUtils::IGNORE_FILES, $skip_files);

        // Return an array of all discovered files
        $return = [];

        if (is_dir($dir)) {
            foreach (new \FilesystemIterator($dir) as $file) {
                /** @var \SplFileInfo $file */
                if ($file->isLink()) {
                    continue;
                }
                $entry = $file->getFilename();
                $path = FileUtils::joinPaths($dir, $entry);
                // recurse into subdirectories
                if (is_dir($path) && !in_array(strtolower($entry), $disallowed_folders)) {
                    $temp = FileUtils::getAllFiles($path, $skip_files, $flatten);
                    if ($flatten) {
                        foreach ($temp as $file => $details) {
                            $details['relative_name'] = $entry . "/" . $details['relative_name'];
                            $return[$entry . "/" . $file] = $details;
                        }
                    }
                    else {
                        $return[$entry] = ['files' => $temp, 'path' => $path];
                    }
                }
                elseif (is_file($path) && !in_array(strtolower($entry), $disallowed_files)) {
                    // add file to array
                    $return[$entry] = [
                        'name' => $entry,
                        'path' => $path,
                        'size' => $file->getSize(),
                        'relative_name' => $entry
                    ];
                }
            }
            ksort($return);
        }

        return $return;
    }

    /**
     * Recursively goes through a directory deleting everything in it before deleting the folder itself. Returns
     * true if successful, false otherwise.
     *
     * @param string $dir
     * @return bool
     */
    public static function recursiveRmdir(string $dir): bool {
        if (is_dir($dir)) {
            $objects = scandir($dir);
            foreach ($objects as $object) {
                if ($object != "." && $object != "..") {
                    if (is_dir($dir . "/" . $object)) {
                        if (!FileUtils::recursiveRmdir($dir . "/" . $object)) {
                            return false;
                        }
                    }
                    else {
                        if (!unlink($dir . "/" . $object)) {
                            return false;
                        }
                    }
                }
            }
            rmdir($dir);
        }
        return true;
    }

    /**
     * Copies all image files from a source folder ($src) and each of its
     * subfolders to a flattened destination folder ($dst), making all
     * filenames lowercase, ignoring subfolders that match our IGNORE_FOLDERS
     *
     * Ex:
     *  src/
     *   image.jpg
     *   sub/
     *     image_2.jpg
     *  dest/
     *   image.jpg
     *   image_2.jpg
     *
     * @param string $src
     * @param string $dst
     */
    public static function recursiveFlattenImageCopy(string $src, string $dst): void {
        foreach (new \FilesystemIterator($src) as $iter) {
            /** @var \SplFileInfo $iter */
            if ($iter->isFile()) {
                if (FileUtils::isValidImage($iter->getPathname())) {
                    copy($iter->getPathname(), FileUtils::joinPaths($dst, strtolower($iter->getFilename())));
                }
            }
            elseif ($iter->isDir()) {
                if (in_array(strtolower($iter->getFilename()), FileUtils::IGNORE_FOLDERS)) {
                    continue;
                }
                FileUtils::recursiveFlattenImageCopy($iter->getPathname(), $dst);
            }
        }
    }

    /**
     * Given a directory, gets the path of all files in that directory and its
     * subdirectories (recursively), trimming the first $path_length characters
     * off the string.
     */
    public static function getAllFilesTrimSearchPath(string $search_path, int $path_length): array {
        return array_map(function ($entry) use ($path_length) {
            return substr($entry['path'], $path_length, strlen($entry['path']) - $path_length);
        }, array_values(FileUtils::getAllFiles($search_path, [], true)));
    }

    /**
     * Remove all files inside of a dir, but leave the directory
     *
     * @param string $dir
     */
    public static function emptyDir($dir) {
        if (is_dir($dir)) {
            $objects = scandir($dir);
            foreach ($objects as $object) {
                if ($object != "." && $object != "..") {
                    if (filetype($dir . "/" . $object) == "dir") {
                        FileUtils::recursiveRmdir($dir . "/" . $object);
                    }
                    else {
                        unlink($dir . "/" . $object);
                    }
                }
            }
        }
    }

    /**
     * checks to see if directory is empty, if so return true
     */
    public static function isEmptyDir(string $dir): bool {
        if ($handle = opendir($dir)) {
            while (false !== ($file = readdir($handle))) {
                if ($file != '.' && $file != '..') {
                    closedir($handle);
                    return false;
                }
            }
            closedir($handle);
        }
        return true;
    }

    /**
     * Create a directory if it doesn't already exist. If it's a file, delete the file, and then try to create
     * directory. Additionally, we can specify a certain mode for the directory as well as if we should recursively
     * create any folders specified in $dir if they don't all exist. The mkdir function takes into account the
     * umask setting of your computer (which by default would be something like 022). However, we set it such that
     * if we specify a mode, then we turn off the umask while we create the folder before reenabling it so we have
     * absolute power for it without having to worry about umasks (and can actually make a folder 0777 if we so
     * wanted).
     *
     * @param string $dir
     * @param int    $mode
     * @param bool   $recursive
     *
     * @return bool
     */
    public static function createDir($dir, $recursive = false, $mode = null): bool {
        $return = true;
        if (!is_dir($dir)) {
            if (file_exists($dir)) {
                unlink($dir);
            }
            // Umask gets applied to the mode when creating a folder, so we have to turn it off
            $umask = null;
            if ($mode !== null) {
                $umask = umask(0000);
            }
            $return = @mkdir($dir, $mode !== null ? $mode : 0777, $recursive);
            if ($mode !== null) {
                umask($umask);
            }
        }
        return $return;
    }

    /**
     * @param string $path
     * @param int $mode
     *
     * @return bool
     */
    public static function recursiveChmod($path, $mode) {
        $dir = new \FilesystemIterator($path);
        $files = [];
        foreach ($dir as $item) {
            if ($item->isDir()) {
                static::recursiveChmod($item->getPathname(), $mode);
            }
            $files[] = $item->getPathname();
        }

        $return = true;
        foreach ($files as $file) {
            $return = $return && chmod($file, $mode);
        }
        return $return;
    }

    /**
     * Given a path, return all directories in an array that are contained in that path, ignoring several
     * known names that are used for VCS, OS, or IDE systems that we can safely ignore.
     *
     * @param string $path
     *
     * @return array
     */
    public static function getAllDirs($path) {
        $disallowed_folders = [".", "..", ".svn", ".git", ".idea", "__macosx"];
        $return = [];
        if (is_dir($path)) {
            if ($handle = opendir($path)) {
                while (false !== ($entry = readdir($handle))) {
                    $file = "{$path}/{$entry}";
                    if (is_dir($file) && !in_array(strtolower($entry), $disallowed_folders)) {
                        $return[] = $entry;
                    }
                }
            }
        }
        sort($return);
        return $return;
    }

    /**
     * Given a filename, load the file and then parse it as a json file, creating an associative array if
     * possible. For any loaded file, we perform a bit of regex that attempts to remove the comma on the last
     * element of any list if it exists
     *
     * @param string $filename
     *
     * @return array|boolean
     */
    public static function readJsonFile($filename) {
        if (!is_file($filename)) {
            return false;
        }
        $json = json_decode(Utils::removeTrailingCommas(file_get_contents($filename)), true);
        if ($json === null) {
            return false;
        }
        return $json;
    }

    public static function encodeJson($data) {
        return json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Given some data, encode it as pretty printed JSON and write it to a file.
     *
     * @param string $filename filename to write data to
     * @param mixed  $data JSON data to write to the file
     * @return bool
     */
    public static function writeJsonFile(string $filename, $data): bool {
        $data = FileUtils::encodeJson($data);
        if ($data === false) {
            return false;
        }
        return static::writeFile($filename, $data);
    }

    /**
     * Given some data, write it to a file.
     * @param string $filename
     * @param mixed  $data
     * @return bool
     */
    public static function writeFile(string $filename, $data): bool {
        if (file_exists($filename) && !is_writable($filename)) {
            return false;
        }
        return file_put_contents($filename, $data) !== false;
    }

    /**
     * Given a filename of a zip, open the zip, and then read in each entry in the zip, getting its size
     * and then returning that to the user. If the file is not a zip, then the returned size should be 0.
     *
     * @param string $filename
     *
     * @return int
     */
    public static function getZipSize(string $filename): int {
        $size = 0;
        $zip = new \ZipArchive();
        $res = $zip->open($filename);
        if ($res === true) {
            for ($i = 0; $i < $zip->count(); $i++) {
                $size += $zip->statIndex($i)['size'];
            }
            $zip->close();
        }
        return $size;
    }

    public static function validateZipFileSize(string $filename): bool {
        $zip = new \ZipArchive();
        $res = $zip->open($filename);
        if ($res !== true) {
            return false; // not a valid zip file
        }
        for ($i = 0; $i < $zip->count(); $i++) {
            $stream = $zip->getStream($zip->getNameIndex($i));
            if ($stream === false) {
                return false;
            }
            $size = 0;
            $max_size = $zip->statIndex($i)['size'];
            while (!feof($stream)) {
                $size += strlen(fread($stream, 8192));
                if ($size > $max_size) {
                    fclose($stream);
                    return false; // early exit if size exceeds max size
                }
            }
            fclose($stream);
        }
        return true;
    }

    /**
     * @param string $zipname
     * @return bool
     */
    public static function checkFileInZipName(string $zipname): bool {
        $zip = new \ZipArchive();
        $res = $zip->open($zipname);
        if ($res === true) {
            for ($i = 0; $i < $zip->count(); $i++) {
                $fname = $zip->statIndex($i)['name'];
                if (FileUtils::isValidFileName($fname) === false) {
                    return false;
                }
            }
        }
        return true;
    }

    /**
     * Given a string filename, checks the string for any quotes, brackets or slashes, returning
     * false if any of them are found within the string.
     *
     * @param string $filename
     * @return bool
     */
    public static function isValidFileName($filename) {
        if (!is_string($filename) || $filename === '') {
            return false;
        }
        else {
            foreach (str_split($filename) as $char) {
                if (
                    $char == "'"
                    || $char == '"'
                    || $char == "\\"
                    || $char == "<"
                    || $char == ">"
                ) {
                    return false;
                }
            }
            if (str_starts_with($filename, "/")) {
                return false;
            }
            foreach (explode("/", rtrim($filename, "/")) as $segment) {
                if ($segment === ".." || $segment === "") {
                    return false;
                }
            }
        }
        return true;
    }

    /**
     * Given an image path, validates that the mime type of the file is "image"
     * and its subtype is one of our allowed subtypes
     */
    public static function isValidImage(string $image_path): bool {
        [$mime_type, $mime_subtype] = explode('/', mime_content_type($image_path), 2);
        return $mime_type === 'image' && in_array($mime_subtype, FileUtils::ALLOWED_IMAGE_TYPES);
    }

    /**
     * Given some number of arguments, joins them together separating them with the DIRECTORY_SEPARATOR constant. This
     * works in the same way as os.path.join does in Python, making sure that we do not end up with any doubles of
     * a separator and that we can start the path with a separator if we specify the first argument as starting with
     * it.
     *
     * Credit goes to SO user Riccardo Galli (http://stackoverflow.com/users/210090/riccardo-galli) for his answer:
     * http://stackoverflow.com/a/15575293/4616655
     *
     * @return string
     */
    public static function joinPaths() {
        $paths = [];

        foreach (func_get_args() as $arg) {
            if ($arg !== '') {
                $paths[] = $arg;
            }
        }

        $sep = DIRECTORY_SEPARATOR;
        return preg_replace('#' . preg_quote($sep) . '+#', $sep, join($sep, $paths));
    }

    // also update in 'file-utils.ts'
    /**
     * Given a filename, checks whether it is a Submitty metadata file.
     * @param string $filename
     * @return bool
     */
    public static function isSubmissionMetaFile(string $filename): bool {
        if (in_array($filename, self::SUBMISSION_META_FILES, true)) {
            return true;
        }
        return str_starts_with($filename, '.upload_page_') || str_starts_with($filename, '.upload_version_');
    }

    /**
     * Given a filename (with or without the fully formed path), this function will return a string that
     * acts as a pseudo content-type for that file in any text based file that is recognized can use
     * that content-type to tell CodeMirror how to highlight the file. As such, any unrecognized file
     * extension will get the content type "text/x-sh" even though just "text" would probably be more
     * appropriate. This is a weaker check for binary files than mime_content_type which does
     * some basic analysis of the actual file to determine the information as opposed to just the filename.
     */
    public static function getContentType(?string $filename): ?string {
        if ($filename === null) {
            return null;
        }
        switch (strtolower(pathinfo($filename, PATHINFO_EXTENSION))) {
            // pdf
            case 'pdf':
                $content_type = "application/pdf";
                break;
            // images
            case 'png':
                $content_type = "image/png";
                break;
            case 'jpg':
            case 'jpeg':
                $content_type = "image/jpeg";
                break;
            case 'gif':
                $content_type = "image/gif";
                break;
            case 'bmp':
                $content_type = "image/bmp";
                break;
            // text
            case 'c':
                $content_type = 'text/x-csrc';
                break;
            case 'cpp':
            case 'cxx':
            case 'h':
            case 'hpp':
            case 'hxx':
                $content_type = 'text/x-c++src';
                break;
            case 'java':
                $content_type = 'text/x-java';
                break;
            case 'py':
                $content_type = 'text/x-python';
                break;
            case 'csv':
                $content_type = 'text/csv';
                break;
            case 'xlsx':
                $content_type = 'spreadsheet/xlsx';
                break;
            case 'txt':
                $content_type = 'text/plain';
                break;
            default:
                $content_type = 'text/x-sh';
                break;
        }
        return $content_type;
    }

    /**
     * Encode the file contents as a data url.
     * This function is meant to mimic javascript's FileReader::readAsDataURL() method.
     *
     * @param string $path Path to the file to be encoded.
     * @throws FileReadException Unable to read file at the given path.
     * @return string
     */
    public static function readAsDataURL(string $path): string {
        if (!is_readable($path)) {
            throw new FileReadException('Unable to read file at the given path.');
        }

        $data_url = 'data:';
        $data_url .= self::getContentType($path);
        $data_url .= ';base64,';
        $data_url .= base64_encode(file_get_contents($path));

        return $data_url;
    }

    /**
     * Search over a file to see if it contains specified words
     *
     * @param string $file Path to file to search through
     * @param array $words An array of words to look for
     * @throws FileReadException Unable to either locate or read the file
     * @return bool true if any words in the $words array were found in the file, false otherwise
     */
    public static function areWordsInFile(string $file, array $words) {
        // Get file contents
        $file_contents = @file_get_contents($file);

        // Check for failure
        if ($file_contents == false) {
            throw new FileReadException('Unable to either locate or read the file contents');
        }

        $words_detected = false;

        // Foreach word in the words array check to see if it exist in the file
        foreach ($words as $word) {
            $word_was_found = strpos($file_contents, $word);

            if ($word_was_found) {
                $words_detected = true;
                break;
            }
        }

        return $words_detected;
    }

    /**
     * Attempt to open a zip archive and return the response
     *
     * @param string $file Path to the zip archive
     * @return bool | int returns true on success or an error code otherwise
     */
    public static function getZipFileStatus($file) {
        $zip = new \ZipArchive();
        //open file with additional checks
        return $zip->open($file, \ZipArchive::CHECKCONS);
    }

    /**
     * Given an array of uploaded files, makes sure they are properly uploaded
     *
     * @param array $files - should be in the same format as the $_FILES[] variable
     * @return array representing the status of each file
     * e.g. array('name' => 'foo.txt','type' => 'application/octet-stream', 'error' =>
     *            'success','size' => 100, 'is_zip' => false, 'success' => true)
     * if $files is null returns failed => no files sent to validate
     */
    public static function validateUploadedFiles(array $files): array {
        if (empty($files)) {
            return ["failed" => "No files sent to validate"];
        }

        $validator = function ($file) {
            $max_size = Utils::returnBytes(ini_get('upload_max_filesize'));
            $name = $file['name'];

            //if the error flag is set for this file, no guarantee tmp_name points to a valid file, exit early
            if ($file['error'] !== UPLOAD_ERR_OK) {
                return [
                    'name' => $name,
                    'type' => null,
                    'error' => ErrorMessages::uploadErrors($file['error']),
                    'size' => $file['size'] ?? 0, //this may or may not be set as well
                    'is_zip' => false,            //unknown at this point also
                    'success' => false,
                ];
            }

            $tmp_name = $file['tmp_name'];

            $type = mime_content_type($tmp_name);
            $zip_status = FileUtils::getZipFileStatus($tmp_name);
            $errors = [];

            //check if its a zip file
            $is_zip = $type === 'application/zip';
            if ($is_zip) {
                $zip_status = FileUtils::getZipFileStatus($tmp_name);
                if ($zip_status !== \ZipArchive::ER_OK) {
                    $err_tmp = ErrorMessages::getZipErrorMessage($zip_status);
                    if ($err_tmp != "No error.") {
                        $errors[] = $err_tmp;
                    }
                }
                else {
                    $size = FileUtils::getZipSize($tmp_name);
                    if (!FileUtils::checkFileInZipName($tmp_name)) {
                        $errors[] = "Invalid filename within zip file";
                    }
                }
            }

            //for zip files use the size of the contents in case it gets extracted
            $size = $is_zip ? FileUtils::getZipSize($tmp_name) : $file['size'];

            //manually check against set size limit
            //in case the max POST size is greater than max file size
            if ($size > $max_size) {
                $errors[] = "File \"" . $name . "\" too large got (" . Utils::formatBytes("mb", $size) . ")";
            }

            //check filename
            if (!FileUtils::isValidFileName($name)) {
                $errors[] = "Invalid filename";
            }

            $success = true;
            if (count($errors) > 0) {
                $success = false;
            }

            return [
                'name' => $name,
                'type' => $type,
                'error' => $success ? "No error." : implode(" ", $errors),
                'size' => $size,
                'is_zip' => $is_zip,
                'success' => $success,
            ];
        };

        $ret = [];
        if (!is_array($files['name'])) {
            $ret[] = $validator($files);
        }
        else {
            $num_files = count($files['name']);

            for ($i = 0; $i < $num_files; $i++) {
                //construct single file from uploaded file array
                $file = [
                    'name' => $files['name'][$i],
                    'type' => $files['type'][$i],
                    'tmp_name' => $files['tmp_name'][$i],
                    'error' => $files['error'][$i],
                    'size' => $files['size'][$i]
                ];

                $ret[] = $validator($file);
            }
        }

        return $ret;
    }

    /**
     * Given an absolute path check a file or directory for permission problems.  If any problems are detected return
     * an array of error strings describing the problems.
     *
     * Use this function to check that:
     * - File or directory at $path exists
     * - File or directory at $path has the correct owner (optional)
     * - File or directory at $path has the correct group (optional)
     * - File or directory at $path is readable
     * - File or directory at $path is writable
     *
     * @param string $path Absolute path to file or directory
     * @param string|null $current_user Current user, used to do a more thorough group check
     * @param string|null $expected_owner Expected owner name of the file, or null to omit this check
     * @param string|null $expected_group Expected group name owner of the file, or null to omit this check
     * @return array Empty array if no errors were detected or an array containing one or more error message strings if
     *               errors were detected.
     */
    public static function checkForPermissionErrors(string $path, ?string $current_user, ?string $expected_owner, ?string $expected_group): array {
        $results = [];

        // Check exists
        $exists = file_exists($path);
        if (!$exists) {
            $results[] = "'{$path}' does not exist.";
            return $results;
        }

        // Check owner
        if (!is_null($expected_owner)) {
            $owner_id = fileowner($path);
            $owner_name = posix_getpwuid($owner_id)['name'];
            if ($owner_name !== $expected_owner) {
                $results[] = "Expected '{$path}' to have owner '{$expected_owner}' but instead got '{$owner_name}'.";
            }
        }

        // Check group
        if (!is_null($expected_group) && !is_null($current_user)) {
            $group_id = filegroup($path);
            $group = posix_getgrgid($group_id);
            $group_name = $group['name'];
            if (!in_array($current_user, $group['members'], true)) {
                $results[] = "Current user '{$current_user}' is not in the group '{$group_name}' that owns '{$path}'.";
            }
            if ($group_name !== $expected_group) {
                $results[] = "Expected '{$path}' to have group '{$expected_group}' but instead got '{$group_name}'.";
            }
        }

        // Check is readable
        $readable = is_readable($path);
        if (!$readable) {
            $results[] = "'{$path}' is not readable.";
        }

        // Check is writable
        $writable = is_writable($path);
        if (!$writable) {
            $results[] = "'{$path}' is not writable.";
        }

        return $results;
    }

    /**
     * Recursively traverse a directory structure starting at $dir.  The passed in $results array will be populated
     * with the absolute path to each file or sub-directory.
     *
     * NOTE: Sub-directories are treated like files, and thus will be included as their own entries in the array.
     *
     * Credit:
     * https://stackoverflow.com/questions/24783862/list-all-the-files-and-folders-in-a-directory-with-php-recursive-function
     *
     * @param string $dir The starting directory (not included in results)
     * @param array $results An array passed by reference which will be populated
     */
    public static function getDirContents(string $dir, &$results = []): void {
        $files = scandir($dir);

        foreach ($files as $key => $value) {
            $path = realpath($dir . DIRECTORY_SEPARATOR . $value);
            if (!is_dir($path)) {
                $results[] = $path;
            }
            elseif ($value != "." && $value != "..") {
                self::getDirContents($path, $results);
                $results[] = $path;
            }
        }
    }

    /**
     * Given a path, searches for the topmost directory that's empty, here empty means having no files but there can be
     * empty subdirectories inside that directory
     *
     * @param string $path Absolute path to file or directory
     * @param string $base_path Recursion is stopped at this path i.e. this path isn't included in empty dirs
     * @param array $results An array passed by reference will be populated if an empty dir is found. The array is
     * populated as per the hierarchy i.e. at the end of execution the first element (if any) of the array will be
     * the outermost empty directory and the last element (if any) will be the innermost empty directory
     * If immediate parent directory is not empty, the array will remain empty
     * @return void
     */
    public static function getTopEmptyDir(string $path, string $base_path, &$results = []): void {
        $parent_dir = pathinfo($path, PATHINFO_DIRNAME);
        if (!((str_starts_with($parent_dir, $base_path)) && $parent_dir != $base_path)) {
            return;
        }
        $has_file = false;
        $entities = []; // dirs or files
        FileUtils::getDirContents($parent_dir, $entities);
        foreach ($entities as $entity) {
            if (is_file($entity)) {
                $has_file = true;
                break;
            }
        }
        if ($has_file == false) {
            FileUtils::getTopEmptyDir($parent_dir, $base_path, $results);
            $results[] = $parent_dir;
        }
    }


    /**
     * Given a path, determines if there are characters in it that could lead to a security issue,
     * if not return true
     *
     * @param string $path Absolute path to file or directory
     * @return bool
     */
    public static function validPath($path) {
        $disallowed = [
            ':',    // Drive separator (Windows)
            '*',    // Wildcard character
            '?',    // Wildcard character
            '"',    // Double quote
            '<',    // Less than
            '>',    // Greater than
            '|',    // Pipe
            '\0'    // Null character
        ];

        foreach ($disallowed as $char) {
            if (strpos($path, $char) !== false) {
                return false;
            }
        }

        $pathArray = explode('/', $path);
        foreach ($pathArray as $piece) {
            if ($piece === '..') {
                return false;
            }
        }

        return true;
    }

    /**
     * Given a path, checks that it resolves to a file or directory inside one of the directories holding a
     * submitter's files for a gradeable (submissions, submissions_processed, checkout, results or
     * results_public). Symlinks and relative segments are resolved first, so a path that escapes
     * those directories is rejected.
     *
     * @param string $path Path to check, it must exist
     * @param string $course_path Absolute path to the course directory
     * @param string $gradeable_id
     * @param string $submitter_id User or team id
     * @return bool
     */
    public static function isInSubmitterDirectory(string $path, string $course_path, string $gradeable_id, string $submitter_id): bool {
        // joinPaths() drops empty arguments, so an empty id would widen the base to every submitter
        foreach ([$gradeable_id, $submitter_id] as $id) {
            if ($id === '' || $id === '.' || $id === '..' || str_contains($id, '/')) {
                return false;
            }
        }

        // realpath('') resolves to the current working directory
        $resolved_path = realpath($path);
        if ($path === '' || $resolved_path === false) {
            return false;
        }

        foreach (['submissions', 'submissions_processed', 'checkout', 'results', 'results_public'] as $dir) {
            $base = realpath(FileUtils::joinPaths($course_path, $dir, $gradeable_id, $submitter_id));
            if ($base !== false && str_starts_with($resolved_path, $base . DIRECTORY_SEPARATOR)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Checks that a path is inside a directory once symlinks and relative segments are resolved.
     * The path may name a file or folder that doesn't exist yet, as long as its parent directory does.
     *
     * @param string $path Path to check
     * @param string $dir Directory it must be inside, which must exist
     * @return bool
     */
    public static function isInDirectory(string $path, string $dir): bool {
        // realpath('') resolves to the current working directory
        if ($path === '' || $dir === '') {
            return false;
        }
        $resolved_dir = realpath($dir);
        if ($resolved_dir === false) {
            return false;
        }

        $resolved_path = realpath($path);
        if ($resolved_path === false) {
            // a symlink to a missing target would still be followed when written to
            $name = basename($path);
            if (is_link($path) || $name === '.' || $name === '..') {
                return false;
            }
            $resolved_parent = realpath(dirname($path));
            if ($resolved_parent === false) {
                return false;
            }
            $resolved_path = rtrim($resolved_parent, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $name;
        }

        return str_starts_with($resolved_path, rtrim($resolved_dir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR);
    }
}
