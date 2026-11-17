<?php

declare(strict_types=1);

namespace App\Http\Requests\Items;

use App\Support\Api\FileBodyRequest;

/**
 * The input of adding a picture to an item (docs/design.md SVC-1, SEC-17): the picture's bytes as the
 * body, a PNG, a JPEG or a WebP picture of at most two million bytes and 4096 pixels on a side, its type
 * read from its bytes.
 */
final class AddItemPictureRequest extends FileBodyRequest {}
