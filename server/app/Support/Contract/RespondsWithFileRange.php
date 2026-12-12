<?php

declare(strict_types=1);

namespace App\Support\Contract;

use App\Support\Files\StoredFileDownload;

/**
 * Marks the controller of an operation that answers a stored file whole, or the range from a byte inside it
 * to its end where `Range: bytes=N-` asks for one (docs/design.md HW-15; RFC 9110, sections 14.2 and 14.4):
 * that range is answered 206 with its `Content-Range`, and any other range the whole file with 200
 * ({@see StoredFileDownload}). The contract gives such an operation both answers. Only an operation whose
 * answer is a stored file carries it.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final readonly class RespondsWithFileRange {}
