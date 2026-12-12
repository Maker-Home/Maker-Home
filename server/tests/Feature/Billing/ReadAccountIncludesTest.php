<?php

declare(strict_types=1);

namespace Tests\Feature\Billing;

use App\Contracts\Permissions\SystemAdmins;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Models\Ledger\Invoice;
use App\Models\People\Person;
use App\Support\Api\Caller;
use Database\Fixtures\CallerFixture;
use Database\Fixtures\LedgerFixture;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\People\PeopleOperationsTestCase;

/**
 * The read of a payer's account takes `include` (docs/design.md API-25, R577, R579, PAY-32): the payer's saved
 * methods, invoices and payments, each the first page of its list under the payer, which goes on from its
 * cursor; each given to the callers its permission reaches for the payer and left out of everything for the
 * others; a caller who reads the account by a relationship is given all three by it, so none waits on their
 * roles; a call without `include` carries none of the three fields; and an answer with them is not stored.
 */
final class ReadAccountIncludesTest extends PeopleOperationsTestCase
{
    /** The account's includes, as a caller names them. */
    private const string ALL = 'paymentMethods,invoices,payments';

    public function test_the_payer_is_given_each_include_as_its_lists_first_page_and_a_call_without_include_carries_none_of_the_three_fields(): void
    {
        $payer = $this->person();
        $this->asSomeone(function () use ($payer): void {
            $ledger = $this->app->make(LedgerFixture::class);
            $ledger->pay($ledger->invoice($payer));
            $this->assertInstanceOf(Invoice::class, $ledger->invoice($payer, [1200]));
        });
        $as = $this->signedIn($payer);

        $plain = $this->read($payer, $as)->assertStatus(200);
        $response = $this->read($payer, $as, self::ALL)->assertStatus(200);

        $this->assertSame(['paymentMethods', 'invoices', 'payments'], $response->json('includable'));
        $this->assertSame([], $response->json('includeWaiting'));
        foreach (['paymentMethods' => 10, 'invoices' => 50, 'payments' => 50] as $list => $size) {
            $page = $this->callOperation('GET', '/api/v1/people/'.$payer->public_id.'/'.$list.'?limit='.$size, headers: $as)->assertStatus(200);
            $this->assertSame([$page->json('items'), $page->json('nextCursor')], [$response->json('included.'.$list.'.items'), $response->json('included.'.$list.'.nextCursor')], "{$list} is its list's first page.");
        }
        $this->assertCount(2, (array) $response->json('included.invoices.items'));
        $this->assertCount(1, (array) $response->json('included.payments.items'));
        foreach (['included', 'includable', 'includeWaiting'] as $field) {
            $this->assertArrayNotHasKey($field, (array) $plain->json(), "The read without include carries no {$field}.");
        }
        $this->assertSame((array) $plain->json(), array_diff_key((array) $response->json(), array_flip(['included', 'includable', 'includeWaiting'])), 'The account is the same with includes, its tag among it.');
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
    }

    public function test_a_role_that_reads_the_account_alone_is_offered_none_and_an_admin_all(): void
    {
        $payer = $this->person();

        $accountOnly = $this->read($payer, $this->signedIn($this->staff([Permission::MembersPersonView, Permission::MoneyAccountView])), self::ALL)->assertStatus(200);
        $admin = $this->read($payer, $this->signedIn($this->admin()), self::ALL)->assertStatus(200);

        $this->assertSame([[], [], []], [$accountOnly->json('includable'), (array) $accountOnly->json('included'), $accountOnly->json('includeWaiting')]);
        $this->assertSame(['paymentMethods', 'invoices', 'payments'], array_keys((array) $admin->json('included')));
    }

    public function test_an_adult_of_the_household_whose_powers_are_not_live_is_given_all_three_by_the_household_and_none_waits(): void
    {
        ['payer' => $payer, 'adult' => $adult] = $this->asSomeone(fn (): array => $this->fixture->household());
        $this->asSomeone(fn (): mixed => $this->app->make(SystemAdmins::class)->grant($adult));
        $token = $this->ids->next()->value;
        $this->callers->accept($token, $this->asSomeone(fn (): Caller => $this->app->make(CallerFixture::class)->caller($adult, TokenScope::Everything, secondFactor: false)));

        $response = $this->read($payer, ['Authorization' => 'Bearer '.$token], self::ALL)->assertStatus(200);

        $this->assertSame(['paymentMethods', 'invoices', 'payments'], array_keys((array) $response->json('included')));
        $this->assertSame([], $response->json('includeWaiting'));
    }

    public function test_a_name_the_account_does_not_declare_is_malformed(): void
    {
        $payer = $this->person();

        $this->read($payer, $this->signedIn($payer), 'messages')->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['include']]]);
    }

    /**
     * Read a payer's account, with `include` where it is given.
     *
     * @param  Person  $payer  Whose.
     * @param  array<string, string>  $headers  Who calls.
     * @param  ?string  $include  What `include` sends; null sends none.
     * @return TestResponse<Response>
     */
    private function read(Person $payer, array $headers, ?string $include = null): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/people/'.$payer->public_id.'/account'.($include === null ? '' : '?include='.$include), headers: $headers);
    }
}
