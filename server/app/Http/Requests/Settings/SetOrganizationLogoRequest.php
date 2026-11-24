<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use App\Support\Api\FileBodyRequest;

/**
 * The input of setting the organization's logo (docs/design.md OPS-9, SEC-17): the logo's bytes as the
 * body, a PNG, a JPEG or a WebP picture of at most one million bytes and 8192 pixels on a side, its type
 * read from its bytes, so an SVG is refused.
 */
final class SetOrganizationLogoRequest extends FileBodyRequest {}
