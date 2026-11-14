<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples\Sketches;

use App\Models\People\Person;
use App\Services\Files\StoredFiles;
use App\Support\Files\StoredFileDownload;
use App\Support\Refusal;

/**
 * Read a sketch's picture: the file, as an attachment.
 */
final readonly class ReadSketchPicture
{
    /**
     * @param  StoredFiles  $files  Gives the file.
     */
    public function __construct(private StoredFiles $files) {}

    /**
     * The picture, or not found.
     *
     * @param  Person  $sketchId  Whose sketch it is.
     */
    public function __invoke(Person $sketchId): StoredFileDownload|Refusal
    {
        return $this->files->download('sketchPictures', $sketchId, 'Kq7mZx2NvR9tLb4WpY8sHd', 'picture');
    }
}
