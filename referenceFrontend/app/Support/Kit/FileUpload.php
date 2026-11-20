<?php

declare(strict_types=1);

namespace App\Support\Kit;

/**
 * A file a form sent, as {@see FileUploads::read()} read it: its bytes and the name it came under where it
 * arrived whole, or else the sentence its field is refused with, which says either that nothing was
 * chosen or that the file chosen did not arrive.
 */
final readonly class FileUpload
{
    /**
     * @param  string  $bytes  The file's bytes; empty where it is refused.
     * @param  string  $name  The name the browser sent it under; empty where it is refused.
     * @param  ?string  $fault  The sentence for the field where the file is refused; null where it arrived.
     * @param  bool  $chosen  Whether a file was chosen, whether or not it arrived.
     */
    public function __construct(
        public string $bytes,
        public string $name,
        public ?string $fault,
        public bool $chosen,
    ) {}
}
