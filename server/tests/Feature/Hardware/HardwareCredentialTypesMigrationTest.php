<?php

declare(strict_types=1);

namespace Tests\Feature\Hardware;

use App\Contracts\ActorContext;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Catalogue\HardwareType;
use App\Services\Audit\MigrationWindow;
use App\Services\Hardware\HardwareService;
use App\Support\ActedBy;
use App\Support\Hardware\SetUpStarted;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;
use Tests\TestCase;

/**
 * The two migrations of what a reader reads (docs/design.md ACC-24): every piece on file before the column
 * reads the codes a camera reads, every type but the access card, and running it again changes nothing;
 * and the kept answers of adding hardware, whose answer gained `credentialTypes`, are forgotten, every
 * other operation's kept.
 */
final class HardwareCredentialTypesMigrationTest extends TestCase
{
    /** The migration that adds the column, by its file. */
    private const string COLUMN_MIGRATION = 'database/migrations/2026_11_19_655101_keep_the_types_of_credential_each_piece_of_hardware_reads.php';

    /** The migration that forgets the kept answers, by its file. */
    private const string ANSWERS_MIGRATION = 'database/migrations/2026_11_19_656101_forget_the_kept_answers_of_adding_hardware.php';

    public function test_every_piece_on_file_reads_the_codes_alone_and_running_again_changes_nothing(): void
    {
        $this->app->make(ActorContext::class)->actAs(FakeActorContext::person());
        DB::beginTransaction();
        try {
            $added = $this->app->make(HardwareService::class)->add('Reader on file', HardwareType::Reader, ActedBy::system(), null, AccessCredentialType::cases());
            $this->assertInstanceOf(SetUpStarted::class, $added);
            $id = $added->hardware->id;
            $migration = require base_path(self::COLUMN_MIGRATION);
            $window = $this->app->make(MigrationWindow::class);
            $window->during(static function () use ($migration): void {
                DB::statement('ALTER TABLE hardware DROP COLUMN credential_types');
                $migration->up();
            });
            $this->assertSame(['printedCode', 'badge', 'classPass'], $this->typesOf($id));

            $window->during(static function () use ($migration, $id): void {
                DB::table('hardware')->where('id', $id)->update(['credential_types' => json_encode(['accessCard'])]);
                $migration->up();
            });
            $this->assertSame(['accessCard'], $this->typesOf($id), 'A list on file is kept.');
        } finally {
            DB::rollBack();
        }
    }

    public function test_the_kept_answers_of_adding_hardware_are_removed_and_the_rest_kept(): void
    {
        $tag = bin2hex(random_bytes(6));
        $now = now()->toDateTimeString();
        DB::beginTransaction();
        try {
            $migration = require base_path(self::ANSWERS_MIGRATION);
            $this->app->make(MigrationWindow::class)->during(static function () use ($migration, $tag, $now): void {
                // The kept answers are written as the working store keeps them, inside the window the migrator opens.
                foreach (['addHardware', 'createArea', 'assignAccessCard'] as $operation) {
                    DB::table('idempotency_keys')->insert(['caller' => 'person:'.$tag, 'operation_id' => $operation, 'key' => "kept-{$operation}-{$tag}", 'request_fingerprint' => str_repeat('d', 64), 'status' => 201, 'body' => '{}', 'created_at' => $now]);
                }
                $migration->up();
            });

            $this->assertSame(['assignAccessCard', 'createArea'], DB::table('idempotency_keys')->where('caller', 'person:'.$tag)->orderBy('operation_id')->pluck('operation_id')->all());
        } finally {
            DB::rollBack();
        }
    }

    /**
     * The types a piece's row keeps, as stored.
     *
     * @param  int  $id  The piece's row key.
     * @return mixed The column read back from its JSON.
     */
    private function typesOf(int $id): mixed
    {
        return json_decode((string) DB::table('hardware')->where('id', $id)->value('credential_types'), true, 512, JSON_THROW_ON_ERROR);
    }
}
