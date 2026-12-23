<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use App\Contracts\ActorContext;
use App\Models\People\Person;
use App\Services\Audit\AuditChainVerifier;
use App\Services\Audit\AuditFingerprinter;
use App\Services\Audit\MigrationWindow;
use App\Support\PublicId;
use Database\Fixtures\PersonFixture;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\FakeActorContext;
use Tests\TestCase;

/**
 * `mh oneoff rewrite-public-ids` gives every id not of the length a new one, once, and writes it wherever the old one
 * named the record, the audit trail's chain made again.
 *
 * No code makes an id of another length now, so the test writes them as a database made under the other length held
 * them: a person's id, the audit trail's entries about them and their chain, written by hand as a migration's work; the
 * run's database keeps every other test's rows, all of the length, so the run changes the rows written here and nothing
 * else. The tests marked slow are out of the default run: `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class RewritePublicIdsCommandTest extends TestCase
{
    public function test_every_id_of_another_length_is_given_a_new_one_named_wherever_the_old_one_was_and_the_chain_still_holds(): void
    {
        $person = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): Person => $this->app->make(PersonFixture::class)->person());
        $old = 'Before'.str_repeat('0', 15).'1';
        $entries = DB::table('audit_entries')->where('record_public_id', $person->public_id)->count();
        $people = DB::table('people')->count();
        $this->writeAsBefore($person->public_id, $old);
        $this->assertSame($entries, DB::table('audit_entries')->where('record_public_id', $old)->count(), 'The trail names the person by the old id before the run.');
        $this->assertTrue($this->app->make(AuditChainVerifier::class)->verify()->isWhole(), 'The chain holds before the run.');

        [$dry, $said] = $this->runCommand('mh:oneoff:rewrite-public-ids');
        $this->assertSame(0, $dry);
        $this->assertStringContainsString('people', $said);
        $this->assertSame(1, DB::table('people')->where('public_id', $old)->count(), 'A dry run changes nothing.');

        [$exit, $output] = $this->runCommand('mh:oneoff:rewrite-public-ids', ['--dry-run' => 'no']);

        $this->assertSame(0, $exit, $output);
        $new = (string) DB::table('people')->where('id', $person->id)->value('public_id');
        $this->assertMatchesRegularExpression(PublicId::PATTERN, $new);
        $this->assertSame($people, DB::table('people')->count());
        $this->assertSame(0, DB::table('audit_entries')->where('record_public_id', $old)->count());
        $this->assertSame($entries, DB::table('audit_entries')->where('record_public_id', $new)->count(), 'Every entry about the person names the new id.');
        $this->assertSame(0, DB::table('audit_entries')->whereRaw('changes::text LIKE ?', ['%'.$old.'%'])->count(), 'No entry\'s changes name the old id.');
        $this->assertTrue($this->app->make(AuditChainVerifier::class)->verify()->isWhole(), 'The chain holds after the run.');
        $this->assertStringContainsString('Entries of the audit trail given a new fingerprint', $output);

        [$again, $nothing] = $this->runCommand('mh:oneoff:rewrite-public-ids', ['--dry-run' => 'no']);
        $this->assertSame(0, $again);
        $this->assertStringContainsString('nothing to do', $nothing);
    }

    public function test_an_old_id_inside_a_longer_serialized_string_is_replaced_and_the_string_given_its_new_length(): void
    {
        $job = 0;
        [, $new] = $this->rewriteAround(function (string $old) use (&$job): void {
            $job = $this->job(serialize(['ref' => 'referral:'.$old, 'note' => 'kept']));
        });

        $read = unserialize($this->payloadOf($job));
        $this->assertSame(['ref' => 'referral:'.$new, 'note' => 'kept'], $read, 'The payload unserializes, the new id inside the longer string.');
    }

    public function test_an_old_id_inside_a_serialized_command_kept_in_a_json_payload_is_replaced_and_the_command_still_unserializes(): void
    {
        $job = 0;
        [, $new] = $this->rewriteAround(function (string $old) use (&$job): void {
            $command = serialize(['link' => 'https://example.org/people/'.$old.'/café', 'quote' => 'a "said" b']);
            $job = $this->job(json_encode(['data' => ['command' => $command]], \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR));
        });

        $payload = json_decode($this->payloadOf($job), true, 512, \JSON_THROW_ON_ERROR);
        $this->assertIsArray($payload);
        $this->assertSame(['link' => 'https://example.org/people/'.$new.'/café', 'quote' => 'a "said" b'], unserialize($payload['data']['command']));
    }

    public function test_the_cache_is_emptied(): void
    {
        $this->rewriteAround(function (string $old): void {
            DB::table('cache')->insert(['key' => 'mh-cache-rewrite', 'value' => serialize('referral:'.$old), 'expiration' => time() + 3600]);
        });

        $this->assertSame(0, DB::table('cache')->count());
    }

    /**
     * Put an item on the job queue that no worker takes, for the run to read.
     *
     * @param  string  $payload  Its payload.
     * @return int Its row's id.
     */
    private function job(string $payload): int
    {
        return DB::table('jobs')->insertGetId(['queue' => 'rewriteTest', 'payload' => $payload, 'attempts' => 0, 'available_at' => 0, 'created_at' => 0]);
    }

    /**
     * An item's payload after the run, the item taken off the queue.
     *
     * @param  int  $job  Its row's id.
     */
    private function payloadOf(int $job): string
    {
        $payload = (string) DB::table('jobs')->where('id', $job)->value('payload');
        DB::table('jobs')->where('id', $job)->delete();

        return $payload;
    }

    /**
     * Give a person an id of another length, write what a test needs around it, and run the rewrite.
     *
     * @param  \Closure(string): void  $around  Writes the rows that name the old id.
     * @return array{0: string, 1: string} The old id and the new.
     */
    private function rewriteAround(\Closure $around): array
    {
        $person = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): Person => $this->app->make(PersonFixture::class)->person());
        $old = 'Before'.str_repeat('0', 15).'2';
        $this->writeAsBefore($person->public_id, $old);
        $around($old);

        [$exit, $output] = $this->runCommand('mh:oneoff:rewrite-public-ids', ['--dry-run' => 'no']);
        $this->assertSame(0, $exit, $output);

        return [$old, (string) DB::table('people')->where('id', $person->id)->value('public_id')];
    }

    /**
     * Write a person's id as a database made before held it: the person's row, and the trail's entries that name
     * them, their chain made again over what they now hold.
     *
     * @param  string  $current  The person's id now.
     * @param  string  $old  The id of another length to give them.
     */
    private function writeAsBefore(string $current, string $old): void
    {
        $fingerprinter = $this->app->make(AuditFingerprinter::class);
        $this->app->make(MigrationWindow::class)->during(static function () use ($current, $old, $fingerprinter): void {
            DB::transaction(static function () use ($current, $old, $fingerprinter): void {
                DB::statement('ALTER TABLE audit_entries DISABLE TRIGGER USER');
                DB::table('people')->where('public_id', $current)->update(['public_id' => $old]);
                DB::update('UPDATE audit_entries SET record_public_id = ? WHERE record_public_id = ?', [$old, $current]);
                DB::update('UPDATE audit_entries SET changes = replace(changes::text, ?, ?)::jsonb WHERE changes::text LIKE ?', ['"'.$current.'"', '"'.$old.'"', '%"'.$current.'"%']);
                $first = (int) DB::table('audit_entries')->where('record_public_id', $old)->min('sequence');
                $previous = $first > 1 ? (string) DB::table('audit_entries')->where('sequence', $first - 1)->value('fingerprint') : AuditFingerprinter::GENESIS;
                foreach (DB::table('audit_entries')->where('sequence', '>=', $first)->orderBy('sequence')->get() as $row) {
                    $columns = [...(array) $row, 'previous_fingerprint' => $previous];
                    $previous = $fingerprinter->fingerprint($columns);
                    DB::update('UPDATE audit_entries SET previous_fingerprint = ?, fingerprint = ? WHERE id = ?', [$columns['previous_fingerprint'], $previous, $columns['id']]);
                }
                DB::statement('ALTER TABLE audit_entries ENABLE TRIGGER USER');
            });
        });
    }
}
