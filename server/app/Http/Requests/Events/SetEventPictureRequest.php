<?php

declare(strict_types=1);

namespace App\Http\Requests\Events;

use App\Support\Api\FileBodyRequest;

/**
 * The input of setting an event's picture (docs/design.md EVT-38, SEC-17): the picture's bytes as the body,
 * a PNG, a JPEG or a WebP picture of at most ten million bytes and 8192 pixels on a side, its type read
 * from its bytes.
 */
final class SetEventPictureRequest extends FileBodyRequest {}
