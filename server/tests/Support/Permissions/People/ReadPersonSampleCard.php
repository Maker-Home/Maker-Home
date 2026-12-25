<?php

declare(strict_types=1);

namespace Tests\Support\Permissions\People;

use App\Models\People\Person;

/**
 * A sample read about the person its path names, for the test that a route declaring its permission by a form
 * goes through the step for records as a route that names its key does.
 *
 * It answers nothing, and changes nothing.
 */
final readonly class ReadPersonSampleCard
{
    /**
     * Nothing to say: the test reads only whether the call was answered.
     *
     * @param  Person  $personId  The person the path named.
     */
    public function __invoke(Person $personId): null
    {
        return null;
    }
}
