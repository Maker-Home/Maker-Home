<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

/**
 * The methods a call to a service of the system's own may use (docs/design.md SEC-65).
 */
enum HttpMethod: string
{
    /** Read. */
    case Get = 'GET';

    /** Send something to be made or done. */
    case Post = 'POST';

    /** Put something whole in place. */
    case Put = 'PUT';

    /** Change part of something. */
    case Patch = 'PATCH';

    /** Remove something. */
    case Delete = 'DELETE';
}
