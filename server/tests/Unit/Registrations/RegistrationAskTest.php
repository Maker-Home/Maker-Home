<?php

declare(strict_types=1);

namespace Tests\Unit\Registrations;

use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\Sessions\Session;
use App\Support\Registrations\RegistrationAsk;
use PHPUnit\Framework\TestCase;

/**
 * Who registers in a call to register (docs/design.md EVT-3, API-22): a person or an integration key,
 * exactly one of them, and a key only with an admin's reason.
 */
final class RegistrationAskTest extends TestCase
{
    public function test_a_person_or_a_key_with_a_reason_registers(): void
    {
        $person = $this->person(1);

        $byPerson = new RegistrationAsk(new Session, $person, [], $this->person(2));
        $byKey = new RegistrationAsk(new Session, $person, [], null, adminReason: 'A sample reason.', registrarKey: new IntegrationKey);

        $this->assertNull($byPerson->registrarKey);
        $this->assertNull($byKey->registrar);
    }

    public function test_neither_or_both_registering_is_refused(): void
    {
        $person = $this->person(1);

        foreach ([[null, null], [$this->person(2), new IntegrationKey]] as [$registrar, $key]) {
            try {
                new RegistrationAsk(new Session, $person, [], $registrar, adminReason: 'A sample reason.', registrarKey: $key);
                $this->fail('A call with not exactly one registrar is refused.');
            } catch (\InvalidArgumentException $refused) {
                $this->assertSame('A registration is made by a person or by an integration key, and by one of them alone.', $refused->getMessage());
            }
        }
    }

    public function test_a_key_without_an_admins_reason_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('An integration key registers a person only as an admin does, with a reason.');

        new RegistrationAsk(new Session, $this->person(1), [], null, registrarKey: new IntegrationKey);
    }

    /**
     * A person not saved, with a row key.
     *
     * @param  int  $key  The row key.
     */
    private function person(int $key): Person
    {
        $person = new Person;
        $person->id = $key;

        return $person;
    }
}
