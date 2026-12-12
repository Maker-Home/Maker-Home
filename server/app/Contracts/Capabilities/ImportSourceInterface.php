<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\ImportSourceAbility;
use App\Support\Refusal;

/**
 * The `importSourceInterface` capability (docs/design.md section 6.2, MIG-2): fetches another system's records,
 * a page at a time, for an import. Which types it reads, whether it gives outlines, and whether it reads what
 * changed since a moment, are its declared abilities ({@see ImportSourceAbility}). A full run asks for every
 * record; an incremental run gives a moment, and a source answers at least what changed since it, whole
 * where it cannot narrow a type ({@see ImportRequest}). It only fetches: what a record becomes here is the
 * import's decision.
 */
interface ImportSourceInterface extends PluginInterface
{
    /** The contract's version (INT-12). */
    public const string VERSION = '3';

    /**
     * Fetch one page.
     *
     * @param  ImportRequest  $request  What to fetch, and from where.
     * @return ImportPage|Refusal A refusal with code `invalidArgument` for a cursor it did not give or a type it
     *                            does not read; `unavailable` when the other system cannot answer now.
     */
    public function fetch(ImportRequest $request): ImportPage|Refusal;
}
