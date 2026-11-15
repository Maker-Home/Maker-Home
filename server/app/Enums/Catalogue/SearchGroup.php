<?php

declare(strict_types=1);

namespace App\Enums\Catalogue;

use App\Contracts\CatalogueEntryInPath;

/**
 * The groups a search answers in (docs/design.md ADM-13, D212), in the fixed order a result lists them:
 * each a kind of record that can be found, offered by one part's search source. A group is asked only for
 * a caller who may list its records, and is answered only when it has a line. `mh seams waiting` names a
 * group no part offers a source for. A path that names a group names no record.
 */
enum SearchGroup: string implements CatalogueEntryInPath
{
    /** People, by name, and by email address or phone number for a caller who sees those of everyone. */
    case People = 'people';

    /** Events, by title, description and the names of their course, room and categories. */
    case Events = 'events';

    /** Courses, by name and description. */
    case Courses = 'courses';

    /** Invoices, by their id given whole, what their lines say and the payer's name. */
    case Invoices = 'invoices';

    /** Payments, by their reference, the payment company's own id for them and the payer's name. */
    case Payments = 'payments';

    /** Pages, by the title and the text of the version shown. */
    case Pages = 'pages';

    /** Plans, by name. */
    case Plans = 'plans';

    /** Rooms, by name. */
    case Rooms = 'rooms';

    /** Roles, by name. */
    case Roles = 'roles';

    /** Integration keys, by name. */
    case IntegrationKeys = 'integrationKeys';

    /** Registered clients, by name. */
    case Clients = 'clients';

    /** Installed plugins, by name and what each does. */
    case Plugins = 'plugins';
}
