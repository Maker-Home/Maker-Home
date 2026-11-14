<?php

/*
 * A link of the sign-in pages keeps three more facts (docs/design.md SEC-20, SEC-59, MEM-21, R94, R95,
 * R96), and a change of a sign-in address one:
 *
 * - `sign_in_links.security_change`: the change on the security page a link of the kind `securityProof`
 *   allows (`password`, `signInAddress` or `secondFactor`); null for every other kind.
 * - `sign_in_links.sign_in_address_change_id`: the change of a sign-in address a link of the kind
 *   `undoSignInAddress` undoes; null for every other kind.
 * - `sign_in_links.used_by_browser` and `sign_in_links.started_sign_in_session_id`: the SHA-256 of the
 *   pages' browser session id the press that used a link came with (never the id), and the sign-in
 *   session that press started, so a second press of one link from that browser moments later is
 *   answered as the first was and does nothing again. Both are null until a link is used, and for a
 *   link used up without a press.
 * - `sign_in_address_changes.undoes_sign_in_address_change_id`: the change an undo put back; null for
 *   every change that is not an undo.
 *
 * Every column is added open, with no default, since no column of a record table has one (R51); the
 * rows on file have none of these facts.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the columns.
     */
    public function up(): void
    {
        Schema::table('sign_in_links', function (Blueprint $table): void {
            $table->text('security_change')->nullable();
            $table->foreignId('sign_in_address_change_id')->nullable()->constrained('sign_in_address_changes');
            $table->text('used_by_browser')->nullable();
            $table->foreignId('started_sign_in_session_id')->nullable()->constrained('sign_in_sessions');
            $table->index(['used_by_browser', 'used_at']);
        });
        Schema::table('sign_in_address_changes', function (Blueprint $table): void {
            $table->foreignId('undoes_sign_in_address_change_id')->nullable()->constrained('sign_in_address_changes');
        });
    }
};
