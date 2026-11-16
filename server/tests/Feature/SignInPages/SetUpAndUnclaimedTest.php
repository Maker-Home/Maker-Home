<?php

declare(strict_types=1);

namespace Tests\Feature\SignInPages;

use App\Contracts\People\PersonRecords;
use App\Contracts\People\SignInAddresses;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Integrations\PluginState;
use App\Enums\SignInPages\LinkType;
use App\Models\Claims\ClaimInvitation;
use App\Models\Imports\ImportLink;
use App\Models\Integrations\PluginRecord;
use App\Models\People\Person;
use App\Models\SignInPages\SignInLink;
use App\Services\SignInPages\LinkMessages;
use App\Services\SignInPages\SignInLinks;
use App\Support\People\NewPerson;
use App\Support\SignInPages\SignInPagesNotices;
use Database\Fixtures\MembershipFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The set-up link and a record the move brought that nobody has claimed (docs/design.md MEM-4, MIG-4,
 * W-72, SEC-16): choosing a first password from a set-up link emailed to the sign-in address confirms
 * that address while it is still the person's, and a link sent nowhere, or to another address, confirms
 * nothing; a sign-in link asked for an address that signs nobody in but that an unclaimed record holds
 * confirmed sends that record the invitation to claim it, once while it waits, and the page answers it
 * exactly as it answers an address on file and one nobody has.
 */
final class SetUpAndUnclaimedTest extends SignInPagesTestCase
{
    public function test_a_first_password_from_an_emailed_set_up_link_confirms_the_address_it_was_sent_to(): void
    {
        $person = $this->joined();
        $this->app->make(LinkMessages::class)->sendSetUp($person);
        $link = $this->linkSentTo(SignInPagesNotices::SET_UP_LINK, $this->addressOf($person));
        $this->assertSame($this->addressOf($person), (new SignInLink)->newQuery()->where('person_id', $person->id)->sole()->new_address);
        $this->browse('GET', $link);
        $this->assertNull($this->confirmedAt($person), 'Opening the link confirms nothing.');

        $set = $this->browse('POST', '/signIn/newPassword', ['password' => self::PASSWORD, 'passwordAgain' => self::PASSWORD]);

        $this->assertSame('/signIn/security', $this->pathOf($set));
        $this->assertNotNull($this->confirmedAt($person));
    }

    public function test_a_set_up_link_sent_nowhere_or_to_another_address_confirms_nothing(): void
    {
        $links = $this->app->make(SignInLinks::class);
        $printed = $this->joined();
        $elsewhere = $this->joined();
        $issued = [
            [$printed, $links->issue($printed, LinkType::SetUp)],
            [$elsewhere, $links->issue($elsewhere, LinkType::SetUp, newAddress: 'someone-else-'.Str::lower(Str::random(8)).'@example.org')],
        ];

        foreach ($issued as [$person, $link]) {
            $this->cookie = null;
            $this->browse('GET', self::linkPath($link->address));
            $this->assertSame('/signIn/security', $this->pathOf($this->browse('POST', '/signIn/newPassword', ['password' => self::PASSWORD, 'passwordAgain' => self::PASSWORD])));
            $this->assertNull($this->confirmedAt($person));
        }
    }

    public function test_a_sign_in_link_asked_for_an_unclaimed_records_address_invites_it_to_claim_and_is_answered_as_any_other(): void
    {
        $known = $this->people->withSignIn();
        $brought = $this->brought(seen: true);
        $broughtAddress = $this->onFile($brought);
        $unknown = 'nobody-'.Str::lower(Str::random(10)).'@example.org';
        $invitationsBefore = (new ClaimInvitation)->newQuery()->count();
        $answers = [];
        foreach ([$this->addressOf($known), $broughtAddress, $unknown] as $address) {
            $this->cookie = null;
            $before = $this->waitingJobs();
            $answer = $this->browse('POST', '/signIn/link', ['address' => $address]);
            $page = $this->follow($answer);
            $answers[] = [$answer->getStatusCode(), $this->pathOf($answer), (string) preg_replace('/name="_token" value="[^"]+"/', '', (string) $page->getContent()), $this->waitingJobs() - $before];
        }

        $this->assertSame($answers[0], $answers[1], 'An unclaimed record\'s address is answered as an address on file.');
        $this->assertSame($answers[0], $answers[2], 'And as an address nobody has.');
        $this->assertSame(1, $answers[0][3], 'Each pushed one job, and nothing else was done there.');
        $this->assertSame($invitationsBefore, (new ClaimInvitation)->newQuery()->count(), 'Nothing is decided by the page itself.');
        $this->workQueue();

        $this->assertCount(1, $this->notifier->to(SignInPagesNotices::CLAIM_LINK, $broughtAddress));
        $this->assertSame([], $this->notifier->to(SignInPagesNotices::SIGN_IN_LINK, $broughtAddress));
        $this->assertCount(1, $this->notifier->to(SignInPagesNotices::SIGN_IN_LINK, $this->addressOf($known)));
        $this->assertCount(2, $this->notifier->sent, 'Nothing goes to the address nobody has.');
        $this->assertNotNull((new ClaimInvitation)->newQuery()->where('person_id', $brought->id)->sole()->sign_in_link_id);

        $this->cookie = null;
        $this->browse('POST', '/signIn/link', ['address' => strtoupper($broughtAddress)]);
        $this->workQueue();
        $this->assertSame(1, (new ClaimInvitation)->newQuery()->where('person_id', $brought->id)->count(), 'While its link works, asking again invites nobody again.');
        $this->assertCount(1, $this->notifier->to(SignInPagesNotices::CLAIM_LINK, $broughtAddress));
    }

    public function test_an_unclaimed_record_whose_address_nobody_proved_or_who_was_not_seen_is_sent_nothing(): void
    {
        $unproved = $this->brought(seen: true, confirmed: false);
        $unseen = $this->brought(seen: false);

        foreach ([$unproved, $unseen] as $person) {
            $this->cookie = null;
            $this->browse('POST', '/signIn/link', ['address' => $this->onFile($person)]);
        }
        $this->workQueue();

        $this->assertSame([], $this->notifier->sent);
        $this->assertSame(0, (new ClaimInvitation)->newQuery()->whereIn('person_id', [$unproved->id, $unseen->id])->count());
    }

    /**
     * A person as joining online leaves them: a first sign-in address, not yet confirmed, and no password.
     */
    private function joined(): Person
    {
        $person = $this->people->person();
        $address = $this->onFile($person);
        DB::transaction(fn (): mixed => $this->app->make(SignInAddresses::class)->giveFirst($person, $address));
        $this->assertNull($this->confirmedAt($person));

        return $person;
    }

    /**
     * A record the move brought, with no sign-in.
     *
     * @param  bool  $seen  Whether a membership in good standing covers them now, so an invitation may go.
     * @param  bool  $confirmed  Whether the address on file counts as confirmed, as the move's does.
     */
    private function brought(bool $seen, bool $confirmed = true): Person
    {
        $address = 'brought-'.Str::lower(Str::random(10)).'@example.org';
        $person = DB::transaction(fn (): Person => $this->app->make(PersonRecords::class)->create(new NewPerson('Sample Brought '.Str::random(6), email: $address, emailConfirmed: $confirmed)));
        DB::transaction(static function () use ($person): void {
            $source = new PluginRecord(['name' => 'Source'.Str::random(8), 'state' => PluginState::InUse, 'manifest_version' => '1.0.0', 'manifest_hash' => str_repeat('a', 64)]);
            $source->save();
            (new ImportLink(['plugin_id' => $source->id, 'type' => ImportLinkType::Person, 'source_reference' => 'p-'.Str::random(10), 'person_id' => $person->id]))->save();
        });
        if ($seen) {
            $this->app->make(MembershipFixture::class)->inGoodStanding(holder: $person);
        }

        return $person;
    }

    /**
     * The address on file for a person's messages.
     *
     * @param  Person  $person  The person.
     */
    private function onFile(Person $person): string
    {
        $address = $this->app->make(PersonRecords::class)->email($person)?->value;
        $this->assertIsString($address);

        return $address;
    }

    /**
     * When the person's sign-in address was confirmed; null while it is not.
     *
     * @param  Person  $person  The person.
     */
    private function confirmedAt(Person $person): ?\DateTimeInterface
    {
        return $this->app->make(SignInAddresses::class)->of($person)?->confirmed_at;
    }
}
