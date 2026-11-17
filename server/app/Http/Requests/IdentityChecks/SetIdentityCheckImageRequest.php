<?php

declare(strict_types=1);

namespace App\Http\Requests\IdentityChecks;

use App\Support\Api\FileBodyRequest;

/**
 * The input of keeping the image of an identity document (docs/design.md MEM-18, SEC-17, SEC-35): the
 * image's bytes as the body, a JPEG, PNG or WebP photograph or a PDF scan of at most twenty million bytes,
 * its type read from its bytes.
 */
final class SetIdentityCheckImageRequest extends FileBodyRequest {}
