<?php

/*
 * The notifications part's records (docs/design.md NTF-1, MSG-6, MSG-8, SLK-2, SLK-5, R42): every message
 * the system sent or tried to, an admin's wording of a notification over its declared default, the
 * shared places a notification is posted to, the do-not-send list, and people's accounts at chat
 * transports. Each is a record, audited, with a public id; no column has a default and no foreign key
 * acts by itself (R51).
 *
 * A message keeps the plain parameters its wording was filled with and never its body, which can carry
 * a link's secret or a code. Its `dedupe_key` is unique, so a hook delivered twice records one message
 * for each recipient and channel. The catalogue itself is declared in code, so no table holds it.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the tables and the checks that hold their rules.
     */
    public function up(): void
    {
        Schema::create('messages', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('person_id')->nullable()->constrained('people');
            $table->text('notification_key')->nullable();
            $table->text('channel');
            $table->text('address')->nullable();
            $table->text('place')->nullable();
            $table->foreignId('provider_id')->nullable()->constrained('providers');
            $table->text('provider_message_ref')->nullable();
            $table->text('state');
            $table->timestampTz('state_changed_at', 6);
            $table->timestampTz('sent_at', 6)->nullable();
            $table->text('parameters');
            $table->text('dedupe_key')->unique();
            $table->timestampsTz(6);

            $table->index(['person_id', 'id']);
            $table->index('provider_id');
            $table->index('provider_message_ref');
        });
        DB::statement("ALTER TABLE messages ADD CONSTRAINT messages_channel_known CHECK (channel IN ('email', 'chatDirectMessage', 'chatChannel'))");
        DB::statement("ALTER TABLE messages ADD CONSTRAINT messages_state_known CHECK (state IN ('waiting', 'sent', 'delivered', 'bounced', 'complained', 'failed'))");
        DB::statement('ALTER TABLE messages ADD CONSTRAINT messages_one_destination CHECK ((address IS NULL) <> (place IS NULL))');
        DB::statement("ALTER TABLE messages ADD CONSTRAINT messages_place_is_shared CHECK ((place IS NULL) = (channel <> 'chatChannel'))");
        DB::statement('ALTER TABLE messages ADD CONSTRAINT messages_person_or_place CHECK ((person_id IS NULL) = (place IS NOT NULL))');

        Schema::create('notification_wordings', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->text('notification_key');
            $table->text('channel');
            $table->text('subject')->nullable();
            $table->text('body');
            $table->timestampsTz(6);

            $table->unique(['notification_key', 'channel']);
        });
        DB::statement("ALTER TABLE notification_wordings ADD CONSTRAINT notification_wordings_channel_known CHECK (channel IN ('email', 'chatDirectMessage', 'chatChannel'))");
        DB::statement("ALTER TABLE notification_wordings ADD CONSTRAINT notification_wordings_has_body CHECK (body <> '')");

        Schema::create('notification_shared_places', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->text('notification_key');
            $table->foreignId('provider_id')->constrained('providers');
            $table->text('place');
            $table->timestampsTz(6);

            $table->unique(['notification_key', 'provider_id', 'place']);
            $table->index('provider_id');
        });

        Schema::create('do_not_send_addresses', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->text('address');
            $table->text('reason');
            $table->foreignId('message_id')->nullable()->constrained('messages');
            $table->timestampsTz(6);

            $table->index('message_id');
        });
        DB::statement('CREATE UNIQUE INDEX do_not_send_addresses_address_unique ON do_not_send_addresses (lower(address))');
        DB::statement("ALTER TABLE do_not_send_addresses ADD CONSTRAINT do_not_send_addresses_reason_known CHECK (reason IN ('bounced', 'complained'))");

        Schema::create('chat_accounts', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('person_id')->constrained('people');
            $table->foreignId('provider_id')->constrained('providers');
            $table->text('account');
            $table->text('tied_by');
            $table->timestampsTz(6);

            $table->unique(['person_id', 'provider_id']);
            $table->index('provider_id');
        });
        DB::statement("ALTER TABLE chat_accounts ADD CONSTRAINT chat_accounts_tied_by_known CHECK (tied_by IN ('match', 'hand'))");
        DB::statement("ALTER TABLE chat_accounts ADD CONSTRAINT chat_accounts_has_account CHECK (account <> '')");
    }
};
