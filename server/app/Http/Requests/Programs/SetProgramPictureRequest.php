<?php

declare(strict_types=1);

namespace App\Http\Requests\Programs;

use App\Support\Api\FileBodyRequest;

/**
 * The input of setting a program's picture (docs/design.md EVT-1, EVT-38, SEC-17): the picture's bytes as
 * the body, a PNG, a JPEG or a WebP picture of at most ten million bytes and 8192 pixels on a side, its
 * type read from its bytes, as a session's picture is.
 */
final class SetProgramPictureRequest extends FileBodyRequest {}
