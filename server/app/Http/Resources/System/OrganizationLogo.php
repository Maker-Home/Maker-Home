<?php

declare(strict_types=1);

namespace App\Http\Resources\System;

use App\Enums\Files\StoredFileType;
use App\Models\Files\StoredFile;
use App\Models\System\OrganizationLogo as OrganizationLogoRecord;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * The organization's logo, as the API gives it (OPS-9, SEC-17): its type, as its bytes
 * decided it, its size, and its width and height, as its header gave them. The logo itself is read by its
 * own operation, as a file, by anyone, and its bytes never change under its id: a logo set in place of
 * another has another id.
 */
#[Example(['id' => 'Bs5kD8tL', 'type' => 'png', 'sizeBytes' => 24311, 'width' => 512, 'height' => 512])]
final readonly class OrganizationLogo
{
    /**
     * @param  PublicId  $id  The logo's id.
     * @param  StoredFileType  $type  Its type, decided from its bytes.
     * @param  int  $sizeBytes  Its size, in bytes.
     * @param  int  $width  Its width, in pixels.
     * @param  int  $height  Its height, in pixels.
     */
    public function __construct(
        public PublicId $id,
        public StoredFileType $type,
        public int $sizeBytes,
        public int $width,
        public int $height,
    ) {}

    /**
     * The answer for a logo.
     *
     * @param  OrganizationLogoRecord  $logo  The logo, saved.
     * @param  StoredFile  $file  Its file.
     */
    public static function of(OrganizationLogoRecord $logo, StoredFile $file): self
    {
        return new self($logo->publicId(), $file->file_type, $file->size_bytes, $logo->width, $logo->height);
    }
}
