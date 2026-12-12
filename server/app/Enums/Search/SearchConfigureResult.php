<?php

declare(strict_types=1);

namespace App\Enums\Search;

use App\Contracts\Search\SearchEngine;

/**
 * What fitting a collection to its declared fields did ({@see SearchEngine::configure()}).
 */
enum SearchConfigureResult: string
{
    /** It held exactly the declared fields already, and kept its documents. */
    case Unchanged = 'unchanged';

    /** There was none, and it was made, empty. */
    case Made = 'made';

    /** It held other fields, and was made again, empty. */
    case Remade = 'remade';
}
