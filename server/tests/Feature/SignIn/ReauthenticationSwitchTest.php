<?php

declare(strict_types=1);

namespace Tests\Feature\SignIn;

use App\Enums\WorkingTable;
use App\Models\AccessCards\AccessCard;
use App\Models\SignIn\Reauthentication as ReauthenticationRecord;
use App\Services\AccessCards\AccessCards;
use App\Support\AccessCards\AccessCardNumber;
use App\Support\ActedBy;
use App\Support\SignIn\ReauthenticationSwitch;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The install's switch for asking a reauthentication at all (docs/design.md SEC-59, API-10): off, an operation
 * that declares one, `recent`, `each` or `recentForOthers`, is taken from a caller who gave none and nothing is
 * claimed; on, each is refused as it declares. The tests' environment turns it on, so every other test of a
 * reauthentication tests it as it is asked.
 */
final class ReauthenticationSwitchTest extends SignInTestCase
{
    /**
     * An operation of each type of reauthentication, called by a system admin on another person, with the
     * status it answers once it is taken.
     *
     * @return array<string, array{string, string, ?array<string, mixed>, int}>
     */
    public static function asking(): array
    {
        return [
            'recent: changing a system setting' => ['PUT', '/api/v1/settings/reauthenticationSeconds', ['value' => 3600], 200],
            'each: making a printed code' => ['POST', '/api/v1/people/{person}/printedCodes', ['label' => 'Sample tag'], 201],
            'recentForOthers: unassigning another person\'s card' => ['DELETE', '/api/v1/people/{person}/accessCards/{card}', null, 200],
        ];
    }

    /**
     * @param  ?array<string, mixed>  $body
     */
    #[DataProvider('asking')]
    public function test_switched_off_an_operation_that_declares_a_reauthentication_is_taken_from_a_caller_who_gave_none_and_nothing_is_claimed(string $method, string $path, ?array $body, int $status): void
    {
        config([ReauthenticationSwitch::KEY => false]);
        $admin = $this->systemAdmin();
        $path = $this->pathOf($path);
        $asked = (new ReauthenticationRecord)->newQuery()->where('sign_in_session_id', $admin['session']->id)->count();
        $claimed = DB::table(WorkingTable::ReauthenticationUses->value)->count();

        $this->callOperation($method, $path, $body, [...$admin['headers'], 'Idempotency-Key' => 'switched-off'])->assertStatus($status);

        $this->assertSame($asked, (new ReauthenticationRecord)->newQuery()->where('sign_in_session_id', $admin['session']->id)->count(), 'No reauthentication is asked.');
        $this->assertSame($claimed, DB::table(WorkingTable::ReauthenticationUses->value)->count(), 'Nothing is claimed.');
    }

    /**
     * @param  ?array<string, mixed>  $body
     */
    #[DataProvider('asking')]
    public function test_switched_on_the_same_operation_is_refused_from_a_caller_who_gave_none(string $method, string $path, ?array $body, int $status): void
    {
        $admin = $this->systemAdmin();

        $this->callOperation($method, $this->pathOf($path), $body, [...$admin['headers'], 'Idempotency-Key' => 'switched-on'])
            ->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
    }

    /**
     * The path with another person, and a card assigned to them, in its place holders.
     *
     * @param  string  $path  The path, with `{person}` and `{card}` where it names them.
     */
    private function pathOf(string $path): string
    {
        $person = $this->people->withSignIn();
        if (str_contains($path, '{card}')) {
            $number = AccessCardNumber::parse(bin2hex(random_bytes(8)));
            $this->assertNotNull($number);
            $card = $this->app->make(AccessCards::class)->assign($person, $number, 'Sample card', null, ActedBy::system());
            $this->assertInstanceOf(AccessCard::class, $card);
            $path = str_replace('{card}', $card->public_id, $path);
        }

        return str_replace('{person}', $person->public_id, $path);
    }
}
