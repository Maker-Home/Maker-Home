<?php

/*
 * A session's three terms of time are kept in seconds, as every other duration is (EVT-3, EVT-7, EVT-44): when
 * registration closes, until when a cancel gives back everything, and until when a person changes the pricing
 * level of their own registration, each before the session starts. The columns of programs and sessions and the
 * three settings take names in seconds, so a value in hours is never read as seconds, and each value held is
 * multiplied by 3,600 as it is renamed, so every term in force stays as it was. The setting of a pricing level
 * change holds -1 for no change, which is renamed and not multiplied. Each range check moves to a year in seconds.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The columns, by table, old to new. */
    private const array COLUMNS = [
        'programs' => [
            'cancel_hours_before' => 'cancel_seconds_before',
            'registration_closes_hours_before' => 'registration_closes_seconds_before',
            'pricing_level_change_hours_before' => 'pricing_level_change_seconds_before',
        ],
        'sessions' => [
            'cancel_hours_before' => 'cancel_seconds_before',
            'registration_closes_hours_before' => 'registration_closes_seconds_before',
        ],
    ];

    /** The checks named for a column in hours, each with what it now checks. */
    private const array CHECKS = [
        'programs' => [
            'programs_cancel_hours_before_range' => ['programs_cancel_seconds_before_range', 'cancel_seconds_before BETWEEN 0 AND 31536000'],
            'programs_registration_closes_hours_before_range' => ['programs_registration_closes_seconds_before_range', 'registration_closes_seconds_before BETWEEN 0 AND 31536000'],
            'programs_pricing_level_change_hours_before_range' => ['programs_pricing_level_change_seconds_before_range', 'pricing_level_change_seconds_before IS NULL OR pricing_level_change_seconds_before BETWEEN 0 AND 31536000'],
            'programs_pricing_level_change_hours_only_where_allowed' => ['programs_pricing_level_change_seconds_only_where_allowed', 'pricing_level_change_allowed OR pricing_level_change_seconds_before IS NULL'],
        ],
        'sessions' => [
            'sessions_cancel_hours_before' => ['sessions_cancel_seconds_before_range', 'cancel_seconds_before BETWEEN 0 AND 31536000'],
            'sessions_registration_closes_hours_before_range' => ['sessions_registration_closes_seconds_before_range', 'registration_closes_seconds_before BETWEEN 0 AND 31536000'],
        ],
    ];

    /** The settings, old to new. */
    private const array SETTINGS = [
        'sessionCancelHoursBefore' => 'sessionCancelSecondsBefore',
        'sessionRegistrationClosesHoursBefore' => 'sessionRegistrationClosesSecondsBefore',
        'sessionPricingLevelChangeHoursBefore' => 'sessionPricingLevelChangeSecondsBefore',
    ];

    /**
     * Rename each column and setting, its value in seconds.
     */
    public function up(): void
    {
        foreach (self::CHECKS as $table => $checks) {
            foreach (array_keys($checks) as $old) {
                DB::statement("ALTER TABLE {$table} DROP CONSTRAINT IF EXISTS {$old}");
            }
        }
        foreach (self::COLUMNS as $table => $columns) {
            foreach ($columns as $old => $new) {
                DB::statement("ALTER TABLE {$table} RENAME COLUMN {$old} TO {$new}");
                DB::update("UPDATE {$table} SET {$new} = {$new} * 3600 WHERE {$new} IS NOT NULL");
            }
        }
        foreach (self::CHECKS as $table => $checks) {
            foreach ($checks as [$name, $check]) {
                DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$name} CHECK ({$check})");
            }
        }
        foreach (self::SETTINGS as $old => $new) {
            // An integer setting holds its number as JSON text; the -1 of no change matches no whole number and is kept.
            DB::update("UPDATE settings SET value = ((value)::bigint * 3600)::text WHERE name = ? AND value ~ '^[0-9]+$'", [$old]);
            DB::update('UPDATE settings SET name = ? WHERE name = ?', [$new, $old]);
        }
    }
};
