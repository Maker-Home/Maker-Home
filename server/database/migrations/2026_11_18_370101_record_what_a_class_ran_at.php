<?php

/*
 * A class keeps a record of what it ran at (docs/design.md EVT-1, P6, P7). A class follows its course until
 * it is over or canceled. Then its course's name, description, categories, who can attend with the age
 * lines, whether the waiver is asked, its prices, its materials fee, the duration of a meeting and its seats
 * are written once onto the class, with the moment, and never change, so that a report on a past class
 * shows it as it ran. They go in the columns a general event states its own in, and in its rows of
 * categories and age lines; the one column added is the moment, `recorded_at`. The constraints then let a
 * class hold those columns only together with that moment, and let a general event hold no moment.
 *
 * The classes already over or canceled are recorded here from their course as it stands now, since
 * nothing earlier is known, with this moment as when they were recorded. Each row is written through its
 * own audit path, as the system's doing. A fresh install has no class when this runs, and changes nothing
 * but the schema.
 */

declare(strict_types=1);

use App\Contracts\ActorContext;
use App\Contracts\Events\CourseRepository;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Services\Events\ClassRecords;
use App\Support\Audit\Actor;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Psr\Log\LoggerInterface;

return new class extends Migration
{
    /** What the trail names as the cause. */
    private const string CAUSE = 'migration:recordWhatAClassRanAt';

    /** The eight columns of prices, materials fee, length and seats. */
    private const array COLUMNS = ['seat_limit', 'member_price_amount', 'member_price_currency', 'nonmember_price_amount', 'nonmember_price_currency', 'materials_fee_amount', 'materials_fee_currency', 'length_seconds'];

    /**
     * Add the moment, hold the new shape with the constraints, and record the classes already over.
     */
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table): void {
            $table->timestampTz('recorded_at', 6)->nullable();
        });
        $own = '(course_id IS NULL OR recorded_at IS NOT NULL)';
        DB::statement('ALTER TABLE events DROP CONSTRAINT events_rules_of_a_general_event_alone');
        DB::statement("ALTER TABLE events ADD CONSTRAINT events_rules_of_a_general_event_alone CHECK ((course_id IS NOT NULL OR recorded_at IS NULL) AND {$own} = (title IS NOT NULL) AND {$own} = (description IS NOT NULL) AND {$own} = (audience IS NOT NULL) AND {$own} = (waiver_asked IS NOT NULL))");
        $empty = implode(' AND ', array_map(static fn (string $column): string => "{$column} IS NULL", self::COLUMNS));
        DB::statement('ALTER TABLE events DROP CONSTRAINT events_prices_and_seats_of_a_general_event_alone');
        DB::statement("ALTER TABLE events ADD CONSTRAINT events_prices_and_seats_of_a_general_event_alone CHECK ({$own} OR ({$empty}))");

        // A fresh install has no class to record, and the reader of classes over reads the event's later shape.
        if (! DB::table('events')->whereNotNull('course_id')->exists()) {
            return;
        }
        $recorded = 0;
        $system = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::CAUSE);
        app(ActorContext::class)->actingAs($system, static function () use (&$recorded): void {
            $records = app(ClassRecords::class);
            $courses = app(CourseRepository::class);
            do {
                $batch = $records->recordSomeOver($courses);
                $recorded += $batch;
            } while ($batch > 0);
        });
        app(LoggerInterface::class)->info('Classes already over now keep what they ran at', ['classes' => $recorded]);
    }
};
