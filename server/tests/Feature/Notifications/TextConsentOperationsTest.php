<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Notifications\NotificationTextConsentEnding;
use App\Models\Notifications\TextConsent;
use App\Support\Notifications\TextSettings;

/**
 * A person's consent to texts, through its operations (docs/design.md MSG-9, ADM-10, SEC-10, SEC-62):
 * reading the wording with its version, agreeing at one's own confirmed number with the version shown,
 * which is kept with the wording, and withdrawing, which keeps the consent ended; a number that is not
 * confirmed and a wording changed since it was shown are refused; another person's consent is answered as
 * a person who does not exist.
 */
final class TextConsentOperationsTest extends NotificationChoicesTestCase
{
    /** The fields of a consent's answer, in their order. */
    private const array FIELDS = ['etag', 'wording', 'wordingVersion', 'consented', 'phone', 'consentedWordingVersion', 'place', 'givenAt', 'mayBeTexted'];

    public function test_a_person_reads_the_wording_agrees_at_their_confirmed_number_and_withdraws(): void
    {
        [$person, $own] = $this->signedIn([Permission::MessagesNotificationPreferenceView, Permission::MessagesTextConsentView, Permission::MessagesTextConsentMineEdit, Permission::MessagesTextConsentDelete]);
        $number = $this->phone($person, '+1 555 010 4490');
        $path = "/api/v1/people/{$person->public_id}/textConsent";

        $read = $this->callOperation('GET', $path, headers: $own);
        $given = $this->callOperation('PUT', $path, ['phone' => $number, 'wordingVersion' => $read->json('wordingVersion')], $this->withTagOf($path, $own));
        $again = $this->callOperation('PUT', $path, ['phone' => '+15550104490', 'wordingVersion' => $read->json('wordingVersion')], $this->withTagOf($path, $own));
        $withdrawn = $this->callOperation('DELETE', $path, headers: $this->withTagOf($path, $own));
        $withdrawnAgain = $this->callOperation('DELETE', $path, headers: $this->withTagOf($path, $own));

        $read->assertStatus(200)->assertJsonPath('wording', TextSettings::DEFAULT_CONSENT_WORDING)
            ->assertJsonPath('wordingVersion', TextSettings::versionOf(TextSettings::DEFAULT_CONSENT_WORDING))
            ->assertJsonPath('consented', false)->assertJsonPath('phone', null)->assertJsonPath('mayBeTexted', false);
        $this->assertSame(self::FIELDS, array_keys((array) $read->json()));
        $this->assertSame('no-store', $read->headers->get('Cache-Control'), 'A person\'s consent is never stored along the way.');
        $given->assertStatus(200)->assertJsonPath('consented', true)->assertJsonPath('phone', '+15550104490')->assertJsonPath('place', 'portal')->assertJsonPath('mayBeTexted', true);
        $this->assertSame('no-store', $given->headers->get('Cache-Control'));
        $again->assertStatus(200)->assertJsonPath('givenAt', $given->json('givenAt'));
        $withdrawn->assertStatus(200)->assertJsonPath('consented', false)->assertJsonPath('mayBeTexted', false);
        $withdrawnAgain->assertStatus(200)->assertJsonPath('consented', false);
        $this->assertSame(1, (new TextConsent)->newQuery()->where('person_id', $person->id)->count(), 'The same consent given again is one consent.');
        $consent = (new TextConsent)->newQuery()->where('person_id', $person->id)->firstOrFail();
        $this->assertSame(TextSettings::DEFAULT_CONSENT_WORDING, $consent->wording, 'The wording shown is kept with the consent.');
        $this->assertSame(NotificationTextConsentEnding::Withdrawn, $consent->ending, 'A withdrawn consent is kept, ended.');
    }

    public function test_a_number_not_confirmed_and_a_wording_changed_since_it_was_shown_are_refused_and_record_nothing(): void
    {
        [$person, $own] = $this->signedIn([Permission::MessagesTextConsentMineEdit]);
        $path = "/api/v1/people/{$person->public_id}/textConsent";
        $unconfirmed = $this->phone($person, confirmed: false);
        $version = TextSettings::versionOf(TextSettings::DEFAULT_CONSENT_WORDING);

        $this->callOperation('PUT', $path, ['phone' => $unconfirmed, 'wordingVersion' => $version], $this->withTagOf($path, $own))
            ->assertStatus(422)->assertJsonPath('error.code', 'phoneNotConfirmed')->assertJsonStructure(['error' => ['fields' => ['phone']]]);
        $confirmed = $this->phone($person);
        $this->callOperation('PUT', $path, ['phone' => '+1 555 000 0001', 'wordingVersion' => $version], $this->withTagOf($path, $own))
            ->assertStatus(422)->assertJsonPath('error.code', 'phoneNotConfirmed');
        $this->settings->set(TextSettings::CONSENT_WORDING, 'Reworded terms for texts.');
        $this->callOperation('PUT', $path, ['phone' => $confirmed, 'wordingVersion' => $version], $this->withTagOf($path, $own))
            ->assertStatus(409)->assertJsonPath('error.code', 'consentWordingChanged')->assertJsonStructure(['error' => ['fields' => ['wordingVersion']]]);
        $this->callOperation('PUT', $path, ['phone' => $confirmed, 'wordingVersion' => $version, 'givenAt' => 'now'], $this->withTagOf($path, $own))
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['givenAt']]]);

        $this->assertSame(0, (new TextConsent)->newQuery()->where('person_id', $person->id)->count());
    }

    public function test_a_new_number_withdraws_the_consent_held(): void
    {
        [$person, $own] = $this->signedIn([Permission::MessagesTextConsentMineEdit]);
        $path = "/api/v1/people/{$person->public_id}/textConsent";
        $first = $this->phone($person);
        $this->callOperation('PUT', $path, ['phone' => $first, 'wordingVersion' => TextSettings::versionOf(TextSettings::DEFAULT_CONSENT_WORDING)], $this->withTagOf($path, $own))
            ->assertStatus(200)->assertJsonPath('place', 'portal');
        $second = $this->phone($person);

        $this->callOperation('PUT', $path, ['phone' => $second, 'wordingVersion' => TextSettings::versionOf(TextSettings::DEFAULT_CONSENT_WORDING)], $this->withTagOf($path, $own))->assertStatus(200);

        $this->assertSame(2, (new TextConsent)->newQuery()->where('person_id', $person->id)->count());
        $this->assertSame(NotificationTextConsentEnding::Withdrawn, (new TextConsent)->newQuery()->where('person_id', $person->id)->orderBy('id')->firstOrFail()->ending);
        $this->assertNull((new TextConsent)->newQuery()->where('person_id', $person->id)->orderByDesc('id')->firstOrFail()->withdrawn_at);
    }

    public function test_a_hand_over_gives_no_consent_to_texts_since_it_is_not_one_of_its_forms(): void
    {
        [$person, $handOver] = $this->signedIn([Permission::MessagesTextConsentMineEdit], TokenScope::HandOver);
        $number = $this->phone($person);

        $this->callOperation('PUT', "/api/v1/people/{$person->public_id}/textConsent", ['phone' => $number, 'wordingVersion' => TextSettings::versionOf(TextSettings::DEFAULT_CONSENT_WORDING)], $this->withTagOf("/api/v1/people/{$person->public_id}/textConsent", $handOver))
            ->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');

        $this->assertSame(0, (new TextConsent)->newQuery()->where('person_id', $person->id)->count());
    }

    public function test_another_persons_consent_is_refused_as_nobodys_unless_the_permission_function_reaches_them(): void
    {
        $subject = $this->people->person();
        $number = $this->phone($subject);
        $this->consent($subject, $number);
        $all = [Permission::MessagesNotificationPreferenceView, Permission::MessagesTextConsentView, Permission::MessagesTextConsentMineEdit, Permission::MessagesTextConsentDelete];
        [, $asStranger] = $this->signedIn($all);
        [$admin, $asAdmin] = $this->signedIn($all);
        $this->permissions->authorize($admin->publicId(), $subject->public_id);
        $path = "/api/v1/people/{$subject->public_id}/textConsent";

        foreach ([['GET', null], ['PUT', ['phone' => $number, 'wordingVersion' => TextSettings::versionOf(TextSettings::DEFAULT_CONSENT_WORDING)]], ['DELETE', null]] as [$method, $body]) {
            $missing = $this->callOperation($method, "/api/v1/people/{$this->unknownId()->value}/textConsent", $body, $asStranger);
            $notTheirs = $this->callOperation($method, $path, $body, $asStranger);
            $notTheirs->assertStatus(403);
            $this->assertSame($missing->json('error'), $notTheirs->json('error'), "{$method} answers another person's consent as no person.");
        }
        $this->assertNotNull((new TextConsent)->newQuery()->where('person_id', $subject->id)->whereNull('withdrawn_at')->first(), 'Nothing the stranger sent withdrew it.');
        $this->callOperation('GET', $path, headers: $asAdmin)->assertStatus(200)->assertJsonPath('consented', true);
        $this->callOperation('DELETE', $path, headers: $this->withTagOf($path, $asAdmin))->assertStatus(200)->assertJsonPath('consented', false);
    }
}
