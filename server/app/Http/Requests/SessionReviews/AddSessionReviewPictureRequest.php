<?php

declare(strict_types=1);

namespace App\Http\Requests\SessionReviews;

use App\Support\Api\FileBodyRequest;

/**
 * The input of adding a picture to a session review (docs/design.md EVT-47, SEC-17): the picture's bytes as the
 * body, a PNG, a JPEG or a WebP picture of at most two million bytes and 1,600 pixels on a side, its type read
 * from its bytes.
 */
final class AddSessionReviewPictureRequest extends FileBodyRequest {}
