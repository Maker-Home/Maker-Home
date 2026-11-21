<?php

declare(strict_types=1);

namespace Tests\Feature\AppData;

use App\Http\Requests\AppData\ChangeAppDataRequest;
use App\Models\AppData\AppData;
use App\Models\People\Person;
use App\Models\SignIn\Client;
use App\Services\AppData\AppDataService;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\IntegrationKeys\KeyActsTestCase;

/**
 * The base of the app data part's tests (docs/design.md API-27): the callers of the key tests' ground, a
 * person signed in through an app of the test's own, and the reads and changes of what an app keeps as a
 * caller makes them. Each test makes its own people and its own apps, so it reads only what it made.
 */
abstract class AppDataTestCase extends KeyActsTestCase
{
    protected AppDataService $appData;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->appData = $this->app->make(AppDataService::class);
    }

    /**
     * The form requests the operations of the tag bind.
     *
     * @return list<class-string>
     */
    #[\Override]
    protected function formRequests(): array
    {
        return [ChangeAppDataRequest::class];
    }

    /**
     * A person signed in through an app: their token is issued to a registered client.
     *
     * @param  ?Person  $person  Who; a new adult with a sign-in when null.
     * @return array{0: Person, 1: array<string, string>, 2: Client} The person, the header that carries their token, and the app.
     */
    protected function throughApp(?Person $person = null): array
    {
        $made = $this->callers->signedIn($person);

        return [$made['person'], $made['headers'], $made['client']];
    }

    /**
     * The path of what an app keeps about a person.
     *
     * @param  Person  $person  The person.
     * @param  Client|string  $client  The app, or an id as a path would carry it.
     */
    protected function path(Person $person, Client|string $client): string
    {
        return '/api/v1/people/'.$person->public_id.'/appData/'.($client instanceof Client ? $client->public_id : $client);
    }

    /**
     * Read what an app keeps about a person, through the API.
     *
     * @param  Person  $person  The person.
     * @param  Client|string  $client  The app.
     * @param  array<string, string>  $headers  The caller's headers.
     * @return TestResponse<Response>
     */
    protected function read(Person $person, Client|string $client, array $headers): TestResponse
    {
        return $this->callOperation('GET', $this->path($person, $client), headers: $headers);
    }

    /**
     * Change what an app keeps about a person, through the API.
     *
     * @param  Person  $person  The person.
     * @param  Client|string  $client  The app.
     * @param  array<string, mixed>  $data  The merge patch.
     * @param  array<string, string>  $headers  The caller's headers.
     * @return TestResponse<Response>
     */
    protected function change(Person $person, Client|string $client, array $data, array $headers): TestResponse
    {
        return $this->callOperation('PATCH', $this->path($person, $client), ['data' => $data], $headers);
    }

    /**
     * How many objects are kept about a person.
     *
     * @param  Person  $person  The person.
     */
    protected function keptAbout(Person $person): int
    {
        return $this->stored(AppData::class)->where('person_id', $person->id)->count();
    }
}
