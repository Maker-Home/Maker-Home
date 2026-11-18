<?php

declare(strict_types=1);

namespace App\Http\Requests\Directory;

use App\Support\Api\FileBodyRequest;

/**
 * The input of keeping a person's orientation photo (docs/design.md MEM-13, MEM-18, SEC-17): the picture's
 * bytes as the body, a PNG, a JPEG or a WebP picture of at most five million bytes, its type read from its
 * bytes.
 */
final class SetPersonOrientationPhotoRequest extends FileBodyRequest {}
