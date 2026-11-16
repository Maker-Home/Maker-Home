<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\ImportSourceAbility;
use App\Support\Refusal;

/**
 * The `importSourceInterface` capability (docs/design.md section 6.2, MIG-2): reads another system's records, a
 * page at a time, for an import. Which types it reads, and whether it reads only what changed since a
 * moment, are its declared abilities ({@see ImportSourceAbility}). It only reads: what a record becomes
 * here is the import's decision.
 */
interface ImportSourceInterface extends PluginInterface
{
    /** The contract's version (INT-12). */
    public const string VERSION = '1';

    /**
     * Read one page.
     *
     * @param  ImportRequest  $request  What to read, and from where.
     * @return ImportPage|Refusal A refusal with code `malformed` for a cursor it did not give or a type it
     *                            does not read; `unavailable` when the other system cannot answer now.
     */
    public function read(ImportRequest $request): ImportPage|Refusal;
}
