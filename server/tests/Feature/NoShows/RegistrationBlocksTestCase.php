<?php

declare(strict_types=1);

namespace Tests\Feature\NoShows;

use App\Contracts\SignIn\SignInSessions;
use App\Enums\Catalogue\Permission;
use App\Enums\SignIn\SignInFactor;
use App\Models\Events\Event;
use App\Models\NoShows\RegistrationBlock;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Models\Registrations\Registration;
use App\Services\Permissions\RoleGrantService;
use App\Services\Scheduling\ScheduledJobEvents;
use App\Support\ActedBy;
use App\Support\Permissions\StartingRoles;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The base of the tests of deciding a block from registering (docs/design.md EVT-21): a person with a
 * block that waits, made by two counted no-shows at classes a week apart, the admins who read and decide
 * blocks, and the calls of each operation.
 */
abstract class RegistrationBlocksTestCase extends NoShowsTestCase
{
    /**
     * A person who missed two classes, so a block waits for the second.
     *
     * @param  ?Person  $person  Who; a new member when null.
     * @param  int  $classes  How many classes they miss, each a week after the one before.
     * @return array{0: Person, 1: RegistrationBlock, 2: list<Registration>} The person, the block that waits, and their no-shows.
     */
    protected function waitingBlock(?Person $person = null, int $classes = 2): array
    {
        $person ??= $this->member();
        $missed = [];
        for ($class = 0; $class < $classes; $class++) {
            $event = $this->aClass(3 + 7 * $class);
            $missed[] = $this->registered($event, $person);
            $this->submit($event);
        }
        $block = $this->stored(RegistrationBlock::class)->where('person_id', $person->id)->where('state', 'pending')->sole();

        return [$person, $block, $missed];
    }

    /**
     * The headers of an admin who reads and decides blocks and sees every person's name.
     *
     * @param  ?Person  $person  Who; a new adult when null.
     * @return array<string, string>
     */
    protected function decider(?Person $person = null): array
    {
        return $this->signedIn([Permission::EventsEventRegistrationClearNoShowExcuse, Permission::EventsEventRegistrationExcuseNoShow, Permission::EventsNoShowAppealDecline, Permission::EventsRegistrationBlockApprove, Permission::EventsRegistrationBlockDecline, Permission::EventsRegistrationBlockEnd, Permission::EventsRegistrationBlockView, Permission::EventsNoShowAppealView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView], person: $person)[1];
    }

    /**
     * The headers of an admin who reads blocks and sees every person's name, and decides none.
     *
     * @return array<string, string>
     */
    protected function reader(): array
    {
        return $this->signedIn([Permission::EventsRegistrationBlockView, Permission::EventsNoShowAppealView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView])[1];
    }

    /**
     * A person who holds a starting role, with a live second factor, and the header that names them.
     *
     * @param  string  $name  The role's starting name.
     * @return array<string, string>
     */
    protected function holding(string $name): array
    {
        $person = $this->people->withSignIn();
        $role = $this->stored(Role::class)->where('starting_key', StartingRoles::keyOf($name))->sole();
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($person, $role, null, ActedBy::system()));
        $made = $this->callers->signedIn($person);
        $this->app->make(SignInSessions::class)->prove($made['session'], SignInFactor::AuthenticatorCode);

        return $made['headers'];
    }

    /**
     * Approve a block.
     *
     * @param  RegistrationBlock|string  $block  The block, or its id.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    protected function approve(RegistrationBlock|string $block, array $as): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/registrationBlocks/'.self::idOf($block).'/approve', headers: $as);
    }

    /**
     * Decline a block.
     *
     * @param  RegistrationBlock|string  $block  The block, or its id.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    protected function decline(RegistrationBlock|string $block, array $as): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/registrationBlocks/'.self::idOf($block).'/decline', ['reason' => 'Called ahead both times.'], $as);
    }

    /**
     * End a block early.
     *
     * @param  RegistrationBlock|string  $block  The block, or its id.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    protected function end(RegistrationBlock|string $block, array $as): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/registrationBlocks/'.self::idOf($block).'/end', ['reason' => 'Spoke with them; it will not happen again.'], $as);
    }

    /**
     * Read a block.
     *
     * @param  RegistrationBlock|string  $block  The block, or its id.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    protected function read(RegistrationBlock|string $block, array $as): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/registrationBlocks/'.self::idOf($block), headers: $as);
    }

    /**
     * The ids of the blocks a list answers.
     *
     * @param  string  $query  The query, without its question mark.
     * @param  array<string, string>  $as  The caller's headers.
     * @return list<string>
     */
    protected function listed(string $query, array $as): array
    {
        return array_values(array_map(static fn (array $item): string => (string) $item['id'], (array) $this->callOperation('GET', '/api/v1/registrationBlocks?limit=200&'.$query, headers: $as)->assertStatus(200)->json('items')));
    }

    /**
     * Excuse a no-show through the API.
     *
     * @param  Registration  $registration  The registration.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    protected function excuseThrough(Registration $registration, array $as): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/eventRegistrations/'.$registration->public_id.'/excuseNoShow', ['reason' => 'Was in hospital that week.'], $as);
    }

    /**
     * Clear a no-show's excuse through the API.
     *
     * @param  Registration  $registration  The registration.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    protected function clearThrough(Registration $registration, array $as): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/eventRegistrations/'.$registration->public_id.'/clearNoShowExcuse', headers: $as);
    }

    /**
     * The block as stored now.
     *
     * @param  RegistrationBlock  $block  The block.
     */
    protected function fresh(RegistrationBlock $block): RegistrationBlock
    {
        return $this->stored(RegistrationBlock::class)->whereKey($block->id)->sole();
    }

    /**
     * How many hooks of one name the outbox holds about one block.
     *
     * @param  string  $hook  The hook's name.
     * @param  RegistrationBlock  $block  The block.
     */
    protected function hooksOfBlock(string $hook, RegistrationBlock $block): int
    {
        return DB::table('hook_outbox')->where('name', $hook)->whereRaw("ids->>'registrationBlockId' = ?", [$block->public_id])->count();
    }

    /**
     * The notices of one key the notifier was handed for one block, each as its recipient's row key and
     * its parameters.
     *
     * @param  string  $key  The notice's key.
     * @param  RegistrationBlock  $block  The block.
     * @return list<array{0: ?int, 1: array<string, string>}>
     */
    protected function noticesOfBlock(string $key, RegistrationBlock $block): array
    {
        $found = [];
        foreach ($this->notifier->sent as $sent) {
            if ($sent['key'] === $key && $sent['origin'] === $key.'.'.$block->public_id) {
                $found[] = [$sent['target']->recipient->person?->id, $sent['target']->parameters];
            }
        }

        return $found;
    }

    /**
     * The start of the organization's day some days after today, as an approval now writes the end.
     *
     * @param  int  $days  The days.
     */
    protected function dayStartAfter(int $days): CarbonImmutable
    {
        $zone = $this->app->make(ScheduledJobEvents::class)->organizationTimeZone();

        return CarbonImmutable::now($zone)->startOfDay()->addDays($days)->utc();
    }

    /**
     * The id of a block.
     *
     * @param  RegistrationBlock|string  $block  The block, or its id.
     */
    private static function idOf(RegistrationBlock|string $block): string
    {
        return is_string($block) ? $block : $block->public_id;
    }

    /**
     * The class a registration is for.
     *
     * @param  Registration  $registration  The registration.
     */
    protected function classOf(Registration $registration): Event
    {
        return $this->stored(Event::class)->whereKey($registration->event_id)->sole();
    }
}
