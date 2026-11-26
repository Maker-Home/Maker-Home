<?php

declare(strict_types=1);

namespace Tests\Feature\Ledger;

use App\Contracts\ActorContext;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\Catalogue\Permission;
use App\Enums\CredentialType;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\Payment;
use App\Models\People\Person;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use App\Services\Settings\StoredSettings;
use App\Services\SignIn\SigningKeys;
use App\Support\ActedBy;
use App\Support\Audit\Actor;
use App\Support\Ledger\NewRefund;
use App\Support\Ledger\RefundPart;
use App\Support\Refusal;
use Database\Fixtures\CallerFixture;
use Database\Fixtures\LedgerFixture;
use Database\Fixtures\PersonFixture;
use Database\Fixtures\SampleAdminFixture;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\ApiTestCase;
use Tests\Support\Database\ClassDatabaseOfItsOwn;
use Tests\Support\Roles\GivesPermissions;

/**
 * What a page of the money lists costs and gives (docs/design.md PAY-5, ADM-1, API-5): the invoices and the
 * payments, of everyone and of one person, each read each fact of their rows once for the page, so a page
 * of twenty costs what a page of two does, within {@see ALLOWANCE}; and each caller is given, in a page of
 * twenty, exactly the rows and the fields it is given one row at a time. The callers are the sample admin,
 * who sees everything; an admin who reads money and people but not disputes or integration keys; the payer
 * of a household, who sees the money of an adult of it and of nobody else; and that adult on their own
 * record. The adult's ledger holds every shape a row can take: lines with tax, a payment beyond what was
 * owed, a refund, a line voided once paid, and an invoice still owed past its day; the samples give the
 * charges, disputes and purchases.
 *
 * Its tests load the sample set, which takes seconds, so they are in the group slow, which the default run
 * leaves out and a landing runs: `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class MoneyListStatementsTest extends ApiTestCase
{
    use ClassDatabaseOfItsOwn;
    use GivesPermissions;

    /** The most statements a page of twenty may cost beyond a page of two: a read of the page's related records that a page holding none of them skips. */
    private const int ALLOWANCE = 3;

    /** The invoices the adult is given: a fifth of them are left owing, so the rest are paid by twenty payments. */
    private const int INVOICES = 25;

    /** @var array{adult: string, payer: string}|null The household's adult and payer, by public id, once made. */
    private static ?array $made = null;

    /** @var ?list<string> Each statement run while counting, by its shape; null while not counting. */
    private ?array $recorded = null;

    public function test_a_page_of_twenty_costs_what_a_page_of_two_does(): void
    {
        ['adult' => $adult, 'callers' => $callers] = $this->loaded();
        $this->listenForStatements();

        $grows = [];
        foreach ($this->lists($adult) as $name => $path) {
            $as = $callers[str_starts_with($path, '/api/v1/people/') ? 'payer' : 'admin'];
            $two = $this->statementsOf($path, 2, $as);
            $twenty = $this->statementsOf($path, 20, $as);
            if (count($twenty) - count($two) > self::ALLOWANCE) {
                $grows[] = "{$name} costs ".count($two).' statements for two rows and '.count($twenty)." for twenty:\n".$this->added($two, $twenty);
            }
        }
        $this->assertSame([], $grows, implode("\n", $grows));
    }

    public function test_each_caller_is_given_in_a_page_of_twenty_the_rows_and_fields_it_is_given_one_at_a_time(): void
    {
        ['adult' => $adult, 'payer' => $payer, 'callers' => $callers] = $this->loaded();
        $person = $this->personOf($adult);
        $lists = $this->lists($adult);
        $byCaller = [
            'admin' => array_keys($lists),
            'restricted' => array_keys($lists),
            'payer' => ['personPayments', 'personInvoices'],
            'adult' => ['personPayments', 'personInvoices'],
        ];

        $given = [];
        foreach ($byCaller as $caller => $names) {
            foreach ($names as $name) {
                $whole = (array) $this->callOperation('GET', $lists[$name].'limit=20', headers: $callers[$caller])->assertStatus(200)->json('items');
                $this->assertCount(20, $whole, "{$caller} is given twenty rows of {$name}.");
                $walked = [];
                $path = $lists[$name].'limit=1';
                for ($pages = 0; $pages < 20; $pages++) {
                    $page = $this->callOperation('GET', $path, headers: $callers[$caller])->assertStatus(200);
                    $walked = [...$walked, ...(array) $page->json('items')];
                    $path = $lists[$name].'limit=1&cursor='.urlencode((string) $page->json('nextCursor'));
                }
                $this->assertSame($walked, $whole, "Each row of {$name} {$caller} is given is the same in a page of twenty as alone.");
                $given[$caller][$name] = $whole;
            }
        }

        // The rows: every payer's lists hold the newest of everyone's, and a person's the adult's own, whoever asks.
        $newest = static function (Builder $query, ?int $payerKey): array {
            if ($payerKey !== null) {
                $query->where('payer_person_id', $payerKey);
            }

            return array_values(array_map(strval(...), $query->orderByDesc('id')->limit(20)->pluck('public_id')->all()));
        };
        $rows = ['payments' => $newest((new Payment)->newQuery(), null), 'invoices' => $newest((new Invoice)->newQuery(), null), 'personPayments' => $newest((new Payment)->newQuery(), $person->id), 'personInvoices' => $newest((new Invoice)->newQuery(), $person->id)];
        foreach ($given as $caller => $byList) {
            foreach ($byList as $name => $items) {
                $this->assertSame($rows[$name], array_column($items, 'id'), "{$caller} is given the rows of {$name}.");
                $fields = array_values(array_unique(array_merge(...array_map(array_keys(...), $items))));
                sort($fields);
                $this->assertSame(self::fieldsOf($caller, str_contains(strtolower($name), 'payments')), $fields, "{$caller} is given the fields of {$name} its permissions show.");
            }
        }
        // The household's payer is refused every payer's lists.
        foreach (['payments', 'invoices'] as $name) {
            $this->callOperation('GET', $lists[$name].'limit=2', headers: $callers['payer'])->assertStatus(403);
        }
        $this->assertNotSame($payer, $adult);
    }

    /**
     * The fields a caller is given of a row of the money lists: the admin all of them; an admin without
     * disputes or integration keys all but those; the household's payer the adult's money without the
     * adult's legal name or who recorded it; the adult their own money and legal name, without who recorded it.
     *
     * @param  string  $caller  The caller, by the test's own name.
     * @param  bool  $payments  Whether of a payment; of an invoice otherwise.
     * @return list<string> Sorted.
     */
    private static function fieldsOf(string $caller, bool $payments): array
    {
        $all = $payments
            ? ['amount', 'awaitingDecision', 'broughtByImport', 'chargeId', 'dispute', 'etag', 'id', 'leftAsCredit', 'method', 'note', 'paidLines', 'payer', 'payerLegalName', 'purchase', 'receivedOn', 'recordedByIntegrationKeyId', 'recordedByPersonId', 'reference', 'refunded', 'refunds']
            : ['broughtByImport', 'checkoutUse', 'dueOn', 'etag', 'id', 'lines', 'overdue', 'owed', 'paid', 'payer', 'payments', 'raisedAt', 'raisedByIntegrationKeyId', 'raisedByPersonId', 'raisedFor', 'reason', 'reassigned', 'reference', 'state', 'tax', 'total', 'type'];
        $withheld = match ($caller) {
            'admin' => [],
            'restricted' => ['dispute', 'recordedByIntegrationKeyId', 'raisedByIntegrationKeyId'],
            'payer' => ['dispute', 'recordedByIntegrationKeyId', 'raisedByIntegrationKeyId', 'payerLegalName', 'recordedByPersonId', 'raisedFor', 'raisedByPersonId'],
            default => ['dispute', 'recordedByIntegrationKeyId', 'raisedByIntegrationKeyId', 'recordedByPersonId', 'raisedByPersonId'],
        };

        return array_values(array_diff($all, $withheld));
    }

    /**
     * The four lists, each by a name of the test's own, with a query ready for more parameters.
     *
     * @param  string  $adult  The adult's public id.
     * @return array<string, string>
     */
    private function lists(string $adult): array
    {
        return [
            'payments' => '/api/v1/payments?',
            'invoices' => '/api/v1/invoices?',
            'personPayments' => "/api/v1/people/{$adult}/payments?",
            'personInvoices' => "/api/v1/people/{$adult}/invoices?",
        ];
    }

    /**
     * The samples loaded, the household made with the adult's ledger the first time, and each caller signed in.
     *
     * @return array{adult: string, payer: string, callers: array<string, array<string, string>>}
     */
    private function loaded(): array
    {
        if (self::$made === null) {
            $keys = $this->app->make(SigningKeys::class);
            if (! $keys->exist()) {
                $keys->make();
            }
            $this->app->make(StoredSettings::class)->refresh();
            [$exit, $output] = $this->runCommand('mh:db:load-samples');
            $this->assertSame(0, $exit, $output);
            self::$made = $this->asSystem(fn (): array => $this->household());
        }
        ['adult' => $adult, 'payer' => $payer] = self::$made;
        $callers = $this->app->make(CallerFixture::class);
        $restricted = $this->asSystem(fn (): Person => $this->app->make(PersonFixture::class)->withSignIn());
        $this->asSystem(fn (): mixed => $this->grantPermissions($restricted, [Permission::MoneyPaymentView, Permission::MoneyInvoiceView, Permission::MoneyAccountView, Permission::MembersPersonView]));

        return ['adult' => $adult, 'payer' => $payer, 'callers' => [
            'admin' => $this->asSystem(fn (): array => $callers->admin($this->app->make(SampleAdminFixture::class)->sampleAdmin()))['headers'],
            'restricted' => $this->asSystem(static fn (): array => $callers->signedIn($restricted))['headers'],
            'payer' => $this->asSystem(fn (): array => $callers->signedIn($this->personOf($payer)))['headers'],
            'adult' => $this->asSystem(fn (): array => $callers->signedIn($this->personOf($adult)))['headers'],
        ]];
    }

    /**
     * A household whose adult has {@see INVOICES} invoices of every shape, the newest last: lines with tax
     * paid in full, one paid beyond what was owed, one refunded in part, one given back whole as credit once paid, and one
     * owed past its day.
     *
     * @return array{adult: string, payer: string}
     */
    private function household(): array
    {
        ['payer' => $payer, 'adult' => $adult] = $this->app->make(PersonFixture::class)->household();
        $rows = $this->app->make(LedgerFixture::class);
        $ledger = $this->app->make(Ledger::class);
        $reader = $this->app->make(LedgerReader::class);
        for ($made = 0; $made < self::INVOICES; $made++) {
            $shape = $made % 5;
            if ($shape === 0) {
                $rows->pay($rows->invoice($adult, [1500, 500], taxes: [0 => [['Sales tax', 70_000, 105]]]));
            } elseif ($shape === 1) {
                $rows->pay($rows->invoice($adult, [900]), 1200);
            } elseif ($shape === 2) {
                $invoice = $rows->invoice($adult, [2000]);
                $payment = $rows->pay($invoice);
                $this->succeeded($ledger->refund(new NewRefund($payment, 'refund.'.bin2hex(random_bytes(6)), 'A class canceled.', [new RefundPart($reader->linesOf($invoice)[0], 750)])));
            } elseif ($shape === 3) {
                $rows->invoice($adult, [1000], dueInDays: -3);
            } else {
                $invoice = $rows->invoice($adult, [1200]);
                $payment = $rows->pay($invoice);
                $this->succeeded($ledger->creditBack($invoice, $reader->linesOf($invoice)[0], 1200, $payment, 'Raised by mistake.', ActedBy::system()));
            }
        }

        return ['adult' => $adult->public_id, 'payer' => $payer->public_id];
    }

    /**
     * Fail on a refusal the ledger gave a write the test makes.
     *
     * @param  object  $written  What the write answered.
     */
    private function succeeded(object $written): void
    {
        $this->assertNotInstanceOf(Refusal::class, $written, $written instanceof Refusal ? $written->devMessage : '');
    }

    /**
     * A person, by public id.
     *
     * @param  string  $publicId  The id.
     */
    private function personOf(string $publicId): Person
    {
        return (new Person)->newQuery()->where('public_id', $publicId)->firstOrFail();
    }

    /**
     * Record each statement while counting, by its shape: values, numbers and lists of them taken out.
     */
    private function listenForStatements(): void
    {
        DB::listen(function (QueryExecuted $query): void {
            if ($this->recorded !== null) {
                $this->recorded[] = (string) preg_replace(["/'(?:[^']|'')*'/", '/\b\d+\b/', '/\?(?:\s*,\s*\?)+/', '/\s+/'], ["'?'", '?', '?…', ' '], $query->sql);
            }
        });
    }

    /**
     * The statements of one page of a list, called once before it is counted.
     *
     * @param  string  $path  The list, with a query ready for more parameters.
     * @param  int  $limit  The page's size.
     * @param  array<string, string>  $as  The caller's headers.
     * @return list<string> Each statement's shape.
     */
    private function statementsOf(string $path, int $limit, array $as): array
    {
        $this->callOperation('GET', $path.'limit='.$limit, headers: $as)->assertStatus(200)->assertJsonCount($limit, 'items');
        $this->recorded = [];
        $this->callOperation('GET', $path.'limit='.$limit, headers: $as)->assertStatus(200);
        $counted = $this->recorded;
        $this->recorded = null;

        return $counted;
    }

    /**
     * The shapes a larger page asked more often than a smaller, each with how many more times.
     *
     * @param  list<string>  $fewer  The smaller page's statements.
     * @param  list<string>  $more  The larger page's statements.
     */
    private function added(array $fewer, array $more): string
    {
        $counts = array_count_values($more);
        foreach ($fewer as $shape) {
            $counts[$shape]--;
        }
        $added = array_filter($counts, static fn (int $count): bool => $count > 0);
        arsort($added);

        return implode("\n", array_map(static fn (string $shape, int $count): string => "+{$count} ".mb_strimwidth($shape, 0, 300, '…'), array_keys($added), $added));
    }

    /**
     * Run work as the system, as the samples are made.
     *
     * @template TResult
     *
     * @param  \Closure(): TResult  $work  The work.
     * @return TResult
     */
    private function asSystem(\Closure $work): mixed
    {
        return $this->app->make(ActorContext::class)->actingAs(new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: 'sampleData'), $work);
    }
}
