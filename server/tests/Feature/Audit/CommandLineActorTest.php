<?php

declare(strict_types=1);

namespace Tests\Feature\Audit;

use App\Contracts\ActorContext;
use App\Contracts\OperatorFacts;
use App\Models\People\Person;
use Database\Fixtures\PersonFixture;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Tests\Support\Audit\AuditTestTables;
use Tests\Support\Audit\HeedlessRecordOneOff;
use Tests\Support\Audit\SampleRecordOneOff;
use Tests\Support\FakeActorContext;
use Tests\Support\FixedOperatorFacts;
use Tests\TestCase;

/**
 * A one-off script's write is recorded as the command line's, for the person named, with the host and
 * the account it was run from, and a dry run writes nothing (docs/design.md OPS-31, AUD-1); the person
 * named is one on file.
 */
final class CommandLineActorTest extends TestCase
{
    /** The person the scripts' writes are made for, made by the people part. */
    private string $person;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        AuditTestTables::ensure();
        $this->app->instance(OperatorFacts::class, new FixedOperatorFacts('server-host', 'operator'));
        $this->app->make(Kernel::class)->registerCommand($this->app->make(SampleRecordOneOff::class));
        $this->app->make(Kernel::class)->registerCommand($this->app->make(HeedlessRecordOneOff::class));
        $this->person = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): Person => $this->app->make(PersonFixture::class)->person())->public_id;
    }

    public function test_a_person_id_that_names_nobody_on_file_is_refused_before_the_run(): void
    {
        $name = 'for-nobody-'.bin2hex(random_bytes(4));

        [$exit, $printed] = $this->runCommand('mh:oneoff:sample-record', ['name' => $name, '--dry-run' => 'no', '--for' => 'P3rsonFor000000000002b']);

        $this->assertSame(1, $exit, $printed);
        $this->assertStringContainsString('--for: no person on file has the id P3rsonFor000000000002b', $printed);
        $this->assertSame(0, DB::table('audit_test_things')->where('name', $name)->count());
    }

    public function test_a_write_run_is_recorded_as_the_command_line_for_the_person_on_the_host_as_the_account(): void
    {
        $name = 'from-a-script-'.bin2hex(random_bytes(4));

        [$exit, $printed] = $this->runCommand('mh:oneoff:sample-record', ['name' => $name, '--dry-run' => 'no', '--for' => $this->person]);

        $this->assertSame(0, $exit, $printed);
        $entry = DB::table('audit_entries')->join('audit_test_things', 'audit_test_things.public_id', '=', 'audit_entries.record_public_id')
            ->where('audit_test_things.name', $name)->first(['audit_entries.*']);
        $this->assertIsObject($entry);
        $this->assertSame(
            ['commandLine', 'commandLine', 'commandLine', $this->person, 'server-host', 'operator'],
            [$entry->actor_origin, $entry->actor_type, $entry->credential_type, $entry->for_person_id, $entry->host, $entry->system_account],
        );
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{22}$/', (string) $entry->request_id);
    }

    public function test_a_dry_run_acts_as_nobody_and_writes_nothing(): void
    {
        $name = 'dry-'.bin2hex(random_bytes(4));

        [$exit, $printed] = $this->runCommand('mh:oneoff:heedless-record', ['name' => $name, '--for' => $this->person]);

        $this->assertSame(0, $exit, $printed);
        $this->assertStringContainsString('Acting: nobody', $printed);
        $this->assertStringContainsString('Refused: ', $printed);
        $this->assertStringContainsString('somebody known to be acting', $printed);
        $this->assertSame(0, DB::table('audit_test_things')->where('name', $name)->count());
    }

    public function test_the_script_that_ignores_the_dry_run_acts_as_the_command_line_on_a_write_run(): void
    {
        $name = 'heedless-'.bin2hex(random_bytes(4));

        [$exit, $printed] = $this->runCommand('mh:oneoff:heedless-record', ['name' => $name, '--dry-run' => 'no', '--for' => $this->person]);

        $this->assertSame(0, $exit, $printed);
        $this->assertStringContainsString('Acting: commandLine', $printed);
        $this->assertStringContainsString('Saved.', $printed);
        $this->assertSame(1, DB::table('audit_test_things')->where('name', $name)->count());
    }
}
