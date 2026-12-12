<?php

declare(strict_types=1);

namespace App\Support\Search;

use App\Contracts\Capabilities\PluginNonsense;
use App\Contracts\Search\SearchEngine;

/**
 * What a write of documents did ({@see SearchEngine::write()}): every document was written but those
 * named here, which the engine refused, each with why in words for the log.
 */
final readonly class SearchWriteResult
{
    /** The most characters a reason has. */
    public const int REASON_MAX_LENGTH = 500;

    /**
     * @param  array<string, string>  $refused  Why each document refused was, by its id; empty when all were written.
     *
     * @throws PluginNonsense When an id or a reason is empty, or a reason is too long.
     */
    public function __construct(
        public array $refused = [],
    ) {
        foreach ($refused as $id => $reason) {
            if ((string) $id === '' || trim($reason) === '' || mb_strlen($reason) > self::REASON_MAX_LENGTH) {
                throw new PluginNonsense('A document refused is named, with why in at most '.self::REASON_MAX_LENGTH.' characters.');
            }
        }
    }
}
