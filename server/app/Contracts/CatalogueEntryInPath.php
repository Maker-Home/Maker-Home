<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Http\Middleware\CheckRecordPermission;

/**
 * What a path parameter names when it names an entry of a fixed catalogue that is the same for every
 * caller, and no record (docs/design.md SEC-10): a group of search, say. No relationship reaches it and
 * nothing of a person is in it, so the step for the records of a path does not ask the permission
 * function about it ({@see CheckRecordPermission}): the operation is asked as one whose path names no
 * record. Only an entry the catalogue holds is resolved, so another key is still not found.
 *
 * So only an enum of the catalogues, under `App\Enums\Catalogue`, implements it, and no PHP interface
 * extends it: the standards test (rule `catalogueEntry`) fails any other class that does, a record among
 * them. A record a path names beside such an entry is still asked about.
 */
interface CatalogueEntryInPath {}
