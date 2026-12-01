<?php

namespace app\libraries;

use app\models\gradeable\GradedGradeable;
use app\models\User;

final class PdfAnnotationFiles {
    public const DIRECTORY = 'pdf_annotation_pages';

    public static function canAnnotate(Core $core, GradedGradeable $graded_gradeable, string $filename): bool {
        $user = $core->getUser();
        $gradeable = $graded_gradeable->getGradeable();

        return $user->accessGrading()
            && $core->getAccess()->checkGroupPrivilege($user->getGroup(), $gradeable->getMinGradingGroup())
            && $core->getAccess()->canI('grading.electronic.grade', [
                'gradeable' => $gradeable,
                'graded_gradeable' => $graded_gradeable,
            ])
            && !($user->getGroup() === User::GROUP_LIMITED_ACCESS_GRADER
                && strtolower($filename) === 'upload.pdf'
                && ($gradeable->isPdfUpload() || $gradeable->getLimitedAccessBlind() === 2));
    }

    public static function isPdf(string $filename): bool {
        return strtolower(pathinfo($filename, PATHINFO_EXTENSION)) === 'pdf';
    }

    public static function getOutputDirectory(string $processed_dir, string $relative_pdf): string {
        return FileUtils::joinPaths($processed_dir, self::DIRECTORY, hash('sha256', $relative_pdf));
    }

    /** @return list<array{name: string, label: string, path: string}> */
    public static function getPages(string $processed_dir, int $version, string $relative_pdf): array {
        $files = FileUtils::getAllFiles(self::getOutputDirectory($processed_dir, $relative_pdf));
        $prefix = self::DIRECTORY . '/' . $version . '/' . hash('sha256', $relative_pdf) . '/';
        $pages = [];
        foreach ($files as $name => $file) {
            if (is_file($file['path']) && preg_match('/^page-([0-9]+)\.jpg\z/', $name, $match) === 1) {
                $pages[] = ['name' => $name, 'label' => 'Page ' . (int) $match[1], 'path' => $prefix . $name];
            }
        }
        return $pages;
    }

    /** @return array{version: int, pdf: string, name: string}|null */
    public static function parsePage(string $path): ?array {
        if (preg_match('~^' . self::DIRECTORY . '/([1-9][0-9]*)/([a-f0-9]{64})/(page-[0-9]+\.jpg)\z~', $path, $match) !== 1) {
            return null;
        }
        return ['version' => (int) $match[1], 'pdf' => $match[2], 'name' => $match[3]];
    }
}
