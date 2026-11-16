<?php

declare(strict_types=1);

namespace App\Support\Search;

use App\Contracts\Capabilities\PluginNonsense;

/**
 * One document an ask found (docs/design.md ADM-13): its id, and the words of each field that matched,
 * as the field holds them. That is all the core takes from the engine: a line is drawn from the record,
 * never from the engine's copy.
 */
final readonly class SearchHit
{
    /**
     * @param  string  $id  The document's id.
     * @param  array<string, list<string>>  $matched  The words of each field that matched, by the field's
     *                                                name; empty from an engine that does not report them.
     *
     * @throws PluginNonsense When the id is empty.
     */
    public function __construct(
        public string $id,
        public array $matched = [],
    ) {
        if ($id === '') {
            throw new PluginNonsense('A document found has its id.');
        }
    }
}
