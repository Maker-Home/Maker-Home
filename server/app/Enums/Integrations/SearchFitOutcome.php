<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

use App\Contracts\Capabilities\SearchInterface;

/**
 * What fitting a collection to its declared fields did ({@see SearchInterface::fit()}).
 */
enum SearchFitOutcome: string
{
    /** It held exactly the declared fields already, and kept its documents. */
    case Unchanged = 'unchanged';

    /** There was none, and it was made, empty. */
    case Made = 'made';

    /** It held other fields, and was made again, empty. */
    case Remade = 'remade';
}
