<?php

declare(strict_types=1);

namespace App\Support\Search;

use App\Contracts\Capabilities\PluginNonsense;
use App\Contracts\Search\SearchEngine;

/**
 * What one ask found ({@see SearchEngine::search()}): the documents, best first, and whether there are
 * more beyond them. It carries no count, which the core never answers.
 */
final readonly class SearchFound
{
    /**
     * @param  list<SearchHit>  $hits  The documents found, best first, each once.
     * @param  bool  $more  Whether the engine holds more that match beyond these.
     *
     * @throws PluginNonsense When a document is found twice.
     */
    public function __construct(
        public array $hits,
        public bool $more,
    ) {
        $ids = array_map(static fn (SearchHit $hit): string => $hit->id, $hits);
        if (count($ids) !== count(array_unique($ids))) {
            throw new PluginNonsense('A document is found once by one ask.');
        }
    }

    /**
     * The ids found, best first.
     *
     * @return list<string>
     */
    public function ids(): array
    {
        return array_map(static fn (SearchHit $hit): string => $hit->id, $this->hits);
    }
}
