<?php

declare(strict_types=1);

namespace Tests\Feature\Sessions;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Permission;
use App\Enums\Sessions\SessionRegistration;

/**
 * Whether a session asks agreements, `agreementsAsked`, is its program's (docs/design.md EVT-1, AGR-4, P6): a
 * class always asks them, so its program answers true and is refused false, and its session answers true; a
 * program of type event says whether it asks them, and its session answers what the program says, at each
 * read, a change of the program included.
 */
final class AgreementsAskedTest extends SessionsTestCase
{
    public function test_a_session_answers_its_programs_agreements_asked_and_a_class_always_asks_them(): void
    {
        [, $programs] = $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramEdit, Permission::EventsProgramView]);
        [, $reader] = $this->signedIn(self::everyPermissionOf([Area::Events]));
        $key = fn (): array => [...$programs, 'Idempotency-Key' => 'asked-'.$this->unknownId()->value];

        $this->callOperationFromRead('POST', '/api/v1/programs', ['type' => 'class', 'name' => 'Asks nothing', 'agreementsAsked' => false], $key())->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $class = $this->ground->twoPriceProgram($this->money(0), $this->money(0), $this->money(0));
        $this->callOperation('GET', '/api/v1/programs/'.$class->id, headers: $programs)->assertStatus(200)->assertJsonPath('agreementsAsked', true);
        $classSession = $this->sessions->event('A class', [$this->ground->category()], self::elsewhere(), $this->at(5), ['programId' => $class->id]);
        $this->assertTrue($this->callOperation('GET', '/api/v1/sessions/'.$classSession->public_id, headers: $reader)->assertStatus(200)->json('agreementsAsked'));

        $session = $this->sessions->event('Open evening', [$this->ground->category()], self::elsewhere(), $this->at(6), ['registration' => SessionRegistration::None, 'agreementsAsked' => false]);
        $path = '/api/v1/sessions/'.$session->public_id;
        $this->assertFalse($this->callOperation('GET', $path, headers: $reader)->assertStatus(200)->json('agreementsAsked'));
        $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$this->programIdOf($session), ['agreementsAsked' => true], $programs)->assertStatus(200)->assertJsonPath('agreementsAsked', true);
        $this->assertTrue($this->callOperation('GET', $path, headers: $reader)->assertStatus(200)->json('agreementsAsked'), 'A session reads its program\'s at each answer.');
    }
}
