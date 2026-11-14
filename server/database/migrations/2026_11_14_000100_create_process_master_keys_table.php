<?php

/*
 * What replacing the master key needs (docs/design.md SEC-64, R214): which master key each running
 * worker and scheduler process encrypts under. The one-off that encrypts the stored secrets again runs
 * in the server's own container and can prove only that container's key; a worker or a scheduler that
 * was not made again from the changed environment goes on writing under the old key, and what it writes
 * after the last walk is lost once the old key leaves. Each such process says here which master key it
 * holds as it runs, and the one-off refuses to say a key can leave while one heard from lately is on
 * another.
 *
 * process_master_keys is a working table: one row for a process, named by its machine's name (in a
 * container, the container's) and its kind, with the version of its master key and when it was last heard
 * from. A worker removes its own row when it stops, and every process that writes its row removes the
 * rows of those not heard from in the time the queue gives a claimed job, so the table holds the
 * processes running.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table.
     */
    public function up(): void
    {
        Schema::create('process_master_keys', function (Blueprint $table): void {
            $table->text('process')->primary();
            $table->text('kind');
            $table->integer('master_version');
            $table->timestampTz('seen_at', 6);
        });
    }
};
