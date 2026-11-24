<?php

declare(strict_types=1);

namespace Tests\Feature\AccessCards;

use App\Enums\Access\AccessCredentialType;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use App\Http\Requests\Areas\CreateAreaRequest;
use App\Http\Requests\Areas\SetAreaRequirementsRequest;
use App\Http\Requests\Certifications\CreateCertificationRequest;
use App\Http\Requests\Hardware\SetHardwareCredentialTypesRequest;
use App\Http\Requests\Places\OutOfServiceMarkRequest;
use App\Models\Access\AccessRecord;
use App\Models\Areas\Area as Place;
use App\Models\Badges\BadgeEnrollment;
use App\Models\Hardware\Hardware;
use App\Models\People\Person;
use App\Services\Access\AccessCheck;
use App\Services\AccessCards\AccessCards;
use App\Services\Audit\MigrationWindow;
use App\Services\Badges\BadgeEnrollments;
use App\Services\Hardware\CredentialTypesColumn;
use App\Services\Hardware\HardwareService;
use Carbon\CarbonImmutable;
use Database\Fixtures\AccessCardFixture;
use Database\Fixtures\AreaFixture;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Badges\PhoneKey;
use Tests\Support\Hardware\DeviceKeys;
use Tests\Support\TableText;

/**
 * An access card at a reader (docs/design.md ACC-2, ACC-4, ACC-6, ACC-13, ACC-24, SEC-10, LOG-3, P5), end
 * to end with the clock stopped: at a reader whose record says it reads cards, a member's card lets them
 * in and the record says `accessCard`, whatever zeros lead its number and whatever case its letters have,
 * and every refusal is the one decider's own, as for any credential. A number that differs from a card's in
 * any other way is nobody's, as text that is no code is.
 * Everywhere else a card is nobody's, with the answer, the record, the log line and the statements of a
 * text that is no code: at a reader that reads no cards, from a person's token and from a key made for no
 * hardware, and a card never assigned, unassigned, replaced, or asked about before it was assigned. One
 * card resolves to one person. A badge's code where badges are not read is nobody's and is not used up. A
 * card's number is in no record, log line, audit entry, job or answer. Until the migration that keeps what
 * a reader reads has run, every reader reads the codes alone.
 */
final class CardAtReaderTest extends AccessCardsTestCase
{
    /** What a reader that reads every type is told it reads. */
    private const array EVERY_TYPE = ['badge', 'classPass', 'accessCard'];

    /** @var array{person: Person, headers: array<string, string>, grant: mixed} */
    private array $keeper;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        $this->keeper = $this->admin([Area::System->value => Level::Manage, Area::Access->value => Level::Manage, Area::Certifications->value => Level::Manage]);
    }

    public function test_a_members_card_lets_them_in_at_a_reader_that_reads_cards_and_the_record_says_access_card(): void
    {
        $member = $this->states->inGoodStanding();
        $number = $this->newNumber();
        $this->cardOf($member, $number);
        $reader = $this->cardReader(self::EVERY_TYPE);
        $before = $this->lastRecord();

        $answer = $this->check($number, $reader['headers'])->assertStatus(200);

        $this->assertSame([true, '', 'Go ahead'], [$answer->json('allowed'), $answer->json('reason'), $answer->json('line2')]);
        $this->assertStringStartsWith('Sample Person', (string) $answer->json('line1'), 'The person\'s display name, cut to fit.');
        $records = $this->recordsAfter($before);
        $this->assertCount(1, $records);
        $this->assertSame([$member->id, AccessCredentialType::AccessCard, true], [$records[0]->person_id, $records[0]->credential_type, $records[0]->allowed]);
        $this->check($this->codeOf($member), $reader['headers'])->assertStatus(200)->assertJsonPath('allowed', true);
    }

    public function test_a_card_is_refused_for_the_deciders_own_reason_as_any_credential_is(): void
    {
        $reader = $this->cardReader(self::EVERY_TYPE);
        $suspended = $this->cardNumberOf($this->states->suspended());
        $lapsed = $this->cardNumberOf($this->states->lapsed());

        $this->assertSame('suspended', $this->check($suspended, $reader['headers'])->json('reason'));
        $this->assertSame('membershipLapsed', $this->check($lapsed, $reader['headers'])->json('reason'));

        $member = $this->states->inGoodStanding();
        $number = $this->cardNumberOf($member);
        $code = $this->codeOf($member);
        // The reader is placed nowhere, so it asks what every area at the top lists: one of the test's own, listed after the member signed.
        $top = $this->app->make(AreaFixture::class)->area();
        $this->signedAgreements->requireOn((new Place)->newQuery()->where('public_id', $top->id)->firstOrFail(), $this->signedAgreements->agreement());
        $this->assertSame(['agreementMissing', 'Not signed yet'], $this->reasonAndLine($this->check($number, $reader['headers'])), 'Not current in the agreement.');
        $this->assertSame(['agreementMissing', 'Not signed yet'], $this->reasonAndLine($this->check($code, $reader['headers'])), 'As their code is.');
    }

    public function test_a_card_at_a_place_out_of_service_or_requiring_a_certification_is_refused_for_that_reason(): void
    {
        $member = $this->states->inGoodStanding();
        $number = $this->cardNumberOf($member);
        $door = $this->area();
        $reader = $this->cardReader(self::EVERY_TYPE, ['type' => 'area', 'id' => $door]);
        $this->assertTrue($this->check($number, $reader['headers'])->json('allowed'));

        $certification = (string) $this->callOperation('POST', '/api/v1/certifications', ['name' => 'Door walk-through '.$this->ids->next()->value], $this->keeper['headers'])->assertStatus(201)->json('id');
        $this->callOperationFromRead('PUT', '/api/v1/areas/'.$door.'/requirements', ['certifications' => [['certificationId' => $certification, 'required' => true]]], $this->keeper['headers'])->assertStatus(200);
        $this->assertSame('certificationMissing', $this->check($number, $reader['headers'])->json('reason'), 'Uncertified.');

        $this->callOperationFromRead('POST', '/api/v1/areas/'.$door.'/takeOutOfService', ['reason' => 'Lock being replaced'], $this->keeper['headers'])->assertStatus(200);
        $this->assertSame(['outOfService', 'Out of service'], $this->reasonAndLine($this->check($number, $reader['headers'])));
    }

    public function test_a_card_is_let_in_whatever_zeros_lead_its_number_and_whatever_case_its_letters_have_both_ways(): void
    {
        $reader = $this->cardReader(self::EVERY_TYPE)['headers'];
        $padded = 'q'.strtolower($this->newNumber());
        $this->cardOf($this->states->inGoodStanding(), '0000'.$padded);
        $bare = 'r'.strtolower($this->newNumber());
        $this->cardOf($this->states->inGoodStanding(), $bare);
        $lower = 's'.strtolower($this->newNumber());
        $this->cardOf($this->states->inGoodStanding(), $lower);
        $upper = 'T'.strtoupper($this->newNumber());
        $this->cardOf($this->states->inGoodStanding(), $upper);

        $scans = [
            'bound with zeros, scanned without' => $padded,
            'bound with zeros, scanned with others' => '00'.$padded,
            'bound without zeros, scanned with them' => '000000'.$bare,
            'bound in small letters, scanned in capitals' => strtoupper($lower),
            'bound in capitals, scanned in small letters' => strtolower($upper),
            'with zeros and in the other case' => '0'.strtoupper($padded),
        ];
        foreach ($scans as $scan => $text) {
            $before = $this->lastRecord();
            $this->assertTrue($this->check($text, $reader)->assertStatus(200)->json('allowed'), $scan);
            $records = $this->recordsAfter($before);
            $this->assertCount(1, $records, $scan);
            $this->assertSame(AccessCredentialType::AccessCard, $records[0]->credential_type, $scan);
        }
    }

    public function test_a_number_of_zeros_alone_and_one_of_64_characters_are_read_in_their_one_form(): void
    {
        $reader = $this->cardReader(self::EVERY_TYPE)['headers'];
        $this->cardOf($this->states->inGoodStanding(), '0000');
        $long = '000'.strtolower(substr($this->newNumber().$this->newNumber().$this->newNumber(), 0, 61));
        $this->assertSame(64, strlen($long));
        $this->cardOf($this->states->inGoodStanding(), $long);

        foreach (['0', '00', '0000', '000000'] as $n => $text) {
            $this->assertTrue($this->check($text, $reader)->json('allowed'), "Zeros alone, scan {$n}.");
        }
        $this->assertTrue($this->check(strtoupper(substr($long, 3)), $reader)->json('allowed'), 'The long number without its zeros, in capitals.');
        $this->assertTrue($this->check($long, $reader)->json('allowed'), 'The long number as it was typed.');
    }

    public function test_a_number_that_differs_from_a_card_in_any_other_way_is_nobodys_as_text_that_is_no_code(): void
    {
        $reader = $this->cardReader(self::EVERY_TYPE)['headers'];
        $number = '00q'.strtolower($this->newNumber());
        $this->cardOf($this->states->inGoodStanding(), $number);
        $this->assertTrue($this->check($number, $reader)->json('allowed'));

        $this->assertNobodysAlike($reader, [
            'not a code at all',
            '00q0'.substr($number, 3),
            $number.'0',
            '00w'.substr($number, 3),
            ' '.$number,
            '1'.$number,
        ], 'a reader that reads cards');
    }

    public function test_a_card_where_cards_are_not_read_is_nobodys_with_the_answer_record_log_line_and_statements_of_text_that_is_no_code(): void
    {
        $member = $this->states->inGoodStanding();
        $number = $this->newNumber();
        $this->cardOf($member, $number);
        $callers = [
            'a reader that reads codes alone' => $this->cardReader(['badge', 'classPass'])['headers'],
            'a reader that reads badges alone' => $this->cardReader(['badge'])['headers'],
            'a reader added with no list' => $this->setUpReader($this->keeper['headers'])['headers'],
            'a key made for no hardware' => $this->reader(),
            'a person\'s token' => $this->keeper['headers'],
        ];

        foreach ($callers as $caller => $headers) {
            $this->assertNobodysAlike($headers, ['not a code at all', $number], $caller);
        }
        $this->assertSame([], $this->stored(AccessRecord::class)->where('person_id', $member->id)->pluck('id')->all(), 'No check was the member\'s.');
    }

    public function test_a_card_never_assigned_unassigned_replaced_or_before_it_was_assigned_is_nobodys_at_a_reader_that_reads_cards(): void
    {
        $reader = $this->cardReader(self::EVERY_TYPE)['headers'];
        $cards = $this->app->make(AccessCards::class);
        $unassigned = $this->newNumber();
        $cards->unassign($this->cardOf($this->states->inGoodStanding(), $unassigned));
        $holder = $this->states->inGoodStanding();
        $replaced = $this->newNumber();
        $replacement = $this->newNumber();
        $old = $this->cardOf($holder, $replaced);
        $this->app->make(AccessCardFixture::class)->assign($holder, $replacement, $old->public_id);
        $later = $this->newNumber();
        $now = CarbonImmutable::now();
        $this->travelTo($now->addHour());
        $this->cardOf($this->states->inGoodStanding(), $later);
        $this->travelTo($now);

        $this->assertNobodysAlike($reader, ['not a code at all', $this->newNumber(), $unassigned, $replaced, $later], 'a reader that reads cards');
        $this->assertTrue($this->check($replacement, $reader)->json('allowed'), 'The card that replaced it is the person\'s.');
        $this->travelTo($now->addHours(2));
        $this->assertTrue($this->check($later, $reader)->json('allowed'), 'Once it was assigned, it is.');
    }

    public function test_one_card_resolves_to_one_person_and_a_card_handed_on_to_the_second_alone_at_the_same_moment_too(): void
    {
        $reader = $this->cardReader(self::EVERY_TYPE)['headers'];
        $first = $this->states->inGoodStanding();
        $second = $this->states->inGoodStanding();
        $number = $this->newNumber();
        $this->app->make(AccessCards::class)->unassign($this->cardOf($first, $number));
        $this->cardOf($second, $number);
        $before = $this->lastRecord();

        $this->assertTrue($this->check($number, $reader)->json('allowed'), 'At the very moment it was handed on.');
        $this->travel(5)->minutes();
        $this->assertTrue($this->check($number, $reader)->json('allowed'));

        $people = array_map(static fn (AccessRecord $record): ?int => $record->person_id, $this->recordsAfter($before));
        $this->assertSame([$second->id, $second->id], $people, 'The second holder alone, never the first.');
    }

    public function test_a_badges_code_at_a_reader_that_reads_cards_alone_is_nobodys_and_still_works_at_the_next_reader(): void
    {
        $member = $this->states->inGoodStanding();
        $phone = PhoneKey::make();
        $enrollment = $this->app->make(BadgeEnrollments::class)->enroll($member, $phone->publicKey(), 'Sample phone');
        $this->assertInstanceOf(BadgeEnrollment::class, $enrollment);
        $code = $phone->code($member->public_id, $enrollment->public_id, CarbonImmutable::now()->getTimestamp() - 1);
        $cardsAlone = $this->cardReader(['accessCard'])['headers'];
        $codes = $this->cardReader(['badge', 'classPass'])['headers'];
        $uses = DB::table('badge_enrollment_uses')->where('badge_enrollment_id', $enrollment->id)->count();

        $this->assertSame([false, 'credentialUnknown'], [$this->check($code, $cardsAlone)->json('allowed'), $this->check($code, $cardsAlone)->json('reason')]);
        $this->assertSame($uses, DB::table('badge_enrollment_uses')->where('badge_enrollment_id', $enrollment->id)->count(), 'The code was not used.');
        $this->assertTrue($this->check($code, $codes)->json('allowed'), 'It works at the next reader.');
        $this->assertSame('badgeReplayed', $this->check($code, $codes)->json('reason'), 'And is used there once.');
    }

    public function test_a_cards_number_is_in_no_record_log_line_audit_entry_job_or_answer_after_its_checks(): void
    {
        $member = $this->states->inGoodStanding();
        $number = $this->newNumber().$this->newNumber();
        $this->cardOf($member, $number);
        $reads = $this->cardReader(self::EVERY_TYPE)['headers'];
        $readsNot = $this->cardReader(['badge'])['headers'];

        $answers = [
            $this->check($number, $reads)->assertJsonPath('allowed', true),
            $this->check($number, $readsNot)->assertJsonPath('reason', 'credentialUnknown'),
            $this->check($number, $this->keeper['headers'])->assertJsonPath('reason', 'credentialUnknown'),
            $this->callOperation('GET', '/api/v1/accessRecords?personId='.$member->public_id, headers: $this->keeper['headers']),
        ];

        foreach ($answers as $answer) {
            $this->assertStringNotContainsString($number, (string) $answer->getContent());
        }
        $this->assertTrue($this->log->has('info', 'Access checked'));
        $this->assertStringNotContainsString($number, json_encode($this->log->entries(), JSON_THROW_ON_ERROR));
        $tables = array_values(DB::table('information_schema.tables')->whereRaw('table_schema = current_schema()')->where('table_type', 'BASE TABLE')->orderBy('table_name')
            ->pluck('table_name')->map(static fn (mixed $name): string => (string) $name)->all());
        $this->assertContains('access_records', $tables);
        $this->assertFalse(TableText::anyHolds($tables, $number), 'No column of any table holds the number: no record, audit entry or job.');
    }

    public function test_while_the_column_is_pending_a_reader_reads_the_codes_alone(): void
    {
        $member = $this->states->inGoodStanding();
        $number = $this->cardNumberOf($member);
        $code = $this->codeOf($member);
        $reader = $this->cardReader(self::EVERY_TYPE)['headers'];
        $this->assertTrue($this->check($number, $reader)->json('allowed'));

        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('ALTER TABLE hardware DROP COLUMN credential_types');
            });
            $this->app->instance(CredentialTypesColumn::class, new CredentialTypesColumn($this->app->make(ConnectionResolverInterface::class)));
            foreach ([HardwareService::class, AccessCheck::class] as $holder) {
                $this->app->forgetInstance($holder);
            }
            // A route keeps the controller it made, so each is made again, as a new process would.
            foreach (Route::getRoutes()->getRoutes() as $route) {
                $route->flushController();
            }

            $this->assertSame('credentialUnknown', $this->check($number, $reader)->json('reason'), 'No card is read until the update finishes.');
            $this->assertTrue($this->check($code, $reader)->json('allowed'), 'The codes are read.');
        } finally {
            DB::rollBack();
            $this->app->forgetInstance(CredentialTypesColumn::class);
        }
    }

    /**
     * Call an operation, as the base class does, forgetting the form requests this test binds after it.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        $response = parent::callOperation($method, $uri, $body, $headers);
        foreach ([CreateAreaRequest::class, SetAreaRequirementsRequest::class, OutOfServiceMarkRequest::class, CreateCertificationRequest::class, SetHardwareCredentialTypesRequest::class] as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }

        return $response;
    }

    /**
     * That each text is answered at one caller as the first is: the same body, record, log line and
     * number of statements, with no person and no type.
     *
     * @param  array<string, string>  $headers  The caller's headers.
     * @param  list<string>  $texts  The texts, the first one that is no code.
     * @param  string  $caller  Who calls, for the failure's words.
     */
    private function assertNobodysAlike(array $headers, array $texts, string $caller): void
    {
        // The first call stamps the caller's last call, which a later one within ten seconds does not.
        $this->check($texts[0], $headers)->assertStatus(200);
        $seen = [];
        foreach ($texts as $n => $text) {
            $before = $this->lastRecord();
            $logged = count($this->log->entries());
            $body = '';
            $statements = $this->statementsOf(function () use ($text, $headers, &$body): void {
                $body = (string) $this->check($text, $headers)->assertStatus(200)->getContent();
            });
            $written = $this->recordsAfter($before);
            $this->assertCount(1, $written, "{$caller}, text {$n}: one record.");
            $logs = array_values(array_filter(array_slice($this->log->entries(), $logged), static fn (array $entry): bool => $entry['message'] === 'Access checked'));
            $seen[] = [
                'body' => $body,
                'record' => array_diff_key($written[0]->getAttributes(), array_flip(['id', 'public_id', 'checked_at', 'created_at', 'updated_at'])),
                'log' => $logs,
                'statements' => $statements,
            ];
        }

        $this->assertStringContainsString('"reason":"credentialUnknown"', $seen[0]['body'], $caller);
        $this->assertNull($seen[0]['record']['person_id'], $caller);
        $this->assertNull($seen[0]['record']['credential_type'], $caller);
        $this->assertCount(1, $seen[0]['log'], $caller);
        foreach ($seen as $n => $one) {
            $this->assertSame($seen[0], $one, "{$caller}, text {$n}: the same answer, record, log line and statements as text that is no code.");
        }
    }

    /**
     * A reader added through the operation with the types it reads, located where given, and set up.
     *
     * @param  list<string>  $types  The types it reads.
     * @param  ?array{type: string, id: string}  $location  Where it is located; null for nowhere.
     * @return array{id: string, headers: array<string, string>}
     */
    private function cardReader(array $types, ?array $location = null): array
    {
        $body = ['name' => 'Card reader '.$this->ids->next()->value, 'type' => 'reader', 'credentialTypes' => $types, ...($location === null ? [] : ['location' => $location])];
        $added = $this->callOperation('POST', '/api/v1/hardware', $body, $this->keeper['headers'])->assertStatus(201)->assertJsonPath('credentialTypes', $types);
        $key = DeviceKeys::make($this->app, (new Hardware)->newQuery()->where('public_id', (string) $added->json('id'))->sole(), $this->people->person()->publicId())->text->text();

        return ['id' => (string) $added->json('id'), 'headers' => ['MH-Integration-Key' => $key]];
    }

    /**
     * A new card's number, assigned to a person.
     *
     * @param  Person  $person  Whose it is.
     */
    private function cardNumberOf(Person $person): string
    {
        $number = $this->newNumber();
        $this->cardOf($person, $number);

        return $number;
    }

    /**
     * An area at the top, made through the operation.
     *
     * @return string Its id.
     */
    private function area(): string
    {
        return (string) $this->callOperation('POST', '/api/v1/areas', ['name' => 'Area '.$this->ids->next()->value, 'parentId' => null], $this->keeper['headers'])->assertStatus(201)->json('id');
    }

    /**
     * The reason and the first line of an answer.
     *
     * @param  TestResponse<Response>  $answer  The answer.
     * @return list<mixed>
     */
    private function reasonAndLine(TestResponse $answer): array
    {
        return [$answer->assertStatus(200)->json('reason'), $answer->json('line1')];
    }

    /**
     * How many statements some work sends to the database.
     *
     * @param  \Closure(): mixed  $work  The work.
     */
    private function statementsOf(\Closure $work): int
    {
        /** @var \ArrayObject<int, string> $seen */
        $seen = new \ArrayObject;
        DB::listen(static function (QueryExecuted $query) use ($seen): void {
            $seen->append($query->sql);
        });
        $work();
        $made = $seen->count();
        // The listener stays for the rest of the test, so what it saw is set aside for a later count.
        $seen->exchangeArray([]);

        return $made;
    }
}
