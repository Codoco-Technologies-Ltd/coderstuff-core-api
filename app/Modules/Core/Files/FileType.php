<?php

namespace App\Modules\Core\Files;

use Illuminate\Http\UploadedFile;
use ZipArchive;

/** What a file is, read from what is in it. */
class FileType
{
    /** Office's zip formats: the part each must hold, and its type. */
    private const OFFICE = [
        'docx' => ['word/document.xml', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
        'xlsx' => ['xl/workbook.xml', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
    ];

    /** The type to store and serve, or null when the content is not an accepted kind. */
    public static function of(UploadedFile $file): ?string
    {
        if (in_array($file->guessExtension(), config('files.types'), true)) {
            return (string) $file->getMimeType();
        }

        // libmagic only knows Office files whose parts come in Word's order; other writers order them differently.
        [$part, $mime] = self::OFFICE[strtolower($file->getClientOriginalExtension())] ?? [null, null];
        $zip = new ZipArchive;

        if ($part === null || $file->getMimeType() !== 'application/zip' || $zip->open($file->getRealPath(), ZipArchive::RDONLY) !== true) {
            return null;
        }

        $holds = $zip->locateName($part) !== false && $zip->locateName('[Content_Types].xml') !== false;
        $zip->close();

        return $holds ? $mime : null;
    }
}
