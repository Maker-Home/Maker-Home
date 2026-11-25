<?php

declare(strict_types=1);

namespace App\Support\Documents;

use App\Contracts\ReadByOperationInPath;

/**
 * An id that names no file of a document a path names (docs/design.md SEC-10, CNT-3): given to the operation in
 * the file's place, so the document is judged before anything of its files is told. The public read refuses a
 * caller who may not have the document as it refuses the document itself, whether or not the id names a file, and
 * answers not found only to a caller it gives the document; an operation whose path judged the document answers
 * not found as a part of none under a parent reached is answered.
 */
final readonly class MissingDocumentFile implements ReadByOperationInPath {}
