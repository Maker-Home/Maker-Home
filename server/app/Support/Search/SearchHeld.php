<?php

declare(strict_types=1);

namespace App\Support\Search;

use App\Contracts\Capabilities\PluginNonsense;
use App\Contracts\Search\SearchEngine;

/**
 * One document a search engine holds, as {@see SearchEngine::list()} lists it: its id and the digest
 * of what was written ({@see SearchDocument::digest()}).
 */
final readonly class SearchHeld
{
    /**
     * @param  string  $id  The document's id.
     * @param  string  $digest  The digest written with it.
     *
     * @throws PluginNonsense When the id or the digest is empty.
     */
    public function __construct(
        public string $id,
        public string $digest,
    ) {
        if ($id === '' || $digest === '') {
            throw new PluginNonsense('A document held has its id and its digest.');
        }
    }
}
