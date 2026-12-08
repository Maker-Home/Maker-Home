<?php

declare(strict_types=1);

namespace App\Http\Requests\Violations;

use App\Support\Api\FileBodyRequest;

/**
 * The input of adding a file to a violation (docs/design.md VIO-2, SEC-17): the file itself as the body, a
 * picture or a PDF, whose type is read from its bytes.
 */
final class AddViolationFileRequest extends FileBodyRequest {}
