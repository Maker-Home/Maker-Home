<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Http\Middleware\CheckRecordPermission;
use App\Http\Middleware\ResolvePathRecords;

/**
 * What a path parameter names when it names an entry of a fixed catalogue that is the same for every
 * caller, and no record (docs/design.md SEC-10): a group of search, say. No relationship reaches it and
 * nothing of a person is in it, so the step for the records of a path does not ask the permission
 * function about it ({@see ResolvePathRecords}): the operation is asked as one whose path names no
 * record ({@see CheckRecordPermission}). Only an entry the catalogue holds is resolved, so another key is
 * answered as an id that names nothing.
 *
 * So only an enum of the catalogues, under `App\Enums\Catalogue`, implements it, and no PHP interface
 * extends it: the standards test (rule `catalogueEntry`) fails any other session that does, a record among
 * them. A record a path names beside such an entry is still asked about.
 */
interface CatalogueEntryInPath {}
