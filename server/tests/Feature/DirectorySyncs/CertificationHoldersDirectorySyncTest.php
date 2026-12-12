<?php

declare(strict_types=1);

namespace Tests\Feature\DirectorySyncs;

use App\Contracts\Certifications\CertificationRepository;
use App\Enums\Certifications\RenewalMethod;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Certifications\Certification;
use App\Models\DirectorySyncs\DirectorySync;
use App\Models\People\Person;
use App\Services\Certifications\Certifications;
use App\Services\DirectorySyncs\DirectorySyncs;
use App\Support\Certifications\CertificationDetails;
use App\Support\DirectorySyncs\DirectorySyncWriting;
use App\Support\PeopleSets\PeopleSetChoice;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;
use Tests\Support\Integrations\FakeMessageTransportPlugin;

/**
 * A directory sync that follows the holders of a certification keeps to the holdings that count, current
 * or due for renewal (docs/design.md SLK-4, CERT-6): an expired holder, who still reads the certification's
 * documents (CNT-7), is not added to it.
 */
final class CertificationHoldersDirectorySyncTest extends DirectorySyncsTestCase
{
    public function test_an_expired_holder_is_not_added_to_a_channel_for_the_certification_s_holders(): void
    {
        $now = CarbonImmutable::now()->setTime(12, 0);
        $this->travelTo($now);
        $certification = $this->actors->actingAs(FakeActorContext::person(), fn (): Certification => DB::transaction(fn (): Certification => $this->app->make(Certifications::class)->create(
            new CertificationDetails('Certification '.bin2hex(random_bytes(4)), '', null, 30, 5, 10, [RenewalMethod::Grant], null, null),
        )));
        $current = $this->people->person();
        $expired = $this->people->person();
        $this->travelTo($now->subDays(33));
        $this->grant($expired, $certification);
        $this->travelTo($now);
        $this->grant($current, $certification);
        $chat = $this->keeper();
        $currentAccount = $this->tieChat($current, $chat);
        $this->tieChat($expired, $chat);
        $channelId = $this->channelId();
        $channel = $this->actors->actingAs(FakeActorContext::person(), fn (): mixed => DB::transaction(fn (): mixed => $this->app->make(DirectorySyncs::class)->create(
            new DirectorySyncWriting($chat->id->value, new PeopleSetChoice(PeopleSetKey::CertificationHolders, $certification->public_id), $channelId, null, false),
        )));
        $this->assertInstanceOf(DirectorySync::class, $channel);

        $this->assertTrue($this->syncOnce($channel));

        $expected = [FakeMessageTransportPlugin::OWN_ACCOUNT, $currentAccount];
        sort($expected);
        $this->assertSame($expected, $this->membersOf($channelId), 'The current holder is added, and the expired one is not.');
    }

    /**
     * Grant a person a certification by hand, now, as the certifications part grants it to another part.
     *
     * @param  Person  $person  The person.
     * @param  Certification  $certification  The certification.
     */
    private function grant(Person $person, Certification $certification): void
    {
        $grants = $this->app->make(CertificationRepository::class);
        $this->assertTrue($this->actors->actingAs(FakeActorContext::person(), fn (): mixed => DB::transaction(fn (): mixed => $grants->grant(null, $person, $grants->findForUpdate($certification->id) ?? $certification))));
    }
}
