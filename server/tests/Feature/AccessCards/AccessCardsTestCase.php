<?php

declare(strict_types=1);

namespace Tests\Feature\AccessCards;

use App\Contracts\HookAnnouncer;
use App\Contracts\ReauthenticationVerifier;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\AccessCards\AssignAccessCardRequest;
use App\Http\Requests\PagedListRequest;
use App\Models\AccessCards\AccessCard;
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Services\AccessCards\AccessCards;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\AccessCards\AccessCardNumber;
use App\Support\ActedBy;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\RoleDefinition;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Access\AccessTestCase;
use Tests\Support\Api\RecordingHookAnnouncer;
use Tests\Support\Api\ScriptedReauthentications;

/**
 * The base of the access cards part's tests: the access part's, every step real, with the hooks recorded.
 * A card is assigned through the part's own service or its operation, with a number of the test's own.
 */
abstract class AccessCardsTestCase extends AccessTestCase
{
    protected RecordingHookAnnouncer $hooks;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->hooks = new RecordingHookAnnouncer($this->app->make(ConnectionInterface::class));
        $this->app->instance(HookAnnouncer::class, $this->hooks);
        $this->app->forgetInstance(AccessCards::class);
    }

    /**
     * Call an operation, as the base class does, forgetting the cards' form requests after it.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        $response = parent::callOperation($method, $uri, $body, $headers);
        $this->app->forgetInstance(AssignAccessCardRequest::class);
        $this->app->forgetInstance(PagedListRequest::class);

        return $response;
    }

    /**
     * A person signed in with a token, holding a role of this test's own with the levels given and the
     * permissions apart given: by default the members and access areas at view, with assigning and
     * unassigning a card.
     *
     * @param  list<Permission>  $apart  The permissions apart the role carries.
     * @param  array<string, Level>  $levels  Area value to level.
     * @return array{person: Person, headers: array<string, string>, grant: RoleGrant}
     */
    protected function cardAdmin(array $apart = [Permission::AccessAccessCardAssign, Permission::AccessAccessCardUnassign], array $levels = [Area::Members->value => Level::View, Area::Access->value => Level::View]): array
    {
        $signedIn = $this->callers->admin();
        $all = [];
        foreach (Area::cases() as $area) {
            $all[$area->value] = $levels[$area->value] ?? Level::None;
        }
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Role '.$this->ids->next()->value, new AreaLevels($all), $apart));
        $grant = $this->app->make(RoleGrantService::class)->give($signedIn['person'], $role, null, ActedBy::system());
        $this->assertInstanceOf(RoleGrant::class, $grant);

        return ['person' => $signedIn['person'], 'headers' => $signedIn['headers'], 'grant' => $grant];
    }

    /**
     * A card number nobody holds yet: 24 letters and digits of the test's own.
     */
    protected function newNumber(): string
    {
        return substr($this->ids->next()->value, 0, 24);
    }

    /**
     * A card assigned to a person through the part's service.
     *
     * @param  Person  $person  Whose it is.
     * @param  ?string  $number  Its number; a new one when null.
     * @param  ?Person  $assignedBy  Who assigns it; nobody when null.
     */
    protected function cardOf(Person $person, ?string $number = null, ?Person $assignedBy = null): AccessCard
    {
        $parsed = AccessCardNumber::parse($number ?? $this->newNumber());
        $this->assertNotNull($parsed);
        $card = $this->app->make(AccessCards::class)->assign($person, $parsed, 'Sample card', null, ActedBy::personOrSystem($assignedBy));
        $this->assertInstanceOf(AccessCard::class, $card);

        return $card;
    }

    /**
     * The path of a person's cards.
     *
     * @param  Person|string  $person  The person, or an id in their place.
     */
    protected function cardsOf(Person|string $person): string
    {
        return '/api/v1/people/'.($person instanceof Person ? $person->public_id : $person).'/accessCards';
    }

    /**
     * The hooks of one name announced so far.
     *
     * @param  HookName  $name  The hook.
     * @return list<array<string, string|int|bool|null>>
     */
    protected function announced(HookName $name): array
    {
        $about = [];
        foreach ($this->hooks->announced as [$hook, $facts]) {
            if ($hook === $name) {
                $about[] = $facts;
            }
        }

        return $about;
    }

    /**
     * Whether the reauthentications a call asks are given.
     *
     * @param  bool  $given  Whether they are.
     */
    protected function reauthentications(bool $given): void
    {
        $reauthentications = new ScriptedReauthentications;
        $reauthentications->given = $given;
        $this->app->instance(ReauthenticationVerifier::class, $reauthentications);
    }
}
