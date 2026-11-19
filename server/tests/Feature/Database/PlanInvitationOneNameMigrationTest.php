<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Services\Audit\AuditChainVerifier;
use App\Services\Audit\MigrationWindow;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Database\MigratesAnOlderSchema;
use Tests\TestCase;
use Tests\TestRun;

/**
 * The migration that gives an invitation to a plan one name (database/migrations/2026_11_19_492101_give_a_plan_invitation_one_name.php,
 * docs/design.md MEM-2, MEM-13, OPS-11), run on a database that holds invitations: a scratch database is
 * made from every migration before it, on the code of today, and holds an invitation with a first and a
 * last name, each with spaces at its ends, one whose last name is empty, and kept answers of
 * addMembershipPerson and of another operation, in the old shape. The migration is run, and each
 * invitation's legal name is its two names joined by one space, with no space where the last name was
 * empty; the last name's column is gone; the kept answer of addMembershipPerson is gone and the other's is
 * there; and the trail holds one new entry, the rename's, as the system's doing, and no entry written
 * before differs. Its body run once more writes no second entry and changes nothing. The chain still holds.
 *
 * The old-shaped rows are written with plain statements, inside the window the migrator opens, because no
 * code writes the old shape any more.
 *
 * Its test takes seconds, so it is in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class PlanInvitationOneNameMigrationTest extends TestCase
{
    use MigratesAnOlderSchema;

    /** The migration under test, by its file name. */
    private const string MIGRATION = '2026_11_19_492101_give_a_plan_invitation_one_name.php';

    #[Group('slow')]
    public function test_each_invitation_holds_its_two_names_as_one_legal_name_with_one_entry(): void
    {
        $scratch = TestRun::current()->name.'i';
        $server = $this->lockedServerConnection($scratch);
        $connectionName = DB::getDefaultConnection();
        $setting = "database.connections.{$connectionName}.database";
        $original = config($setting);
        try {
            $server->exec('CREATE DATABASE "'.$scratch.'"');
            config([$setting => $scratch]);
            DB::purge($connectionName);

            $files = $this->migrationFiles();
            $this->migrateAnOlderSchema(array_values(array_filter($files, static fn (string $file): bool => strcmp(basename($file), self::MIGRATION) < 0)));
            $ids = $this->writeOldRows();
            $entries = DB::select('SELECT * FROM audit_entries ORDER BY id');
            $last = (int) (end($entries)->id ?? 0);

            $this->migrate([database_path('migrations/'.self::MIGRATION)]);

            $this->assertSame('Robin Example', DB::table('membership_invitations')->where('id', $ids['both'])->value('legal_name'), 'The two names are joined by one space.');
            $this->assertSame('Sam', DB::table('membership_invitations')->where('id', $ids['firstOnly'])->value('legal_name'), 'An empty last name leaves no space.');
            $this->assertFalse(DB::getSchemaBuilder()->hasColumn('membership_invitations', 'first_name'));
            $this->assertFalse(DB::getSchemaBuilder()->hasColumn('membership_invitations', 'last_name'));
            $this->assertSame(['readEvent'], DB::table('idempotency_keys')->whereIn('key', ['kept-add', 'kept-other'])->pluck('operation_id')->all(), 'The other operation\'s kept answer is still there.');

            $new = DB::select('SELECT * FROM audit_entries WHERE id > ? ORDER BY id', [$last]);
            $this->assertCount(1, $new, 'The rename writes one entry.');
            $entry = $new[0];
            $this->assertSame(['change', 'updated', 'system', 'migration:giveAPlanInvitationOneName', 'databaseMigration', '2026_11_19_492101_give_a_plan_invitation_one_name'], [$entry->type, $entry->action, $entry->actor_type, $entry->cause, $entry->record_type, $entry->record_public_id]);
            $named = [];
            foreach (json_decode((string) $entry->changes, true) as $change) {
                $named[$change['field']] = [$change['before'], $change['after']];
            }
            $this->assertSame(['membership_invitations.first_name', 'membership_invitations.legal_name'], $named['column.membership_invitations.first_name'] ?? null);
            $this->assertSame(['lastName', 'legalName'], $named['field.membershipInvitation.lastName'] ?? null);
            $this->assertEquals($entries, DB::select('SELECT * FROM audit_entries WHERE id <= ? ORDER BY id', [$last]), 'No entry written before differs.');

            $before = DB::select('SELECT id, legal_name, updated_at FROM membership_invitations ORDER BY id');
            DB::transaction(static function (): void {
                app(MigrationWindow::class)->during(static function (): void {
                    (require database_path('migrations/'.self::MIGRATION))->up();
                });
            });
            $this->assertSame(1, DB::table('audit_entries')->where('id', '>', $last)->count(), 'Run again, it writes no second entry.');
            $this->assertEquals($before, DB::select('SELECT id, legal_name, updated_at FROM membership_invitations ORDER BY id'), 'Run again, it changes no invitation.');

            $later = array_values(array_filter($files, static fn (string $file): bool => strcmp(basename($file), self::MIGRATION) > 0));
            if ($later !== []) {
                $this->migrate($later);
            }
            $verdict = $this->app->make(AuditChainVerifier::class)->verify();
            $this->assertNull($verdict->brokenAt, (string) $verdict->reason);
        } finally {
            DB::disconnect($connectionName);
            config([$setting => $original]);
            DB::purge($connectionName);
            $server->exec('DROP DATABASE IF EXISTS "'.$scratch.'" WITH (FORCE)');
        }
    }

    /**
     * Write a payer on a plan, two invitations, one with both names and one with an empty last name, and two
     * kept answers, in the old shape.
     *
     * @return array<string, int> The invitations' row keys, by what they are.
     */
    private function writeOldRows(): array
    {
        return $this->app->make(MigrationWindow::class)->during(static function (): array {
            $now = now()->toDateTimeString();
            $today = now()->toDateString();
            $payer = DB::table('people')->insertGetId(['public_id' => 'PersonOldShape00000001', 'display_name' => 'Sample Payer', 'legal_name' => 'Sample Payer', 'created_at' => $now, 'updated_at' => $now]);
            $plan = DB::table('plans')->insertGetId(['public_id' => 'PlanOldShape0000000001', 'name' => 'Sample Family', 'price_amount' => 1000, 'price_currency' => 'USD', 'term' => 'monthly', 'people_covered' => 4, 'grace_period_seconds' => 0, 'needs_approval' => false, 'public_can_buy' => true, 'grace_applies_from' => $today, 'created_at' => $now, 'updated_at' => $now]);
            $membership = DB::table('memberships')->insertGetId(['public_id' => 'MembershipOldShape0001', 'person_id' => $payer, 'plan_id' => $plan, 'payer_person_id' => $payer, 'billed_by' => 'here', 'biller_since' => $today, 'created_at' => $now, 'updated_at' => $now]);
            $invitation = static fn (string $publicId, string $first, string $last, string $email): int => DB::table('membership_invitations')->insertGetId([
                'public_id' => $publicId, 'membership_id' => $membership, 'first_name' => $first, 'last_name' => $last, 'email' => $email, 'age_band' => 18,
                'invited_by_person_id' => $payer, 'expires_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $both = $invitation('InvitationOldShape0001', ' Robin ', 'Example  ', 'robin@example.org');
            $firstOnly = $invitation('InvitationOldShape0002', 'Sam ', ' ', 'sam@example.org');
            foreach ([['kept-add', 'addMembershipPerson'], ['kept-other', 'readEvent']] as [$keyText, $operation]) {
                DB::table('idempotency_keys')->insert(['caller' => 'person:PersonOldShape00000001', 'operation_id' => $operation, 'key' => $keyText, 'request_fingerprint' => str_repeat('d', 64), 'status' => 200, 'body' => '{}', 'created_at' => $now]);
            }

            return ['both' => $both, 'firstOnly' => $firstOnly];
        });
    }

    /**
     * Every migration file of the application, in the order they apply.
     *
     * @return list<string>
     */
    private function migrationFiles(): array
    {
        $files = glob(database_path('migrations/*.php')) ?: [];
        sort($files);

        return $files;
    }

    /**
     * Run some migrations on the default connection, as the mh db commands run them.
     *
     * @param  list<string>  $files  The migrations, by their full paths.
     */
    private function migrate(array $files): void
    {
        $console = $this->app->make(Kernel::class);
        $exitCode = $this->app->make(MigrationWindow::class)->during(static fn (): int => $console->call('migrate', ['--path' => $files, '--realpath' => true, '--force' => true]));
        $this->assertSame(0, $exitCode, $console->output());
    }

    /**
     * A connection to the database server itself, holding a lock on a scratch database's name for as long
     * as it is open, so no other run takes the name.
     *
     * @param  string  $name  The scratch database's name.
     */
    private function lockedServerConnection(string $name): \PDO
    {
        $connection = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname=postgres',
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $connection->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$name]);

        return $connection;
    }
}
