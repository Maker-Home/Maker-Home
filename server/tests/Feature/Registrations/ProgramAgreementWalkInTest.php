<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Models\Programs\Program;
use App\Models\Registrations\CheckIn;
use App\Models\Registrations\Registration;
use App\Services\Registrations\CheckIns;
use App\Support\System\SystemSettings;
use Tests\ApiTestCase;
use Tests\Support\Agreements\TestAgreements;
use Tests\Support\Registrations\ProgramAgreementsAsked;

/**
 * What a class asks to be signed, at a walk-in code (docs/design.md CNT-7, EVT-40, AGR-6): the code's read
 * names the agreement and the program's agreement still to sign, each by its title, as the event's own answer does, in an organization
 * whose time zone is not UTC; a person let in with it registers without either, and is held at the check-in
 * until the last is current.
 */
final class ProgramAgreementWalkInTest extends WalkInsTestCase
{
    use ProgramAgreementsAsked;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->settings->set(SystemSettings::ORGANIZATION_TIME_ZONE, 'America/New_York');
    }

    public function test_the_code_names_each_still_to_sign_and_a_walk_in_is_held_until_the_last_is_current(): void
    {
        $session = $this->twoPriceClass(0, 0, 0);
        $rules = $this->askProgramAgreement($session, $this->stored(Program::class)->whereKey($session->program_id)->firstOrFail());
        $teacher = $this->people->withSignIn();
        $this->teach($session, [$teacher]);
        $person = $this->people->withSignIn();
        $code = $this->code($session, $teacher);
        $toSign = fn (): mixed => ApiTestCase::withoutTags($this->callOperation('GET', '/api/v1/walkInCodes/'.$code['id'].'?secret='.urlencode($code['secret']), headers: $this->signedIn(person: $person)[1])->assertStatus(200)->json('yours.toSign'));

        $placeAgreement = ['documentId' => $this->placeAgreement->public_id, 'versionNumber' => 1, 'title' => $this->app->make(TestAgreements::class)->currentVersions([$this->placeAgreement])[$this->placeAgreement->id]->title];
        $this->assertSame([$placeAgreement, ['documentId' => $rules->public_id, 'versionNumber' => 1, 'title' => 'Laser safety rules']], ApiTestCase::withoutTags($toSign()), 'Before either, each by its title.');
        $this->signDocument($rules, $person);
        $this->assertSame([$placeAgreement], ApiTestCase::withoutTags($toSign()), 'After the program\'s agreement.');

        $this->answered($this->registerWith($person, $session, $code), 201, 'registers with the code, the agreement unsigned');
        $registration = $this->stored(Registration::class)->where('session_id', $session->id)->where('person_id', $person->id)->sole();
        $this->travelTo($session->starts_at);
        $arrived = $this->callOperation('POST', '/api/v1/sessions/'.$session->public_id.'/checkIns', ['registrationId' => $registration->public_id], $this->signedIn(person: $teacher)[1])->assertStatus(201)->assertJsonPath('checkedInAt', null);
        $this->assertSame([$this->placeAgreement->public_id], array_column((array) $arrived->json('toSign'), 'documentId'), 'Held on the agreement alone.');

        $this->signAgreement($person);
        $this->app->make(CheckIns::class)->followSignature($person);

        $this->assertNotNull($this->stored(CheckIn::class)->where('public_id', (string) $arrived->json('id'))->sole()->checked_in_at, 'The last current, they are checked in.');
    }
}
