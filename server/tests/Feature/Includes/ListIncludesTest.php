<?php

declare(strict_types=1);

namespace Tests\Feature\Includes;

use App\Contracts\ActorContext;
use App\Contracts\Authorizer;
use App\Contracts\Includes\RecordInclude;
use App\Contracts\Includes\RecordIncludeName;
use App\Contracts\NoShows\NoShows;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\Billing\AccountInclude;
use App\Enums\CredentialType;
use App\Enums\Documents\DocumentInclude;
use App\Enums\Items\ItemInclude;
use App\Enums\People\PersonInclude;
use App\Enums\Programs\ProgramInclude;
use App\Enums\Sessions\SessionInclude;
use App\Models\Badges\BadgeEnrollment;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion;
use App\Models\Items\Item;
use App\Models\Items\ItemUnit;
use App\Models\Items\ItemWaitlistEntry;
use App\Models\Items\RecurringItem;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\Payment;
use App\Models\Payments\PaymentMethod;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Models\Recovery\RecoveryCase;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Providers\IntegrationsServiceProvider;
use App\Services\Includes\RecordIncludes;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Services\Payments\Charger;
use App\Services\Payments\PaymentMethods;
use App\Services\Settings\StoredSettings;
use App\Services\SignIn\SigningKeys;
use App\Support\Api\Caller;
use App\Support\Audit\Actor;
use Database\Fixtures\CallerFixture;
use Database\Fixtures\SampleAdminFixture;
use Database\Fixtures\Samples\SampleSetLoader;
use Database\Fixtures\Samples\SampleSize;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;
use Tests\ApiTestCase;
use Tests\Support\Database\ClassDatabaseOfItsOwn;

/**
 * The includes of a person's read and of their account's read that are the first page of one of the person's
 * lists (docs/design.md API-25, R577, R578, SEC-48, PAY-32): read for the person of the sample set with the most
 * of that list's records, each include is given to an admin as the list's own first page at the include's size,
 * with the cursor the list goes on from and the list's total, and is read in no more statements than it states.
 * So is each include of a session's, a program's, an item's and a document's read, for the record with the most of its list's
 * records. Every other include of a person's read and of a case's read carries its list's total too.
 *
 * Its test loads the sample set, which takes seconds, so it is in the group slow, which the default run leaves
 * out and a landing runs: `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class ListIncludesTest extends ApiTestCase
{
    use ClassDatabaseOfItsOwn;

    /** Whether the samples are loaded. */
    private static bool $loaded = false;

    /** How many sign-in sessions and personal tokens the person of those includes is given, which the samples make none of. */
    private const int SIGN_INS = 3;

    public function test_each_list_include_is_its_lists_first_page_for_the_person_with_the_most_and_costs_no_more_than_it_states(): void
    {
        $headers = $this->loaded();
        $admin = $this->asSystem(fn (): Person => $this->app->make(SampleAdminFixture::class)->sampleAdmin());
        $caller = $this->asSystem(fn (): Caller => $this->app->make(CallerFixture::class)->caller($admin));
        $includes = $this->app->make(RecordIncludes::class);
        $signedIn = $this->mostOf(RecurringItem::class, 'holder_person_id');
        for ($made = 0; $made < self::SIGN_INS; $made++) {
            $this->asSystem(fn (): Caller => $this->app->make(CallerFixture::class)->caller($signedIn));
            $this->asSystem(fn (): Caller => $this->app->make(CallerFixture::class)->personalTokenCaller($signedIn));
        }
        $cases = [
            [PersonInclude::RecurringItems, $this->mostOf(RecurringItem::class, 'holder_person_id'), 'recurringItems'],
            [PersonInclude::SignInSessions, $signedIn, 'signInSessions'],
            [PersonInclude::PersonalTokens, $signedIn, 'personalTokens'],
            [PersonInclude::BadgeEnrollments, $this->mostOf(BadgeEnrollment::class, 'person_id'), 'badgeEnrollments'],
            [PersonInclude::Registrations, $this->mostOf(Registration::class, 'person_id'), 'registrations'],
            [PersonInclude::NoShows, $this->mostNoShows(), 'noShows'],
            [AccountInclude::PaymentMethods, $this->mostOf(PaymentMethod::class, 'person_id'), 'paymentMethods'],
            [AccountInclude::Invoices, $this->mostOf(Invoice::class, 'payer_person_id'), 'invoices'],
            [AccountInclude::Payments, $this->mostOf(Payment::class, 'payer_person_id'), 'payments'],
        ];

        foreach ($cases as [$name, $person, $listPath]) {
            $include = $this->includeOf($includes, $name);
            $value = (string) $name->value;
            $read = '/api/v1/people/'.$person->public_id.($name instanceof AccountInclude ? '/account' : '');
            // Counted before the person is read, so nothing of theirs is remembered from a read before.
            $this->app->make(Authorizer::class)->visibleClasses($caller, $person->publicId());
            $statements = $this->statementsOf(fn (): object => $include->resolve($person, $caller));
            $response = $this->callOperation('GET', $read.'?include='.$value, headers: $headers)->assertStatus(200);
            $list = $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/'.$listPath.'?returnTotalSize=true&limit='.$include->size(), headers: $headers)->assertStatus(200);

            $this->assertNotSame([], (array) $list->json('items'), "The samples hold some {$value}.");
            $this->assertSame($list->json('items'), $response->json('included.'.$value.'.items'), "{$value} is its list's first page.");
            $this->assertSame($list->json('nextCursor'), $response->json('included.'.$value.'.nextCursor'), "{$value} goes on where its list does.");
            $this->assertIsInt($response->json('included.'.$value.'.totalSize'));
            $this->assertSame([$list->json('totalSize'), $list->json('totalSizeIsMore')], [$response->json('included.'.$value.'.totalSize'), $response->json('included.'.$value.'.totalSizeIsMore')], "{$value} carries its list's total.");
            $this->assertLessThanOrEqual($include->statements(), $statements, "{$value} runs no more than it states.");
            $this->assertGreaterThan(0, $statements, "{$value} was measured.");
        }
    }

    public function test_each_include_of_an_event_a_program_an_item_and_a_document_is_its_lists_first_page_and_costs_no_more_than_it_states(): void
    {
        $headers = $this->loaded();
        $admin = $this->asSystem(fn (): Person => $this->app->make(SampleAdminFixture::class)->sampleAdmin());
        $caller = $this->asSystem(fn (): Caller => $this->app->make(CallerFixture::class)->caller($admin));
        $includes = $this->app->make(RecordIncludes::class);
        $cases = [
            [SessionInclude::Registrations, $this->recordWithMost(Session::class, Registration::class, 'session_id'), '/api/v1/sessions/'],
            [ProgramInclude::Sessions, $this->recordWithMost(Program::class, Session::class, 'program_id'), '/api/v1/programs/'],
            [ItemInclude::Units, $this->recordWithMost(Item::class, ItemUnit::class, 'item_id'), '/api/v1/items/'],
            [ItemInclude::WaitlistEntries, $this->recordWithMost(Item::class, ItemWaitlistEntry::class, 'item_id'), '/api/v1/items/'],
            [DocumentInclude::Versions, $this->recordWithMost(Document::class, DocumentVersion::class, 'document_id'), '/api/v1/documents/'],
        ];

        foreach ($cases as [$name, $record, $path]) {
            $include = $this->includeOf($includes, $name);
            $value = (string) $name->value;
            $read = $path.$record->getAttribute('public_id');
            // Read once before it is counted, as the read's own permission check reads the caller's session before any include runs: the count is the include's own, whatever the tests before it left read or unread.
            $include->resolve($record, $caller);
            $statements = $this->statementsOf(fn (): object => $include->resolve($record, $caller));
            $response = $this->callOperation('GET', $read.'?include='.$value, headers: $headers)->assertStatus(200);
            $list = $this->callOperation('GET', $read.'/'.$value.'?returnTotalSize=true&limit='.$include->size(), headers: $headers)->assertStatus(200);

            $this->assertSame($list->json('items'), $response->json('included.'.$value.'.items'), "{$value} is its list's first page.");
            $this->assertSame($list->json('nextCursor'), $response->json('included.'.$value.'.nextCursor'), "{$value} goes on where its list does.");
            $this->assertSame([$list->json('totalSize'), $list->json('totalSizeIsMore')], [$response->json('included.'.$value.'.totalSize'), $response->json('included.'.$value.'.totalSizeIsMore')], "{$value} carries its list's total.");
            $this->assertLessThanOrEqual($include->statements(), $statements, "{$value} runs no more than it states.");
            $this->assertGreaterThan(0, $statements, "{$value} was measured.");
        }
    }

    public function test_each_other_include_of_a_person_and_of_a_case_carries_its_lists_total(): void
    {
        $headers = $this->loaded();
        $person = $this->mostOf(Registration::class, 'person_id');
        $case = (new RecoveryCase)->newQuery()->orderBy('id')->firstOrFail();
        $reads = [
            '/api/v1/people/'.$person->public_id => ['messages', 'agreements', 'identityChecks', 'accessCards', 'certificationHoldings', 'signatureRequests'],
            '/api/v1/recoveryCases/'.$case->public_id => ['messages', 'notes'],
        ];

        foreach ($reads as $read => $names) {
            $response = $this->callOperation('GET', $read.'?include='.implode(',', $names), headers: $headers)->assertStatus(200);
            foreach ($names as $name) {
                $list = $this->callOperation('GET', $read.'/'.$name.'?returnTotalSize=true', headers: $headers)->assertStatus(200);

                $this->assertIsInt($response->json('included.'.$name.'.totalSize'), "{$read} {$name}");
                $this->assertSame([$list->json('totalSize'), $list->json('totalSizeIsMore')], [$response->json('included.'.$name.'.totalSize'), $response->json('included.'.$name.'.totalSizeIsMore')], "{$read} {$name} carries its list's total.");
            }
        }
    }

    /**
     * The include of a name, as the application adds it.
     *
     * @param  RecordIncludes  $includes  Every read's includes.
     * @param  RecordIncludeName  $name  Its name.
     */
    private function includeOf(RecordIncludes $includes, RecordIncludeName $name): RecordInclude
    {
        foreach ($includes->of($name::read()) as $include) {
            if ($include->name() === $name) {
                return $include;
            }
        }
        $this->fail("No part adds the include {$name->value}.");
    }

    /**
     * The person with the most rows of a table, by a column that names them.
     *
     * @param  class-string<Model>  $model  The table's model.
     * @param  string  $column  The column.
     */
    private function mostOf(string $model, string $column): Person
    {
        $key = (new $model)->newQuery()->toBase()->select($column)->groupBy($column)->orderByRaw('count(*) desc')->orderBy($column)->value($column);

        return (new Person)->newQuery()->whereKey($key)->sole();
    }

    /**
     * The record with the most rows of a table that names it, the first such where several tie.
     *
     * @template TRecord of Model
     *
     * @param  class-string<TRecord>  $record  The record's model.
     * @param  class-string<Model>  $model  The table's model.
     * @param  string  $column  The column that names the record.
     * @return TRecord
     */
    private function recordWithMost(string $record, string $model, string $column): Model
    {
        $key = (new $model)->newQuery()->toBase()->whereNotNull($column)->select($column)->groupBy($column)->orderByRaw('count(*) desc')->orderBy($column)->value($column);

        return (new $record)->newQuery()->whereKey($key)->sole();
    }

    /**
     * The person with the most no-shows, among those registered for anything.
     */
    private function mostNoShows(): Person
    {
        $keys = (new Registration)->newQuery()->toBase()->distinct()->pluck('person_id')->all();
        $people = array_values((new Person)->newQuery()->whereKey($keys)->orderBy('id')->get()->all());
        $counts = array_map(count(...), $this->app->make(NoShows::class)->getByPerson($people));
        arsort($counts);

        return (new Person)->newQuery()->whereKey(array_key_first($counts))->sole();
    }

    /**
     * The samples loaded the first time, with the development plugins listed so the set makes saved cards, and
     * the sample admin signed in.
     *
     * @return array<string, string> The admin's headers.
     */
    private function loaded(): array
    {
        $development = [base_path(IntegrationsServiceProvider::DEVELOPMENT_PLUGINS)];
        $this->swap(PluginFolders::class, new PluginFolders([base_path('plugins'), ...$development], $this->app->make(LoggerInterface::class), $development));
        foreach ([PluginRegistry::class, PaymentMethods::class, Charger::class] as $part) {
            $this->app->forgetInstance($part);
        }
        $keys = $this->app->make(SigningKeys::class);
        if (! $keys->exist()) {
            $keys->make();
        }
        $this->app->make(StoredSettings::class)->refresh();
        if (! self::$loaded) {
            $this->asSystem(fn (): array => $this->app->make(SampleSetLoader::class)->load(SampleSize::whole()));
            self::$loaded = true;
        }
        $admin = $this->asSystem(fn (): Person => $this->app->make(SampleAdminFixture::class)->sampleAdmin());

        return $this->asSystem(fn (): array => $this->app->make(CallerFixture::class)->admin($admin))['headers'];
    }

    /**
     * How many statements a piece of work ran.
     *
     * @param  \Closure(): mixed  $work  The work.
     */
    private function statementsOf(\Closure $work): int
    {
        $count = 0;
        DB::listen(static function () use (&$count): void {
            $count++;
        });
        $before = $count;
        $work();

        return $count - $before;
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
