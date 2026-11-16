<?php

declare(strict_types=1);

namespace Tests\Feature\SearchedRecords;

use App\Contracts\Capabilities\SearchDocument;
use App\Contracts\Capabilities\SearchHit;
use App\Contracts\People\PersonRecords;
use App\Contracts\Search\SearchSource;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\SearchGroup;
use App\Enums\Ledger\InvoiceLineKind;
use App\Enums\Ledger\LedgerInvoiceKind;
use App\Enums\Ledger\LedgerOutsideMethod;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\Payment;
use App\Models\Pages\Page;
use App\Models\People\Person;
use App\Services\IntegrationKeys\IntegrationKeySearchSource;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Integrations\PluginSearchSource;
use App\Services\Ledger\InvoiceSearchSource;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\PaymentSearchSource;
use App\Services\Memberships\PlanSearchSource;
use App\Services\Pages\PageBook;
use App\Services\Pages\PageSearchSource;
use App\Services\Permissions\RoleSearchSource;
use App\Services\Permissions\RoleService;
use App\Services\SignIn\ClientSearchSource;
use App\Services\SignIn\ClientService;
use App\Support\Api\Caller;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\PricedLine;
use App\Support\Pages\PageWriting;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\RoleDefinition;
use Database\Fixtures\LedgerFixture;
use Illuminate\Support\Facades\DB;

/**
 * The census of the sources of money, pages and the system's own records (docs/design.md ADM-13, P6,
 * SEC-10): each is added by its own part, each collection declares exactly its fields, and of a person a
 * document carries the name and nothing else, and only where a payer is searched; no document holds an
 * admin's reason or note, a card's digits, a key's text or fingerprint, or a client's secret; and a page
 * of lines is read in a set number of statements, however many lines it holds.
 */
final class SearchedRecordsCensusTest extends SearchedRecordsTestCase
{
    /** Each source's class and the fields its collection declares, by its group. */
    private const array DECLARED = [
        'invoices' => [InvoiceSearchSource::class, ['invoiceId', 'lines', 'payer']],
        'payments' => [PaymentSearchSource::class, ['reference', 'companyReference', 'payer']],
        'pages' => [PageSearchSource::class, ['title', 'body', 'retired', 'audience']],
        'plans' => [PlanSearchSource::class, ['name']],
        'roles' => [RoleSearchSource::class, ['name']],
        'integrationKeys' => [IntegrationKeySearchSource::class, ['name']],
        'clients' => [ClientSearchSource::class, ['name']],
        'plugins' => [PluginSearchSource::class, ['name', 'does']],
    ];

    public function test_each_part_adds_its_source_and_each_collection_declares_exactly_its_fields(): void
    {
        $this->assertNotNull($this->registered);
        foreach (self::GROUPS as $group) {
            [$class, $fields] = self::DECLARED[$group->value];
            $this->assertInstanceOf($class, $this->registered->source($group), "The part adds the source of {$group->value}.");
            $this->assertSame($fields, array_keys($this->sourceOf($group)->collection()->fields), "The fields of {$group->value}.");
        }
    }

    public function test_of_a_person_a_document_carries_the_name_alone_and_no_document_holds_a_reason_a_note_a_card_s_digits_or_a_secret(): void
    {
        $person = $this->people->personWithEveryDetail();
        $records = $this->app->make(PersonRecords::class);
        $details = array_values(array_filter([
            $records->email($person)?->value, $records->phone($person)?->value, $person->date_of_birth, $person->postal_line_1,
            $person->postal_city, $person->postal_region, $person->emergency_contact_name, $person->emergency_contact_phone,
        ], static fn (?string $detail): bool => $detail !== null && $detail !== ''));
        $this->assertCount(8, $details, 'The person has every detail the census looks for.');
        $reason = 'Reason '.$this->word('withheld');
        $note = 'Note '.$this->word('withheld');
        $invoice = $this->ledger()->raise(new NewInvoice($person, LedgerInvoiceKind::ByHand, [new PricedLine(new DueItem(InvoiceLineKind::Fee, $person->public_id, 'A fee', $this->rows()->money(1000)))], $this->rows()->day(7), reason: $reason));
        $this->assertInstanceOf(Invoice::class, $invoice);
        $payment = $this->ledger()->recordOutsidePayment($invoice, $this->rows()->money(1000), LedgerOutsideMethod::Check, $this->rows()->day(0), $note, $person);
        $this->assertInstanceOf(Payment::class, $payment);
        $page = $this->app->make(PageBook::class)->create(new PageWriting('Census page', 'Made by a person.', null), $person);
        $this->assertInstanceOf(Page::class, $page);
        $key = $this->app->make(IntegrationKeyService::class)->make('Census key', [Permission::MembersPlanView], null, null, $person->publicId());
        $client = $this->app->make(ClientService::class)->register('Census client', ['https://census.example.org/back']);
        $levels = [];
        foreach (Area::cases() as $area) {
            $levels[$area->value] = Level::None;
        }
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Census role '.$this->ids->next()->value, new AreaLevels($levels), []));
        $ids = [
            'invoices' => $invoice->public_id, 'payments' => $payment->public_id, 'pages' => $page->public_id, 'plans' => $this->fixture->plan()->public_id,
            'roles' => $role->public_id, 'integrationKeys' => $key->key->public_id, 'clients' => $client->client->public_id, 'plugins' => $this->plugin->id->value,
        ];
        $secrets = [$reason, $note, $key->text->text(), $key->text->secret, $key->key->secret_hash, $key->key->short_code, $client->secret, $client->client->secret];

        foreach (self::GROUPS as $group) {
            $documents = $this->sourceOf($group)->documents([$ids[$group->value]]);
            $this->assertCount(1, $documents, "A document of {$group->value} is made, so the census looks where a field would be.");
            $text = mb_strtolower($this->textOf($documents[0]));
            foreach ([...$details, ...$secrets] as $value) {
                $this->assertStringNotContainsString(mb_strtolower($value), $text, "A document of {$group->value} holds nothing but what is searched.");
            }
            $payer = in_array($group, [SearchGroup::Invoices, SearchGroup::Payments], true);
            $this->assertSame($payer, str_contains($text, mb_strtolower($person->name)), "Of a person, only a payer's name is in a document of {$group->value}.");
        }
    }

    public function test_a_page_of_lines_is_read_in_the_same_statements_however_many_lines_it_holds(): void
    {
        [$self] = $this->signedIn([Permission::MoneyInvoiceList, Permission::MoneyPaymentList, Permission::MoneyAccountView, Permission::MembersPersonView, Permission::MessagesPageViewAll, Permission::MembersPlanView, Permission::SystemRoleView, Permission::SystemIntegrationKeyView, Permission::SystemClientView, Permission::SystemPluginView]);
        [$moneyOnly] = $this->signedIn([Permission::MoneyInvoiceList, Permission::MoneyPaymentList, Permission::MoneyAccountView]);
        [$member] = $this->signedIn();
        $made = [];
        for ($index = 0; $index < 6; $index++) {
            $payer = $this->people->person();
            $invoice = $this->rows()->invoice($payer, [500]);
            $made['invoices'][] = $invoice->public_id;
            $made['payments'][] = $this->rows()->pay($invoice)->public_id;
            $page = $this->app->make(PageBook::class)->create(new PageWriting('Cost page '.$index, 'A page.', null), null);
            $this->assertInstanceOf(Page::class, $page);
            $made['pages'][] = $page->public_id;
            $made['plans'][] = $this->fixture->plan()->public_id;
            $made['integrationKeys'][] = $this->app->make(IntegrationKeyService::class)->make('Cost key '.$index, [Permission::MembersPlanView], null, null, $self->publicId())->key->public_id;
            $made['clients'][] = $this->app->make(ClientService::class)->register('Cost client '.$index, ['https://cost.example.org/back'])->client->public_id;
            $levels = [];
            foreach (Area::cases() as $area) {
                $levels[$area->value] = Level::None;
            }
            $made['roles'][] = $this->app->make(RoleService::class)->create(new RoleDefinition('Cost role '.$this->ids->next()->value, new AreaLevels($levels), []))->public_id;
            $made['plugins'][] = $this->placeInUse()->id->value;
        }
        $callers = array_map(fn (Person $person): Caller => $this->callers->caller($person), [$self, $moneyOnly, $member]);

        foreach (self::GROUPS as $group) {
            foreach ($callers as $caller) {
                $source = $this->sourceOf($group);
                $two = $this->statements($source, $caller, array_slice($made[$group->value], 0, 2));
                $six = $this->statements($source, $caller, $made[$group->value]);
                $this->assertSame($two, $six, "A page of {$group->value} costs the same for two lines as for six.");
            }
        }
        $this->assertCount(6, $this->sourceOf(SearchGroup::Invoices)->lines($callers[0], array_map(static fn (string $id): SearchHit => new SearchHit($id), $made['invoices'])), 'The lines counted are drawn.');
    }

    /**
     * How many statements a source takes to draw the lines of some records for a caller.
     *
     * @param  SearchSource  $source  The source.
     * @param  Caller  $caller  Who asked.
     * @param  list<string>  $ids  The records found.
     */
    private function statements(SearchSource $source, Caller $caller, array $ids): int
    {
        $source->lines($caller, [new SearchHit($ids[0])]);
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $source->lines($caller, array_map(static fn (string $id): SearchHit => new SearchHit($id), $ids));

            return count(DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }

    /**
     * Every value of a document as one text.
     *
     * @param  SearchDocument  $document  The document.
     */
    private function textOf(SearchDocument $document): string
    {
        return json_encode([$document->id, $document->fields], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * The ledger.
     */
    private function ledger(): Ledger
    {
        return $this->app->make(Ledger::class);
    }

    /**
     * The ledger's fixture.
     */
    private function rows(): LedgerFixture
    {
        return $this->app->make(LedgerFixture::class);
    }
}
