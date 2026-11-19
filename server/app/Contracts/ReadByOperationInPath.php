<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Http\Middleware\CheckRecordPermission;

/**
 * What a path parameter names when it is the id of a record the operation's own code reads for the
 * caller, through the reader that record's own operation uses, and answers not found where that reader
 * would not give it (docs/design.md SEC-10): the result of a search, say, whose type its group decides.
 * The resolver only checks the id's shape and loads nothing, so the step for the records of a path does
 * not ask the permission function about it ({@see CheckRecordPermission}). A record a path names beside
 * it is still asked about.
 */
interface ReadByOperationInPath {}
