<?php

declare(strict_types=1);

namespace Tests\Feature\Hardware;

use App\Models\Hardware\Hardware;
use App\Services\Audit\MigrationWindow;
use Illuminate\Support\Facades\DB;

/**
 * The migration that makes each who's-here screen a wall display (docs/design.md HW-14, HW-9): a piece of
 * the old type becomes a wall display showing who's here, with no words, and its key stays and still
 * reads the roster; a reader is not changed; and running it again changes nothing.
 */
final class WallDisplayMigrationTest extends HardwareTestCase
{
    /** The migration, by its file. */
    private const string MIGRATION = 'database/migrations/2026_11_19_697101_make_each_whos_here_screen_a_wall_display.php';

    public function test_a_whos_here_screen_becomes_a_wall_display_that_shows_who_is_here_and_a_reader_is_kept(): void
    {
        $admin = $this->manager();
        $added = $this->callOperation('POST', '/api/v1/hardware', ['name' => 'Screen '.$this->ids->next()->value, 'type' => 'wallDisplay'], $admin['headers'])->assertStatus(201);
        $screen = ['id' => (string) $added->json('hardware.id'), 'key' => (string) $this->handIn((string) $added->json('setUp.code'))->assertStatus(201)->json('key')];
        $reader = $this->reader($admin['headers']);
        $this->callOperationFromRead('PUT', '/api/v1/hardware/'.$reader['id'].'/screen', ['layout' => 'welcome', 'values' => ['heading' => 'Welcome']], $admin['headers'])->assertStatus(200);
        $migration = require base_path(self::MIGRATION);
        $window = $this->app->make(MigrationWindow::class);
        $window->during(static function () use ($screen): void {
            // The row as it was before the type was renamed.
            DB::table('hardware')->where('public_id', $screen['id'])->update(['type' => 'whosHereScreen', 'screen_layout' => null, 'screen_values' => null]);
        });
        $caller = 'person:'.bin2hex(random_bytes(6));
        $now = now()->toDateTimeString();
        $window->during(static function () use ($caller, $now): void {
            // The kept answers are written as the working store keeps them, inside the window the migrator opens.
            foreach (['addHardware', 'createArea'] as $operation) {
                DB::table('idempotency_keys')->insert(['caller' => $caller, 'operation_id' => $operation, 'key' => "kept-{$operation}", 'request_fingerprint' => str_repeat('d', 64), 'status' => 201, 'body' => '{}', 'created_at' => $now]);
            }
        });
        $readerBefore = $this->row($reader['id']);
        $keysBefore = DB::table('integration_keys')->whereNotNull('hardware_id')->orderBy('id')->get(['id', 'permissions', 'revoked_at'])->all();

        $window->during(static function () use ($migration): void {
            // The migrator runs a migration inside a transaction.
            DB::transaction(static fn (): mixed => $migration->up());
        });

        $this->assertSame(['wallDisplay', 'whosHere', '[]'], array_values($this->row($screen['id'])), 'The who\'s-here screen is a wall display that shows who\'s here.');
        $this->assertSame($readerBefore, $this->row($reader['id']), 'A reader is kept.');
        $this->assertSame(['createArea'], DB::table('idempotency_keys')->where('caller', $caller)->pluck('operation_id')->all(), 'The kept answers of adding hardware are forgotten, and no other.');
        $this->assertEquals($keysBefore, DB::table('integration_keys')->whereNotNull('hardware_id')->orderBy('id')->get(['id', 'permissions', 'revoked_at'])->all(), 'Every key stays as it was.');
        $this->current($screen['key'])->assertStatus(200)->assertJsonPath('permissionsHeld', ['access.presence.view']);
        $this->callOperation('GET', '/api/v1/presences', headers: $this->withKey($screen['key']))->assertStatus(200);
        $updated = $this->hardwareEntries($screen['id'], 'updated');

        $window->during(static function () use ($migration): void {
            // The migrator runs a migration inside a transaction.
            DB::transaction(static fn (): mixed => $migration->up());
        });

        $this->assertSame($updated, $this->hardwareEntries($screen['id'], 'updated'), 'Run again, it writes nothing.');
        $this->assertSame(0, (new Hardware)->newQuery()->where('type', 'whosHereScreen')->count());
    }

    /**
     * A piece's type and screen, as its row keeps them.
     *
     * @param  string  $publicId  The piece's id.
     * @return array{type: string, layout: ?string, values: ?string}
     */
    private function row(string $publicId): array
    {
        /** @var object{type: string, screen_layout: ?string, screen_values: ?string} $row */
        $row = DB::table('hardware')->where('public_id', $publicId)->first(['type', 'screen_layout', 'screen_values']);

        return ['type' => $row->type, 'layout' => $row->screen_layout, 'values' => $row->screen_values];
    }
}
