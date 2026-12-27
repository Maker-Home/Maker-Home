<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

/**
 * The types of section a plugin's page is made of (INT-6). The core gives the first in the order the page
 * shows them; a plugin that describes its page gives sections of text, a table, a form, actions and facts.
 *
 * Each is answered only to a caller who holds its own permission. A frontend passes over a type it does
 * not know.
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
    case Facts = 'facts';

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

    /** Text in the Markdown subset a document is written in (CNT-7). */
    case Text = 'text';

    /** A table of columns of declared types, answered a page at a time (API-5). */
    case Table = 'table';

    /** A form of fields declared as settings are, whose Save sends one action. */
    case Form = 'form';

    /** A row of the plugin's actions. */
    case Actions = 'actions';
}
