<?php

declare(strict_types=1);

namespace App\Http\Requests\Agreements;

use App\Support\Api\FileBodyRequest;

/**
 * The input of attaching the scan of an agreement signed on paper (docs/design.md AGR-7, SEC-17): the
 * scan's bytes as the body, a PDF, a JPEG or a PNG of at most twenty million bytes, its type read from its
 * bytes.
 */
final class SetSignatureScanRequest extends FileBodyRequest {}
