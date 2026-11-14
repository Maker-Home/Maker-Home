<?php

declare(strict_types=1);

namespace Tests\Support\Integrations\Services;

/**
 * What {@see ServiceTaker} was given, for the test to read: one shared object of the test's own, by the
 * name of each service on the list.
 */
final class ServicesGiven
{
    /** @var array<string, object> The services, by the name the list gives each. */
    public array $services = [];
}
