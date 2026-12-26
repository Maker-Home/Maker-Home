<?php

declare(strict_types=1);

namespace Tests\Feature\AccessCards;

use App\Contracts\HookAnnouncer;
use App\Models\AccessCards\AccessCard;
use App\Services\AccessCards\AccessCardNumbers;
use App\Services\AccessCards\AccessCards;
use App\Services\Hooks\OutboxHookAnnouncer;
use App\Support\AccessCards\AccessCardNumber;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;
use Tests\Support\TableText;

/**
 * An access card's number is a secret, kept only as a keyed digest and encrypted under the keyring (ACC-6, LOG-3,
 * AUD-9, SEC-4).
 */
final class AccessCardSecretsTest extends AccessCardsTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->swap(HookAnnouncer::class, $this->app->make(OutboxHookAnnouncer::class));
        $this->app->forgetInstance(AccessCards::class);
    }

    public function test_a_cards_number_is_in_no_answer_table_audit_entry_hook_job_or_log_line_once_assigned(): void
    {
        $admin = $this->cardAdmin();
        $person = $this->people->person();
        $number = $this->newNumber().$this->newNumber();
        $replacement = $this->newNumber().$this->newNumber();

        $assigned = $this->callOperation('POST', $this->cardsOf($person), ['number' => $number], $admin['headers'])->assertStatus(201);
        $replaced = $this->callOperation('POST', $this->cardsOf($person), ['number' => $replacement, 'replacementFor' => $assigned->json('id')], $admin['headers'])->assertStatus(201);
        $listed = $this->callOperation('GET', $this->cardsOf($person), headers: $admin['headers'])->assertStatus(200);
        $unassigned = $this->callOperationFromRead('DELETE', $this->cardsOf($person).'/'.$replaced->json('id'), headers: $admin['headers'])->assertStatus(200);

        foreach ([$assigned, $replaced, $listed, $unassigned] as $response) {
            $this->assertStringNotContainsString($number, (string) $response->getContent());
            $this->assertStringNotContainsString($replacement, (string) $response->getContent());
        }
        $this->assertTrue($this->log->has('info', 'Access card assigned'));
        $this->assertTrue($this->log->has('info', 'Access card unassigned'));
        $logged = json_encode($this->log->entries(), JSON_THROW_ON_ERROR);
        $card = $this->stored(AccessCard::class)->where('public_id', $assigned->json('id'))->sole();
        $numbers = $this->app->make(AccessCardNumbers::class);
        $this->assertSame($number, $numbers->numberOf($card)->text(), 'The row keeps the number encrypted, and it reads back.');
        $this->assertSame($numbers->digest($this->number($number)), $card->number_digest);
        $this->assertNotSame(hash('sha256', $number), $card->number_digest, 'The digest is keyed, not the number\'s plain hash.');
        $this->assertStringStartsWith('{enc:', $card->encrypted_number);
        $tables = array_values(DB::table('information_schema.tables')->whereRaw('table_schema = current_schema()')->where('table_type', 'BASE TABLE')->orderBy('table_name')
            ->pluck('table_name')->map(static fn (mixed $name): string => (string) $name)->all());
        $this->assertContains('access_cards', $tables);
        $this->assertTrue(TableText::anyHolds(['access_cards'], $card->number_digest), 'The search finds what is there.');
        $this->assertTrue(TableText::anyHolds(['hook_outbox'], $card->public_id), 'The hooks were written where they are searched.');
        foreach ([$number, $replacement] as $secret) {
            $this->assertStringNotContainsString($secret, $logged);
            $this->assertFalse(TableText::anyHolds($tables, $secret), 'No column of any table holds the number.');
        }
        foreach ([$card->number_digest, $card->encrypted_number] as $kept) {
            $this->assertFalse(TableText::anyHolds(['audit_entries', 'audit_sensitive_values', 'hook_outbox', 'jobs'], $kept), 'The trail, the hooks and the jobs hold neither form.');
        }
        $entry = DB::table('audit_entries')->where('record_type', 'accessCard')->where('record_public_id', $card->public_id)->where('action', 'created')->sole();
        $changes = json_decode((string) $entry->changes, true);
        $this->assertIsArray($changes);
        $fields = array_column($changes, 'field');
        $this->assertContains('numberDigest', $fields, 'The trail says the digest was set.');
        $this->assertContains('encryptedNumber', $fields, 'And the encrypted number.');
    }

    public function test_an_assignment_sent_with_an_idempotency_key_keeps_no_answer(): void
    {
        $admin = $this->cardAdmin();
        $person = $this->people->person();
        $number = $this->newNumber().$this->newNumber();

        $first = $this->callOperation('POST', $this->cardsOf($person), ['number' => $number], [...$admin['headers'], 'Idempotency-Key' => 'assign-'.$number])->assertStatus(201);
        $again = $this->callOperation('POST', $this->cardsOf($person), ['number' => $number], [...$admin['headers'], 'Idempotency-Key' => 'assign-'.$number])->assertStatus(201);

        $this->assertSame(0, DB::table('idempotency_keys')->where('operation_id', 'assignAccessCard')->count(), 'No answer is kept, so no fingerprint of the number is.');
        $this->assertSame($first->json('id'), $again->json('id'), 'A repeat answers the card as it stands.');
        $this->assertSame(1, $this->stored(AccessCard::class)->where('person_id', $person->id)->count());
    }

    public function test_a_number_refused_is_in_no_log_line_and_no_table(): void
    {
        $admin = $this->cardAdmin();
        $holder = $this->people->person();
        $taken = $this->newNumber().$this->newNumber();
        $this->cardOf($holder, $taken);
        $other = $this->people->person();
        $badShape = $this->newNumber().'-'.$this->newNumber();
        $tooLong = str_repeat($this->newNumber(), 3);
        $log = count($this->log->entries());

        $this->callOperation('POST', $this->cardsOf($other), ['number' => $taken], $admin['headers'])->assertStatus(409);
        $this->callOperation('POST', $this->cardsOf($other), ['number' => $badShape], $admin['headers'])->assertStatus(400);
        $this->callOperation('POST', $this->cardsOf($other), ['number' => $tooLong], $admin['headers'])->assertStatus(400);

        $this->assertGreaterThan($log, count($this->log->entries()), 'The refusals were logged where the search looks.');
        $logged = json_encode($this->log->entries(), JSON_THROW_ON_ERROR);
        $tables = array_values(DB::table('information_schema.tables')->whereRaw('table_schema = current_schema()')->where('table_type', 'BASE TABLE')->orderBy('table_name')
            ->pluck('table_name')->map(static fn (mixed $name): string => (string) $name)->all());
        foreach ([$taken, $badShape, $tooLong] as $refused) {
            $this->assertStringNotContainsString($refused, $logged);
            $this->assertFalse(TableText::anyHolds($tables, $refused), 'No table holds a number refused.');
        }
        $this->assertSame(0, $this->stored(AccessCard::class)->where('person_id', $other->id)->count());
    }

    public function test_one_number_has_one_digest_and_two_numbers_two_and_its_encryption_is_new_each_time(): void
    {
        $numbers = $this->app->make(AccessCardNumbers::class);
        $one = $this->number('0004213377');

        $this->assertSame($numbers->digest($one), $numbers->digestOf('0004213377'));
        $this->assertNotSame($numbers->digest($one), $numbers->digest($this->number('0004213378')));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $numbers->digest($one));
        $this->assertNotSame($numbers->encrypt($one), $numbers->encrypt($one));
        $this->assertSame(['text' => '(hidden)'], ApiTestCase::withoutTags($one->__debugInfo()));
        $this->expectException(\LogicException::class);
        serialize($one);
    }

    /**
     * A number of the test's own, as the part reads it.
     *
     * @param  string  $text  The number.
     */
    private function number(string $text): AccessCardNumber
    {
        $number = AccessCardNumber::parse($text);
        $this->assertNotNull($number);

        return $number;
    }
}
