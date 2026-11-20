<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Contracts\ActorContext;
use App\Contracts\Capabilities\ImportedRecord;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Integrations\ImportType;
use App\Models\Events\Event;
use App\Models\Imports\ImportLink;
use App\Models\Payments\Charge;
use App\Services\Imports\EventImport;
use App\Services\Registrations\RegistrationNotices;
use App\Support\Audit\Actor;
use App\Support\Imports\ImportEventsRead;
use App\Support\Imports\ImportFields;
use App\Support\Imports\ImportTally;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Registrations\RegistrationsTestCase;

/**
 * An event an import brought is a live event here (docs/design.md MIG-6, EVT-3, PAY-16): a member
 * registers for it and pays its member's price, copied from the source, as for any event, and the
 * payment confirms the registration. Bringing it charged nobody; the registration is the member's own act.
 * A run that moves it tells each person registered here once, with the notice a move by an admin sends,
 * and announces nothing; an event with no registration here tells nobody, nor does a run that moves
 * nothing.
 */
final class ImportedEventRegistrationTest extends RegistrationsTestCase
{
    public function test_a_member_registers_for_an_imported_event_and_pays_its_members_price_as_for_any_event(): void
    {
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $charges = $this->stored(Charge::class)->count();
        $event = $this->imported(1800);
        $this->assertSame($charges, $this->stored(Charge::class)->count(), 'Bringing it charged nobody.');
        $headers = [...$as, 'Idempotency-Key' => 'register-'.$this->unknownId()->value];

        $response = $this->callOperation('POST', '/api/v1/people/'.$member->public_id.'/eventRegistrations', ['eventId' => $event->public_id, ...$this->shownTotal($event, $member)], $headers)->assertStatus(201);

        $response->assertJsonPath('registrations.0.state', 'awaitingPayment')->assertJsonPath('registrations.0.priceFor', 'member')
            ->assertJsonPath('charge.state', 'ordered')->assertJsonPath('charge.amount.amount', 1800);
        $this->work();
        $this->callOperation('GET', '/api/v1/eventRegistrations/'.$response->json('registrations.0.id'), headers: $as)->assertStatus(200)->assertJsonPath('state', 'confirmed');
    }

    public function test_a_run_that_moves_an_imported_event_tells_each_person_registered_here_once_and_announces_nothing(): void
    {
        $member = $this->member();
        $outsideId = 'ev-'.bin2hex(random_bytes(4));
        $event = $this->imported(1800, $outsideId);
        $registration = $this->registrations->registered($event, $member)->registrations[0];
        $this->work();
        $hooks = DB::table('hook_outbox')->count();

        $this->imported(1800, $outsideId, 11);

        $this->assertSame([RegistrationNotices::CHANGED], array_values(array_filter($this->noticesFor($registration->public_id), static fn (string $key): bool => $key === RegistrationNotices::CHANGED)), 'Told once.');
        $this->assertSame($hooks, DB::table('hook_outbox')->count(), 'Nothing is announced.');
        $this->assertTrue($this->app->make(RegistrationNotices::class)->send(RegistrationNotices::CHANGED, $registration->public_id, 'sample-move'));
        $sent = end($this->notifier->sent);
        $this->assertIsArray($sent);
        $this->assertSame(rtrim(EventImport::MOVE_REASON, '.'), $sent['target']->parameters['reason']);
        $this->assertSame('The sample hall', $sent['target']->parameters['where']);

        $this->imported(1800, $outsideId, 11);

        $this->assertCount(1, array_filter($this->noticesFor($registration->public_id), static fn (string $key): bool => $key === RegistrationNotices::CHANGED), 'A run that moves nothing tells nobody.');
    }

    public function test_a_run_that_moves_an_imported_event_with_no_registration_here_tells_nobody(): void
    {
        $outsideId = 'ev-'.bin2hex(random_bytes(4));
        $this->imported(1800, $outsideId);
        $notices = $this->noticeJobs();

        $this->imported(1800, $outsideId, 11);

        $this->assertSame($notices, $this->noticeJobs());
    }

    /**
     * How many notices of a registration wait to be sent.
     */
    private function noticeJobs(): int
    {
        return DB::table('jobs')->where('payload', 'like', '%SendRegistrationNotice%')->count();
    }

    /**
     * An event brought, or changed where it is linked already, by an import run from a source's record:
     * published, with a member's price and a nonmember's.
     *
     * @param  int  $memberPrice  The member's price, in minor units.
     * @param  ?string  $outsideId  The source's id for it; a new one when null.
     * @param  int  $days  How many days on it starts.
     */
    private function imported(int $memberPrice, ?string $outsideId = null, int $days = 10): Event
    {
        $start = CarbonImmutable::instance($this->at($days));
        $record = new ImportedRecord(ImportType::Events, $outsideId ?? 'ev-'.bin2hex(random_bytes(4)), [
            ImportFields::TITLE => 'Sample Imported Event',
            ImportFields::PLACE => 'The sample hall',
            ImportFields::AUDIENCE => ImportFields::AUDIENCE_EVERYONE,
            ImportFields::MEMBER_PRICE => $memberPrice,
            ImportFields::NONMEMBER_PRICE => $memberPrice + 1000,
            ImportFields::SEAT_LIMIT => 5,
            ImportFields::STARTS_AT => $start->format(\DateTimeInterface::ATOM),
            ImportFields::ENDS_AT => $start->addHours(2)->format(\DateTimeInterface::ATOM),
            ImportFields::meetingField(0, ImportFields::STARTS_AT) => $start->format(\DateTimeInterface::ATOM),
            ImportFields::meetingField(0, ImportFields::ENDS_AT) => $start->addHours(2)->format(\DateTimeInterface::ATOM),
            ImportFields::tagField(0) => $this->category->name,
        ]);
        $import = new Actor(origin: ActorOrigin::Import, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: 'importRun:sample');
        $tally = new ImportTally;
        $pluginId = $this->plugin->recordId;
        $this->assertNotNull($pluginId);
        $this->app->make(ActorContext::class)->actingAs($import, function () use ($pluginId, $record, $tally): bool {
            $this->app->make(EventImport::class)->placeAll($pluginId, new ImportEventsRead([$record], [$record->outsideId => $record], [], false, CarbonImmutable::now()), $tally);

            return true;
        });
        $link = $this->stored(ImportLink::class)->where('plugin_id', $pluginId)->where('type', ImportLinkType::Event->value)->where('source_reference', $record->outsideId)->sole();

        return $this->stored(Event::class)->whereKey($link->event_id)->sole();
    }
}
