<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Contracts\Permissions\BatchVisibility;
use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Enums\Programs\RosterScope;
use App\Enums\SignIn\SignInFactor;
use App\Models\People\Person;
use App\Services\Permissions\PersonReads;
use App\Support\Api\Caller;
use App\Support\Api\RequestMemo;
use Database\Fixtures\PersonFixture;
use Tests\Feature\Programs\StudentsTestCase;

/**
 * Whether the caller reaches each person of a page read whole (docs/design.md PRM-15, SEC-10), asked as a
 * list of people asks it: the page's relationships and program limits read for every row at once, and each
 * row's person taken from the page. It answers exactly what asking about each person alone answers, for a
 * caller who is an instructor and pays for a household: their student, an adult and a child of their
 * household, a stranger and themselves.
 */
final class PersonReadsPageTest extends StudentsTestCase
{
    public function test_a_page_read_at_once_answers_each_person_as_asking_about_them_alone_does(): void
    {
        $this->freezeTime();
        [$session] = $this->scopedClass(RosterScope::Registered);
        ['payer' => $caller, 'adult' => $adult, 'minor' => $child] = $this->app->make(PersonFixture::class)->household();
        $this->fixture->inGoodStanding(holder: $caller);
        $this->teach($session, [$caller]);
        $student = $this->member(null);
        $this->registered($session, $student);
        $stranger = $this->member(null);
        $page = ['the student' => $student, 'the household adult' => $adult, 'the child' => $child, 'a stranger' => $stranger, 'the caller' => $caller];
        $reads = $this->app->make(PersonReads::class);

        $alone = array_map(fn (Person $person): bool => $reads->isAuthorizedForId($this->callerFor($caller), $person->publicId()), $page);
        $memo = $this->app->make(RequestMemo::class);
        $memo->begin();
        try {
            $asPage = $this->callerFor($caller);
            $this->app->make(BatchVisibility::class)->listVisibleClasses($asPage, array_values($page));
            $reads->known(array_values($page));
            $atOnce = array_map(static fn (Person $person): bool => $reads->isAuthorizedForId($asPage, $person->publicId()), $page);
        } finally {
            $memo->end();
        }

        $this->assertSame(['the student' => true, 'the household adult' => true, 'the child' => true, 'a stranger' => false, 'the caller' => true], $alone);
        $this->assertSame($alone, $atOnce, 'The page answers each person as asking about them alone does.');
    }

    /**
     * A caller of its own for a person signed in with a second factor just proven, so nothing one answer kept
     * serves another.
     *
     * @param  Person  $person  The person.
     */
    private function callerFor(Person $person): Caller
    {
        $session = $this->callers->signedIn($person)['session'];
        $this->app->make(SignInSessionRepository::class)->verifyFactor($session, SignInFactor::AuthenticatorCode);

        return new Caller(CredentialType::Token, $person->publicId(), $session->publicId(), [TokenScope::Everything]);
    }
}
