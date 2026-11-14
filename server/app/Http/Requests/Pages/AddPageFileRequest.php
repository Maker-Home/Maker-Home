<?php

declare(strict_types=1);

namespace App\Http\Requests\Pages;

use App\Support\Api\FileBodyRequest;

/**
 * The input of putting a file on a page (docs/design.md CNT-1, CNT-3): the file's bytes as the body. Its
 * type is read from its bytes and never from what the sender says it is.
 */
final class AddPageFileRequest extends FileBodyRequest {}
