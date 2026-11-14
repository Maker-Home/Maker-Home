<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples;

use App\Support\Api\FileBodyRequest;

/**
 * The input of putting a sketch's picture: the picture's bytes as the body.
 */
final class SketchPictureRequest extends FileBodyRequest {}
