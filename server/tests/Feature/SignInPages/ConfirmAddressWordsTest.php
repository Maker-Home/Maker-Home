<?php

declare(strict_types=1);

namespace Tests\Feature\SignInPages;

use App\Contracts\People\ContactDetailsOwnership;
use App\Contracts\People\PersonRepository;
use App\Contracts\People\SignInAddressConfirmations;
use App\Contracts\People\SignInAddressRepository;
use App\Enums\People\SignInAddressResult;
use App\Models\People\Person;
use App\Models\People\SignInAddressCheck;
use App\Support\ActedBy;
use App\Support\SignInPages\SignInPagesNotices;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\People\ChargedPeople;

/**
 * What the page a confirming link opens says of the person's messages (docs/design.md MEM-21, SEC-16):
 * that they will go to the new address too only where the change moves them, which is where they go to
 * the sign-in address and the import source is not in charge; and the same whether or not another person
 * has the new address.
 */
final class ConfirmAddressWordsTest extends SignInPagesTestCase
{
    private const string MESSAGES_MOVE = 'We will send your messages there too.';

    public function test_the_page_says_the_messages_move_where_they_go_to_the_sign_in_address(): void
    {
        $this->opened($this->withOneEmail(), $this->address())->assertSee('Press the button to sign in with')->assertSee(self::MESSAGES_MOVE);
    }

    public function test_the_page_says_nothing_of_messages_for_a_person_with_a_separate_address(): void
    {
        $this->opened($this->people->withSignIn(), $this->address())->assertSee('Press the button to sign in with')->assertDontSee(self::MESSAGES_MOVE);
    }

    public function test_the_page_says_nothing_of_messages_under_the_imports_charge(): void
    {
        $person = $this->withOneEmail();
        $this->swap(ContactDetailsOwnership::class, new ChargedPeople([$person->id]));

        $this->opened($person, $this->address())->assertDontSee(self::MESSAGES_MOVE);
    }

    public function test_the_page_reads_the_same_for_an_address_another_person_has(): void
    {
        $taken = $this->addressOf($this->withOneEmail());

        $this->opened($this->withOneEmail(), $taken)->assertSee(self::MESSAGES_MOVE);
    }

    /**
     * Ask a change of the person's sign-in address for them, after an ID check, and open the page its
     * link leads to in a browser of its own.
     *
     * @param  Person  $person  The person.
     * @param  string  $address  The new address.
     * @return TestResponse<Response>
     */
    private function opened(Person $person, string $address): TestResponse
    {
        DB::transaction(function () use ($person, $address): void {
            $check = $this->app->make(SignInAddressRepository::class)->recordIdCheck($person, 'driver license', ActedBy::person($this->people->person()), $address, false);
            $this->assertInstanceOf(SignInAddressCheck::class, $check);
            $this->app->make(SignInAddressConfirmations::class)->requestConfirmation($person, $address, $check);
        });
        $this->workQueue();
        $this->cookie = null;

        return $this->follow($this->browse('GET', $this->linkSentTo(SignInPagesNotices::SIGN_IN_ADDRESS_LINK, $address)))->assertStatus(200);
    }

    /**
     * A person whose one email point is both the address they sign in with and the one messages go to.
     */
    private function withOneEmail(): Person
    {
        $person = $this->people->person();
        $own = (string) $this->app->make(PersonRepository::class)->getMessageEmail($person)?->value;
        $this->assertSame(SignInAddressResult::Changed, $this->app->make(SignInAddressRepository::class)->changeOwnAddress($person, $own));

        return $person;
    }

    /**
     * An address of this test's own.
     */
    private function address(): string
    {
        return 'confirm-'.Str::lower(Str::random(10)).'@example.org';
    }
}
