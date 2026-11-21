<?php

/*
 * A plugin is on or off, and nothing else is its state (docs/design.md INT-15). Every record that holds one of
 * the two states that are gone is set to on: such a plugin was still serving the records it holds (refunds,
 * renewals of saved methods, transactions read and compared, stored files opened), so it stays on and goes on
 * serving them. Which plugin takes a new payment is the payment settings, which this does not touch.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Set to on every plugin record whose state is neither on nor off.
     */
    public function up(): void
    {
        DB::table('plugins')->whereNotIn('state', ['inUse', 'off'])->update(['state' => 'inUse']);
    }
};
