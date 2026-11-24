<?php

declare(strict_types=1);

namespace Tests\Feature\Documents;

use App\Enums\Catalogue\Permission;
use App\Services\Audit\MigrationWindow;
use App\Services\Documents\DocumentSigningColumns;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;

/**
 * The documents on a database whose migration that keeps signing is pending, and that migration
 * (docs/design.md CNT-7; docs/codingStandards.md, Code survives a pending migration): the columns are dropped
 * inside the migration window and the documents part is asked again, as a server just started would ask. No
 * document must be signed: each answers so, the list kept to those that must be signed keeps none, signing is
 * not set, and a day to sign again by is refused naming the field while a version without one is published.
 * Then the migration runs: every document need not be signed, no other value and no audit entry changes, and the
 * kept answers of the two operations whose answer gained a field are removed while the others are kept.
 *
 * Its test takes seconds, so it is in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class DocumentSigningPendingTest extends SignedDocumentsTestCase
{
    /** The migration that keeps whether a document must be signed. */
    private const string SIGNING_MIGRATION = '2026_11_19_652101_let_a_document_require_signing.php';

    public function test_while_the_migration_is_pending_no_document_must_be_signed_and_after_it_every_one_need_not(): void
    {
        $agreement = $this->documents->agreement(holdsMemberships: true, signatureLifetimeDays: 30);
        $plain = $this->documents->document();
        $path = self::pathOf($agreement);
        [, $as] = $this->signedIn([Permission::MessagesDocumentSigningDelete, Permission::MessagesDocumentSigningEdit, Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate]);
        [, $viewer] = $this->signedIn([Permission::MessagesDocumentView]);
        $tag = bin2hex(random_bytes(6));
        $ours = [$agreement->public_id, $plain->public_id];

        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('ALTER TABLE documents DROP COLUMN signing, DROP COLUMN signing_holds_memberships_from, DROP COLUMN signing_lifetime_days');
                DB::statement('ALTER TABLE document_versions DROP COLUMN sign_again_by');
            });
            $this->guardedAgain();

            $this->callOperation('GET', $path)->assertStatus(200)->assertJsonPath('signing', null);
            $this->assertSame([], $this->ofOurs('/api/v1/documents?signing=true&limit=200', $viewer, $ours));
            $this->assertCount(2, $this->ofOurs('/api/v1/documents?signing=false&limit=200', $viewer, $ours));
            $refused = $this->publish($path, ['title' => 'Release', 'body' => "Again.\n", 'signAgainBy' => $this->dayAhead(3)], $as)->assertStatus(400);
            $this->assertSame('You can\'t require everyone to sign again until the update finishes.', $refused->json('error.fields.signAgainBy'));
            $this->publish($path, ['title' => 'Release', 'body' => "Published while pending.\n"], $as)->assertStatus(201)->assertJsonPath('version', 2)->assertJsonPath('signing', null);
            $this->callOperation('GET', $path.'/versions/2', headers: $viewer)->assertStatus(200)->assertJsonPath('signAgainBy', null);
            $this->setSigning($plain, ['holdsMemberships' => false, 'signatureLifetimeDays' => null], $as)->assertStatus(503)
                ->assertJsonPath('error.code', 'unavailable')->assertJsonPath('error.message', 'You can\'t require signing until the update finishes.');
            $this->callOperation('DELETE', self::pathOf($plain).'/signing', headers: $this->withTagOf(self::pathOf($plain), $as))->assertStatus(200)->assertJsonPath('signing', null);
            $made = $this->callOperation('POST', '/api/v1/documents', ['title' => 'Made while pending', 'body' => '', 'audience' => null], [...$as, 'Idempotency-Key' => 'pending-'.$tag])->assertStatus(201)->assertJsonPath('signing', null);
            $ours[] = (string) $made->json('id');

            $before = $this->documentsWithout(['signing'], $ours);
            $entries = DB::table('audit_entries')->count();
            $migration = require base_path('database/migrations/'.self::SIGNING_MIGRATION);
            $now = now()->toDateTimeString();
            $this->app->make(MigrationWindow::class)->during(static function () use ($migration, $tag, $now): void {
                // The kept answers are written as the working store keeps them, inside the window the migrator opens.
                foreach (['createDocument', 'publishDocumentVersion', 'changeDocument', 'readEvent'] as $operation) {
                    DB::table('idempotency_keys')->insert(['caller' => 'person:'.$tag, 'operation_id' => $operation, 'key' => "kept-{$operation}-{$tag}", 'request_fingerprint' => str_repeat('d', 64), 'status' => 201, 'body' => '{}', 'created_at' => $now]);
                }
                $migration->up();
                $migration->up();
            });
            $this->guardedAgain();

            $this->assertSame([false, false, false], DB::table('documents')->whereIn('public_id', $ours)->pluck('signing')->all());
            $this->assertSame($before, $this->documentsWithout(['signing', 'signing_holds_memberships_from', 'signing_lifetime_days'], $ours), 'No other value changes.');
            $this->assertSame([null, null, null], DB::table('documents')->whereIn('public_id', $ours)->pluck('signing_lifetime_days')->all());
            $this->assertSame(0, DB::table('document_versions')->whereNotNull('sign_again_by')->count());
            $this->assertSame($entries, DB::table('audit_entries')->count(), 'No audit entry is written or altered.');
            $this->assertSame(['changeDocument', 'readEvent'], DB::table('idempotency_keys')->where('caller', 'person:'.$tag)->orderBy('operation_id')->pluck('operation_id')->all());
            $this->callOperation('GET', $path)->assertStatus(200)->assertJsonPath('signing', null);
            $this->setSigning($plain, ['holdsMemberships' => false, 'signatureLifetimeDays' => 7], $as)->assertStatus(200)->assertJsonPath('signing.signatureLifetimeDays', 7);
        } finally {
            DB::rollBack();
            $this->guardedAgain();
        }
    }

    /**
     * Ask the documents part again whether the columns are there, as a server just started would.
     */
    private function guardedAgain(): void
    {
        $this->app->instance(DocumentSigningColumns::class, new DocumentSigningColumns($this->app->make(ConnectionResolverInterface::class)));
    }

    /**
     * Some documents' rows, without some columns, by id.
     *
     * @param  list<string>  $without  The columns left out.
     * @param  list<string>  $ids  The documents' public ids.
     * @return list<array<string, mixed>>
     */
    private function documentsWithout(array $without, array $ids): array
    {
        $rows = DB::table('documents')->whereIn('public_id', $ids)->orderBy('id')->get()
            ->map(static fn (object $row): array => array_diff_key((array) $row, array_flip($without)))->values()->all();

        return array_values($rows);
    }

    /**
     * The ids of some documents a list gives, in its order.
     *
     * @param  string  $uri  The list's path and query.
     * @param  array<string, string>  $headers  Headers to send.
     * @param  list<string>  $ours  The ids looked for.
     * @return list<string>
     */
    private function ofOurs(string $uri, array $headers, array $ours): array
    {
        return array_keys($this->rowsOfOurs($uri, $headers, $ours));
    }

    /**
     * The rows of some documents a list gives, by id in its order, every page read, so that what other tests of
     * the run left in the list does not matter.
     *
     * @param  string  $uri  The list's path and query.
     * @param  array<string, string>  $headers  Headers to send.
     * @param  list<string>  $ours  The ids looked for.
     * @return array<string, array<string, mixed>>
     */
    private function rowsOfOurs(string $uri, array $headers, array $ours): array
    {
        $rows = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', $uri.($cursor === null ? '' : '&cursor='.urlencode((string) $cursor)), headers: $headers)->assertStatus(200);
            foreach ((array) $page->json('items') as $row) {
                if (is_array($row) && in_array($row['id'] ?? null, $ours, true)) {
                    $rows[(string) $row['id']] = $row;
                }
            }
            $cursor = $page->json('nextCursor');
        } while ($cursor !== null);

        return $rows;
    }
}
