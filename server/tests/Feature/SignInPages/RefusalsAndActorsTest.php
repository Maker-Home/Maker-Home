<?php

declare(strict_types=1);

namespace Tests\Feature\SignInPages;

use App\Enums\RateLimits\SecurityEventType;
use App\Models\SignIn\SignInSession;
use App\Services\SignInPages\AddressFingerprints;
use App\Support\SignInPages\SignInPagesNotices;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Psr\Log\LoggerInterface;
use Tests\Support\MemoryLogger;

/**
 * Who the trail and the watch see on the sign-in pages (docs/design.md AUD-1, AUD-3, SEC-28): a wrong
 * password is logged as a warning and counted as a security event against the caller's address and the
 * fingerprint of the address it was typed for, with
 * the same work for an address on file and one that is not, and never with the address or the password;
 * and what a signed-in person does on their own pages is theirs in the trail, naming the session it
 * was done in, with the password they typed recorded as a reauthentication of its own.
 */
final class RefusalsAndActorsTest extends SignInPagesTestCase
{
    public function test_a_wrong_password_is_logged_and_counted_the_same_for_a_known_and_an_unknown_address(): void
    {
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $known = $this->addressOf($person);
        $unknown = 'nobody-'.Str::lower(Str::random(10)).'@example.org';

        $this->signInWithPassword($known, 'not the password at all');
        $this->signInWithPassword($unknown, 'not the password at all');

        $warnings = array_values(array_filter($log->entries(), static fn (array $entry): bool => $entry['level'] === 'warning' && $entry['message'] === 'Wrong password on a sign-in page'));
        $this->assertCount(2, $warnings);
        $this->assertSame($person->public_id, $warnings[0]['context']['personId']);
        $this->assertNull($warnings[1]['context']['personId']);
        $this->assertSame($this->app->make(AddressFingerprints::class)->of($unknown), $warnings[1]['context']['addressFingerprint']);
        $this->assertNotSame(hash('sha256', $unknown), $warnings[1]['context']['addressFingerprint'], 'The fingerprint is keyed, so a list of addresses does not confirm it.');
        $logged = (string) json_encode($log->entries());
        $this->assertStringNotContainsString($known, $logged);
        $this->assertStringNotContainsString($unknown, $logged);
        $this->assertStringNotContainsString('not the password at all', $logged);
        $this->assertSame(2, (int) DB::table('security_events')->where('type', SecurityEventType::WrongPassword->value)->where('subject', $this->browserAddress)->sum('count'));

        $this->signInWithPassword($known);
        $this->assertSame(2, (int) DB::table('security_events')->where('type', SecurityEventType::WrongPassword->value)->where('subject', $this->browserAddress)->sum('count'), 'A right password is not counted.');
    }

    public function test_wrong_passwords_for_one_address_from_two_sources_are_counted_against_its_fingerprint_and_not_the_address(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $known = $this->addressOf($person);
        $fingerprint = $this->app->make(AddressFingerprints::class)->of(mb_strtoupper($known));

        $this->signInWithPassword($known, 'not the password at all');
        $this->browserAddress = self::randomAddress('2001:db8:21', '8');
        $this->signInWithPassword($known, 'not the password either');

        $this->assertSame(2, (int) DB::table('security_events')->where('type', SecurityEventType::WrongPasswordForAddress->value)->where('subject', $fingerprint)->sum('count'), 'Two sources guessing at one account are one count.');
        $this->assertSame(0, DB::table('security_events')->where('subject', $known)->count(), 'The address itself is never a subject.');
        $this->assertSame(0, DB::table('security_events')->where('subject', hash('sha256', mb_strtolower($known)))->count(), 'Nor its bare hash.');
    }

    public function test_a_change_on_the_security_page_is_the_signed_in_persons_naming_their_session(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $this->signInWithPassword($this->addressOf($person));
        $session = $this->openSessionsOf($person)[0];
        $this->travel(5)->minutes();

        $this->browse('POST', '/signIn/security/password', ['currentPassword' => self::PASSWORD, 'password' => 'a password of their own', 'passwordAgain' => 'a password of their own']);

        $entry = DB::table('audit_entries')->where('record_type', 'password')->where('action', 'updated')->orderByDesc('sequence')->first();
        $this->assertNotNull($entry);
        $this->assertSame('person', $entry->actor_type);
        $this->assertSame($person->public_id, $entry->actor_person_id);
        $this->assertSame($session->public_id, $entry->sign_in_session_id);
        $proven = (new SignInSession)->newQuery()->whereKey($session->id)->firstOrFail()->password_proven_at;
        $this->assertNotNull($proven);
        $this->assertTrue($proven->greaterThan($session->password_proven_at ?? $session->created_at), 'The password typed is recorded as a reauthentication of its own.');

        $this->browse('POST', '/signIn/signOut');
        $ended = DB::table('audit_entries')->where('record_type', 'signInSession')->where('record_public_id', $session->public_id)->orderByDesc('sequence')->first();
        $this->assertNotNull($ended);
        $this->assertSame($person->public_id, $ended->actor_person_id, 'Signing out is the person\'s.');
    }

    public function test_a_reauthentication_given_by_its_emailed_link_is_the_signed_in_persons_naming_their_session(): void
    {
        $signedIn = $this->browserSignedIn();
        $reauthenticationId = $this->reauthenticationAskedFor($this->browserToken($signedIn['session']));
        $this->browse('POST', '/signIn/reauthentication/'.$reauthenticationId.'/link');
        $this->browse('GET', $this->linkSentTo(SignInPagesNotices::REAUTHENTICATION_LINK, $this->addressOf($signedIn['person'])));

        $this->browse('POST', '/signIn/reauthenticationLink');

        $entry = DB::table('audit_entries')->where('record_public_id', $reauthenticationId)->where('action', 'updated')->orderByDesc('sequence')->first();
        $this->assertNotNull($entry, 'The reauthentication was given.');
        $this->assertSame('person', $entry->actor_type);
        $this->assertSame($signedIn['person']->public_id, $entry->actor_person_id);
        $this->assertSame($signedIn['session']->public_id, $entry->sign_in_session_id);
    }

    public function test_signing_in_is_the_systems_doing_at_the_page(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);

        $this->signInWithPassword($this->addressOf($person));

        $session = $this->openSessionsOf($person)[0];
        $made = DB::table('audit_entries')->where('record_type', 'signInSession')->where('record_public_id', $session->public_id)->where('action', 'created')->first();
        $this->assertNotNull($made);
        $this->assertSame('system', $made->actor_type);
    }
}
