<?php

declare(strict_types=1);

namespace App\Support\Sessions;

use App\Support\People\PostalAddress;

/**
 * What the events part knows of the area a session is held in (docs/design.md EVT-25, ACC-29): its name,
 * whatever the organization calls the place, whether it is retired, and the address in force there. A
 * retired area stays on the sessions that name it and is offered to no new session.
 */
final readonly class AreaDetails
{
    /**
     * @param  int  $key  The area's row key, which never leaves the server.
     * @param  string  $id  The area's public id.
     * @param  string  $name  The area's name.
     * @param  bool  $retired  Whether the area is retired.
     * @param  ?PostalAddress  $address  Its own address, or the nearest one above that has one; null where none has one, or where it was not read.
     */
    public function __construct(
        public int $key,
        public string $id,
        public string $name,
        public bool $retired,
        public ?PostalAddress $address,
    ) {}
}
