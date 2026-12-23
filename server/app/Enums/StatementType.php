<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * What a statement sent to the database does, as far as the write guard needs to know.
 */
enum StatementType: string
{
    /** Reads only. */
    case Read = 'read';

    /** Writes rows of the tables it names. */
    case Write = 'write';

    /** Settings and locks for the session: changes no row. */
    case Control = 'control';

    /** Changes the schema, CREATE, ALTER, DROP and the like, which passes only in a migration. */
    case Schema = 'schema';

    /** May write, but the text does not say what: DO, CALL, EXECUTE, transaction control, or anything not recognised. */
    case Opaque = 'opaque';
}
