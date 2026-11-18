<?php

declare(strict_types=1);

namespace App\Http\Requests\Registrations;

use App\Support\Api\FileBodyRequest;

/**
 * The input of keeping, at a class's roster, the orientation photo of a person registered (docs/design.md
 * CERT-15, MEM-13): the picture's bytes as the body, as keeping it on the person's page takes them, a PNG,
 * a JPEG or a WebP picture of at most five million bytes, its type read from its bytes.
 */
final class SetRegistrationOrientationPhotoRequest extends FileBodyRequest {}
