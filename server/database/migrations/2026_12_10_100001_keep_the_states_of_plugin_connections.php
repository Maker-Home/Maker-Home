<?php

/*
 * The states of one use a plugin's connection by OAuth is started with (docs/design.md INT-17), working
 * state: the hash of each state, the plugin, who started it, the address the company sends them back to,
 * and when it runs out, ten minutes on. A state is taken back once, when it comes back.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table of states.
     */
    public function up(): void
    {
        Schema::create('plugin_connection_states', function (Blueprint $table): void {
            $table->text('state_hash')->primary();
            $table->foreignId('plugin_id')->constrained('plugins');
            $table->text('caller');
            $table->text('return_address');
            $table->timestampTz('expires_at', 6);
            $table->timestampTz('created_at', 6);

            $table->index('expires_at');
        });
    }
};
