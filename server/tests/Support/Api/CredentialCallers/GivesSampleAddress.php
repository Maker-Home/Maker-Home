<?php

declare(strict_types=1);

namespace Tests\Support\Api\CredentialCallers;

use App\Contracts\People\SignInAddresses;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Support\PublicId;

/**
 * A caller the census of credential changes has no row for, for the census's own test: it changes a
 * person's sign-in address through a property, and replaces a key resolved from the container. It is
 * never run.
 */
final readonly class GivesSampleAddress
{
    /**
     * @param  SignInAddresses  $addresses  Changes a person's sign-in address.
     */
    public function __construct(private SignInAddresses $addresses) {}

    /**
     * Give a person an address and replace a key.
     *
     * @param  Person  $person  The person.
     * @param  IntegrationKey  $key  The key.
     * @param  PublicId  $by  Who replaces it.
     */
    public function give(Person $person, IntegrationKey $key, PublicId $by): void
    {
        $this->addresses->changeOwn($person, 'sample@example.test');
        app(IntegrationKeyService::class)->replace($key, $by);
    }
}
