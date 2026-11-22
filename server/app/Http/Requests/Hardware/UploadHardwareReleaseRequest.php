<?php

declare(strict_types=1);

namespace App\Http\Requests\Hardware;

use App\Support\Api\FileBodyRequest;

/**
 * The input of uploading a release (docs/design.md HW-15, SEC-17): the program's bytes as the body. Its
 * type is read from its bytes, an ELF program, and never from what the sender says it is. The type of
 * hardware and the version are in the path.
 */
final class UploadHardwareReleaseRequest extends FileBodyRequest {}
