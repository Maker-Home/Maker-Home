<?php

declare(strict_types=1);

namespace Tests\Support\Stage;

use Illuminate\Database\Eloquent\Model;

/**
 * A record for the fixture caller's tests: never saved, it carries a public id as its route key, as every
 * record does.
 */
final class SampleRecord extends Model
{
    /**
     * The public id is the route key, as on every record.
     */
    #[\Override]
    public function getRouteKeyName(): string
    {
        return 'public_id';
    }
}
