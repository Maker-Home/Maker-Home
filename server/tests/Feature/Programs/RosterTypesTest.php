<?php

declare(strict_types=1);

namespace Tests\Feature\Programs;

use App\Enums\Catalogue\Permission;
use App\Models\Programs\Program;
use App\Services\Audit\MigrationWindow;
use App\Services\Programs\RosterTypeColumn;
use App\Support\Sessions\RosterType;
use App\Support\Sessions\RosterTypes;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;

/**
 * A program's roster type (docs/design.md EVT-1, D38, D41): the types the parts declare are listed in the
 * order declared to a caller who may read every program; a program is made and changed with any declared
 * key, and answered with it; a key no part declares is refused with its words; a key kept that is no
 * longer declared stays as stored and is answered so; and while the migration that adds the column is
 * pending, a program is made and changed as before and reads as the standard roster.
 */
final class RosterTypesTest extends ProgramsTestCase
{
    public function test_the_declared_types_are_listed_in_the_order_declared_to_a_caller_who_may_read_every_program(): void
    {
        [, $as] = $this->signedIn([Permission::EventsProgramView]);
        [, $member] = $this->signedIn();
        $declared = array_map(static fn (RosterType $type): array => ['key' => $type->key, 'name' => $type->name], $this->app->make(RosterTypes::class)->all());

        $listed = $this->callOperation('GET', '/api/v1/rosterTypes', headers: $as)->assertStatus(200);

        $this->assertRespondsAsDeclared($listed);
        $this->assertSame(['items' => $declared], ApiTestCase::withoutTags($listed->json()));
        $this->assertContains(['key' => 'standard', 'name' => 'Standard roster'], ApiTestCase::withoutTags($declared));
        $this->assertContains(['key' => 'onboarding', 'name' => 'Onboarding'], ApiTestCase::withoutTags($declared));
        $this->callOperation('GET', '/api/v1/rosterTypes', headers: $member)->assertStatus(403)
            ->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', Permission::EventsProgramView->value);
    }

    public function test_each_declared_key_is_saved_and_answered_and_left_out_a_program_takes_the_standard_roster(): void
    {
        [, $as] = $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete, Permission::EventsProgramView]);

        $plain = $this->callOperationFromRead('POST', '/api/v1/programs', ['type' => 'class', 'name' => 'Plain program'], $this->making($as))->assertStatus(201);
        $plain->assertJsonPath('rosterType', 'standard')->assertJsonPath('rosterTypeDeclared', true);
        $made = $this->callOperationFromRead('POST', '/api/v1/programs', ['type' => 'class', 'name' => 'Tour', 'rosterType' => 'onboarding'], $this->making($as))->assertStatus(201);
        $made->assertJsonPath('rosterType', 'onboarding')->assertJsonPath('rosterTypeDeclared', true);
        $id = (string) $made->json('id');
        $this->assertSame('onboarding', $this->stored(Program::class)->where('public_id', $id)->sole()->roster_type);

        $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$id, ['rosterType' => 'standard'], $as)->assertStatus(200)->assertJsonPath('rosterType', 'standard');

        $this->assertSame('standard', $this->stored(Program::class)->where('public_id', $id)->sole()->roster_type);
        $this->callOperation('GET', '/api/v1/programs/'.$id, headers: $as)->assertStatus(200)->assertJsonPath('rosterType', 'standard');
        $this->assertSame(1, DB::table('audit_entries')->where('record_type', 'program')->where('record_public_id', $id)->where('operation_id', 'changeProgram')->count(), 'The change is audited as any field is.');
    }

    public function test_a_key_no_part_declares_is_refused_with_its_words_and_nothing_is_changed(): void
    {
        [, $as] = $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete]);
        $program = $this->programs->forMembers();
        $before = DB::table('programs')->count();

        $this->callOperationFromRead('POST', '/api/v1/programs', ['type' => 'class', 'name' => 'Refused', 'rosterType' => 'nothingDeclared'], $this->making($as))->assertStatus(422)
            ->assertJsonPath('error.code', 'unknownReference')->assertJsonPath('error.fields.rosterType', 'It is not a roster type of this system.');
        $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$program->public_id, ['rosterType' => 'nothingDeclared'], $as)->assertStatus(422)
            ->assertJsonPath('error.code', 'unknownReference')->assertJsonPath('error.fields.rosterType', 'It is not a roster type of this system.');
        $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$program->public_id, ['rosterType' => 'not a key'], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['rosterType']]]);

        $this->assertSame($before, DB::table('programs')->count());
        $this->assertSame('standard', $this->stored(Program::class)->whereKey($program->id)->sole()->roster_type);
    }

    public function test_a_key_kept_that_is_no_longer_declared_stays_as_stored_and_is_answered_so(): void
    {
        [, $as] = $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete, Permission::EventsProgramView]);
        $program = $this->programs->forMembers();
        $this->app->make(MigrationWindow::class)->during(static function () use ($program): void {
            DB::table('programs')->where('id', $program->id)->update(['roster_type' => 'goneAway']);
        });

        $this->callOperation('GET', '/api/v1/programs/'.$program->public_id, headers: $as)->assertStatus(200)
            ->assertJsonPath('rosterType', 'goneAway')->assertJsonPath('rosterTypeDeclared', false);
        $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$program->public_id, ['name' => 'Renamed'], $as)->assertStatus(200)
            ->assertJsonPath('rosterType', 'goneAway')->assertJsonPath('rosterTypeDeclared', false);

        $this->assertSame('goneAway', $this->stored(Program::class)->whereKey($program->id)->sole()->roster_type);
    }

    public function test_while_the_migration_is_pending_a_program_is_made_and_changed_and_reads_as_the_standard_roster(): void
    {
        [, $as] = $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete, Permission::EventsProgramView]);
        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('ALTER TABLE programs DROP COLUMN roster_type');
            });
            $this->swap(RosterTypeColumn::class, new RosterTypeColumn($this->app->make(ConnectionResolverInterface::class)));

            $made = $this->callOperationFromRead('POST', '/api/v1/programs', ['type' => 'class', 'name' => 'Made while pending', 'rosterType' => 'onboarding'], $this->making($as))->assertStatus(201);
            $made->assertJsonPath('rosterType', 'standard')->assertJsonPath('rosterTypeDeclared', true);
            $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$made->json('id'), ['name' => 'Changed while pending', 'rosterType' => 'onboarding'], $as)->assertStatus(200)
                ->assertJsonPath('name', 'Changed while pending')->assertJsonPath('rosterType', 'standard');
        } finally {
            DB::rollBack();
        }
    }

    public function test_the_guard_keeps_a_yes_and_asks_again_after_a_no(): void
    {
        $kept = new RosterTypeColumn($this->app->make(ConnectionResolverInterface::class));
        $this->assertTrue($kept->isThere());
        DB::beginTransaction();
        try {
            $window = $this->app->make(MigrationWindow::class);
            $window->during(static function (): void {
                DB::statement('ALTER TABLE programs DROP COLUMN roster_type');
            });
            $asked = new RosterTypeColumn($this->app->make(ConnectionResolverInterface::class));

            $this->assertTrue($kept->isThere(), 'A yes is kept, since a migration is never taken back.');
            $this->assertFalse($asked->isThere());
            $window->during(static function (): void {
                DB::statement("ALTER TABLE programs ADD COLUMN roster_type text NOT NULL DEFAULT 'standard'");
            });
            $this->assertTrue($asked->isThere(), 'A no is asked again.');
        } finally {
            DB::rollBack();
        }
    }
}
