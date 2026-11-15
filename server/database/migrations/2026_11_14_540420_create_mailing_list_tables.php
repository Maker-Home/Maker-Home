<?php

/*
 * The mailing lists part's records (docs/design.md MSG-3, MSG-5, MSG-11, MIG-25, SEC-14).
 *
 * A list (`mailing_lists`) is its name, what it is for and its kind: a computed list names a set of people,
 * with the plan or role the set names, and is worked out when it is used; a subscribed list is joined and
 * left, and says whether the public may ask to join it. It says which system is in charge of it, this one
 * or the import source, and when it was retired. An address messages go to (`message_addresses`) is one row
 * whatever person it belongs to, kept in lower case: it is what a link to manage subscriptions is issued
 * for, and what subscriptions and unsubscribes are kept by. A request to join a list from an address
 * (`list_subscription_requests`) is what the link that confirms it is issued for, until it runs out or is
 * confirmed. A subscription (`list_subscriptions`) and an unsubscribe (`list_unsubscribes`) are each an act
 * of the address's owner, kept as written and never removed: whether an address is on a list is worked out
 * from the last of them, and an unsubscribe that names no list is from every list.
 *
 * Like every record table, none has a default but its key and public id, and their references act on
 * nothing (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the five tables.
     */
    public function up(): void
    {
        Schema::create('mailing_lists', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->text('name');
            $table->text('description');
            $table->text('kind');
            $table->text('people_set')->nullable();
            $table->text('people_set_record')->nullable();
            $table->boolean('open_to_public');
            $table->text('in_charge');
            $table->timestampTz('retired_at', 6)->nullable();
            $table->timestampsTz(6);
        });
        DB::statement("ALTER TABLE mailing_lists ADD CONSTRAINT mailing_lists_kind_known CHECK (kind IN ('computed', 'subscribed'))");
        DB::statement("ALTER TABLE mailing_lists ADD CONSTRAINT mailing_lists_in_charge_known CHECK (in_charge IN ('system', 'source'))");
        DB::statement("ALTER TABLE mailing_lists ADD CONSTRAINT mailing_lists_set_of_its_kind CHECK ((kind = 'computed') = (people_set IS NOT NULL))");
        DB::statement('ALTER TABLE mailing_lists ADD CONSTRAINT mailing_lists_record_has_a_set CHECK (people_set_record IS NULL OR people_set IS NOT NULL)');
        DB::statement("ALTER TABLE mailing_lists ADD CONSTRAINT mailing_lists_public_is_subscribed CHECK (NOT open_to_public OR kind = 'subscribed')");

        Schema::create('message_addresses', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->text('address')->unique();
            $table->timestampsTz(6);
        });
        DB::statement('ALTER TABLE message_addresses ADD CONSTRAINT message_addresses_lower_case CHECK (address = lower(address))');

        Schema::create('list_subscription_requests', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('mailing_list_id')->constrained('mailing_lists');
            $table->foreignId('message_address_id')->constrained('message_addresses');
            $table->timestampTz('expires_at', 6);
            $table->timestampTz('confirmed_at', 6)->nullable();
            $table->timestampsTz(6);

            $table->index(['message_address_id', 'mailing_list_id']);
        });

        Schema::create('list_subscriptions', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('mailing_list_id')->constrained('mailing_lists');
            $table->foreignId('message_address_id')->constrained('message_addresses');
            $table->text('way');
            $table->foreignId('list_subscription_request_id')->nullable()->unique()->constrained('list_subscription_requests');
            $table->timestampsTz(6);

            $table->index(['message_address_id', 'mailing_list_id']);
            $table->index('mailing_list_id');
        });
        DB::statement("ALTER TABLE list_subscriptions ADD CONSTRAINT list_subscriptions_way_known CHECK (way IN ('confirmed', 'link', 'portal', 'import'))");
        DB::statement("ALTER TABLE list_subscriptions ADD CONSTRAINT list_subscriptions_confirmed_by_request CHECK ((way = 'confirmed') = (list_subscription_request_id IS NOT NULL))");

        Schema::create('list_unsubscribes', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('message_address_id')->constrained('message_addresses');
            $table->foreignId('mailing_list_id')->nullable()->constrained('mailing_lists');
            $table->text('way');
            $table->timestampsTz(6);

            $table->index(['message_address_id', 'mailing_list_id']);
        });
        DB::statement("ALTER TABLE list_unsubscribes ADD CONSTRAINT list_unsubscribes_way_known CHECK (way IN ('oneClick', 'link', 'portal', 'import'))");
    }
};
