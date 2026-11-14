<?php

declare(strict_types=1);

namespace Tests\Support\Api\Operations;

use App\Enums\Catalogue\RefusalCode;
use App\Models\Files\StoredFile;
use App\Models\People\Person;
use App\Services\Files\StoredFiles;
use App\Support\Files\FileRefused;
use App\Support\Refusal;

/**
 * Keep a person's sample picture, its bytes the body of the call. A file its purpose does not take is
 * refused as `fileRefused`.
 */
final readonly class KeepSamplePicture
{
    /** The purpose the sample keeps its pictures for. */
    public const string PURPOSE = 'sampleOperationPictures';

    /**
     * @param  StoredFiles  $files  Keeps the file.
     */
    public function __construct(private StoredFiles $files) {}

    /**
     * Keep it.
     *
     * @param  SamplePictureRequest  $request  The picture.
     * @param  Person  $personId  Whose it is.
     */
    public function __invoke(SamplePictureRequest $request, Person $personId): SampleKeptFile|Refusal
    {
        $sent = $request->sentFile($this->files->largestBytes(self::PURPOSE));
        if ($sent instanceof Refusal) {
            return $sent;
        }
        $kept = $this->files->keep(self::PURPOSE, $personId, $sent);
        if ($kept instanceof FileRefused) {
            return new Refusal(RefusalCode::FileRefused, 'That file cannot be kept.', 'The sample purpose refused the file.');
        }
        if ($kept instanceof Refusal) {
            return $kept;
        }

        return self::answer($kept);
    }

    /**
     * The answer for a kept file.
     *
     * @param  StoredFile  $file  The file.
     */
    private static function answer(StoredFile $file): SampleKeptFile
    {
        return new SampleKeptFile($file->public_id, $file->file_type->value, $file->size_bytes);
    }
}
