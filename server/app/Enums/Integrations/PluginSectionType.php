<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

/**
 * The types of section a plugin's page is made of (docs/design.md INT-6, R575), in the order the page
 * shows them. Each is answered only to a caller who holds its own permission.
 */
enum PluginSectionType: string
{
    /**
     * The problems with its settings that the plugin reports, each saying what cannot be done and what to
     * change; answered only where it reports one.
     */
    case Problems = 'problems';

    /** Its settings, its state, whether it is used and what its manifest says of it. */
    case Settings = 'settings';

    /** Short lines of a label and a value: what the plugin says of itself, and what its part says of it. */
    case Details = 'details';

    /**
     * A message transport's destinations a post may go to, which a frontend reads by `listDestinations`;
     * answered for a message transport that is on and posts to destinations.
     */
    case Destinations = 'destinations';

    /**
     * An import source's runs, each run's comparison, the records it could not place and the acts on
     * them, which a frontend reads by the import's own operations.
     */
    case ImportRuns = 'importRuns';
}
