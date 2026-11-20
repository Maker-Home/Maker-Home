<?php

declare(strict_types=1);

namespace App\Support\Kit;

use Symfony\Component\HttpFoundation\File\Exception\FileException;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * The one reader of a file a form sends, which every controller that takes a file uses and no other
 * reads by itself (tests/Unit/Support/Kit/FileUploadsTest). It answers one of three things: the file's
 * bytes; that nothing was chosen, in the form's own sentence; or that a file was chosen and did not
 * arrive whole (larger than PHP reads, cut off on the way, or not a whole upload for any other reason),
 * in {@see notArrived()}, which says what the person can do and the largest file the frontend reads, as
 * the running PHP gives it in `upload_max_filesize`. A form that sends a file carries the same sentence
 * (data-mh-file-not-arrived), for the in-place script to draw where the web server refused the whole
 * request (public/assets/parts.js).
 *
 * The file is known by the class the request itself holds, Symfony's: `$request->files->get()` gives that
 * one and never the framework's own, which only `$request->file()` makes. A reader that asked for the
 * framework's class took every file a browser sent for none chosen, while every test, whose made-up files
 * are of the framework's class, passed.
 *
 *     $upload = $this->uploads->read($request->files->get('photo'), 'Take a photo, or choose one.');
 */
final readonly class FileUploads
{
    /**
     * Read a file a form sent.
     *
     * @param  UploadedFile|array<mixed>|null  $file  What the request holds under the file's field: the file,
     *                                                or null where nothing was chosen (a list, where a form sent
     *                                                several under one name, is no file).
     * @param  string  $noneChosen  The form's own sentence for a field with no file chosen.
     */
    public function read(mixed $file, string $noneChosen): FileUpload
    {
        if (! $file instanceof UploadedFile || $file->getError() === UPLOAD_ERR_NO_FILE) {
            return new FileUpload('', '', $noneChosen, false);
        }
        if (! $file->isValid()) {
            return new FileUpload('', '', $this->notArrived(), true);
        }
        try {
            $bytes = $file->getContent();
        } catch (FileException) {
            return new FileUpload('', '', $this->notArrived(), true);
        }
        if ($bytes === '') {
            return new FileUpload('', '', $noneChosen, false);
        }

        return new FileUpload($bytes, $file->getClientOriginalName(), null, true);
    }

    /**
     * What a person reads where the file they chose did not arrive: what they can do, and the largest
     * file the frontend reads.
     */
    public function notArrived(): string
    {
        return "That file didn't arrive. Files up to ".$this->largest().' can be sent; try again, or choose a smaller one.';
    }

    /**
     * The largest file the running PHP reads, as people read a size: `25M` is 25 MB.
     */
    private function largest(): string
    {
        $bytes = ini_parse_quantity((string) ini_get('upload_max_filesize'));
        foreach ([[1_073_741_824, 'GB'], [1_048_576, 'MB'], [1024, 'KB']] as [$unit, $name]) {
            if ($bytes >= $unit) {
                return rtrim(rtrim(number_format($bytes / $unit, 1, '.', ''), '0'), '.').' '.$name;
            }
        }

        return $bytes.' bytes';
    }
}
