<?php

declare(strict_types=1);

namespace App\Models\Programs;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\InstructedProgramRecord;
use App\Contracts\Referable;
use App\Enums\AuditClass;
use App\Enums\Programs\RosterScope;
use App\Enums\Sessions\ProgramAudience;
use App\Enums\Sessions\ProgramType;
use App\Enums\Sessions\SessionRegistration;
use App\Models\Certifications\Certification;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\WritesMoments;
use App\Models\Sessions\PricingLevel;
use App\Services\Programs\ProgramInstructors;
use App\Services\Programs\Programs;
use App\Support\Audit\AuditReference;
use App\Support\PublicId;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A program: what the calendar offers, of one of two types, a class or an event, and what every session of it
 * shares (EVT-1, EVT-5).
 *
 * Its type is set when it is made and never changes; the instructors, the certifications and the reviews of a
 * program are a class's alone. Every session of it reads its rules, prices, length and seats from here at each
 * moment, so a change holds for them all from that moment; its categories are {@see ProgramCategory} rows, who
 * can come its audience with {@see ProgramAgeLine} rows, what a session costs its {@see PricingLevel} rows
 * (EVT-43), and the places its registrations open {@see ProgramAccessArea} and {@see ProgramAccessTool} rows,
 * which a session copies when it is made (EVT-34). It is retired, never deleted. A program's name is data,
 * never code. Made and changed only through {@see Programs}, and the certification its teachers hold named
 * only by {@see ProgramInstructors}.
 *
 * @property int $id
 * @property string $public_id
 * @property ProgramType $type Whether it is a class or an event.
 * @property string $name
 * @property string $description Markdown, as a document's text is written (CNT-7), every line ended by a line feed.
 * @property ?int $length_seconds The length of a new session of it, in seconds, which a class sent with no end takes; null for none.
 * @property ?int $seats The seats of every session of it; null for no limit.
 * @property ?int $pricing_level_change_seconds_before Until how many seconds before a session starts a person changes the pricing level of their own registration; null for the setting sessionPricingLevelChangeSecondsBefore where it allows a change (EVT-44).
 * @property bool $pricing_level_change_allowed Whether a person changes the pricing level of their own registration to a session of it (EVT-44).
 * @property ?int $cancel_seconds_before The seconds before a session starts until which a cancel gives back everything, which a new session of it starts with; null for the setting (EVT-7).
 * @property ?int $cancellation_fee_percent The cancellation fee after that, in whole percent of what was paid, which a new session of it starts with; null for the setting.
 * @property ?int $registration_closes_seconds_before The seconds before a session starts at which registration closes, which a new session of it starts with; null for the setting.
 * @property ?bool $keeps_materials_fee Whether a person's cancel after the full-refund deadline keeps the materials fee (EVT-7); null where it follows the setting sessionKeepsMaterialsFee.
 * @property SessionRegistration $registration How a person comes to every session of it: registering here, or just coming, free (EVT-28).
 * @property bool $agreements_asked Whether its sessions ask the agreements required for classes and events and those of the place they are held in; true for a class (EVT-1).
 * @property ?bool $reviews_asked Whether its classes ask their attendees for a review once attendance is handed in (EVT-47); null where it follows the setting reviewsAsked.
 * @property ProgramAudience $audience Who every session of it is for.
 * @property ?CarbonImmutable $retired_at When it was retired; null while it is offered.
 * @property int $access_starts_before_seconds How long before a session starts its registrations open its places, as a usual arrangement (EVT-34).
 * @property int $access_ends_after_seconds How long after it ends they stop, as a usual arrangement.
 * @property bool $instructor_first_at_outside_doors Whether an outside door waits for an instructor of the class, as a usual arrangement (EVT-34).
 * @property ?int $instructor_certification_id The certification its teachers hold, made with its first instructor; null until then (CERT-11).
 * @property ?string $roster_type The key of the roster type its classes' instructors use, kept as stored whether or not a part declares it; null only on a program read while the migration that adds it is pending.
 * @property ?RosterScope $roster_scope Whom its instructors see; null only on a program read while the migration that adds it is pending.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('programs')]
#[Fillable(['type', 'name', 'description', 'length_seconds', 'seats', 'audience', 'retired_at', 'access_starts_before_seconds', 'access_ends_after_seconds', 'instructor_first_at_outside_doors', 'instructor_certification_id', 'roster_type', 'roster_scope', 'pricing_level_change_seconds_before', 'pricing_level_change_allowed', 'keeps_materials_fee', 'registration', 'agreements_asked', 'reviews_asked', 'cancel_seconds_before', 'cancellation_fee_percent', 'registration_closes_seconds_before'])]
final class Program extends Model implements AuditedRecord, InstructedProgramRecord, Referable
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'type' => AuditClass::Ordinary,
            'name' => AuditClass::Ordinary,
            'description' => AuditClass::Ordinary,
            'length_seconds' => AuditClass::Ordinary,
            'seats' => AuditClass::Ordinary,
            'audience' => AuditClass::Ordinary,
            'retired_at' => AuditClass::Ordinary,
            'access_starts_before_seconds' => AuditClass::Ordinary,
            'access_ends_after_seconds' => AuditClass::Ordinary,
            'instructor_first_at_outside_doors' => AuditClass::Ordinary,
            'instructor_certification_id' => AuditClass::Ordinary,
            'roster_type' => AuditClass::Ordinary,
            'roster_scope' => AuditClass::Ordinary,
            'pricing_level_change_seconds_before' => AuditClass::Ordinary,
            'pricing_level_change_allowed' => AuditClass::Ordinary,
            'keeps_materials_fee' => AuditClass::Ordinary,
            'registration' => AuditClass::Ordinary,
            'agreements_asked' => AuditClass::Ordinary,
            'reviews_asked' => AuditClass::Ordinary,
            'cancel_seconds_before' => AuditClass::Ordinary,
            'cancellation_fee_percent' => AuditClass::Ordinary,
            'registration_closes_seconds_before' => AuditClass::Ordinary,
        ];
    }

    /**
     * What each reference column refers to.
     *
     * @return array<string, AuditReference>
     */
    #[\Override]
    public static function auditReferences(): array
    {
        return ['instructor_certification_id' => AuditReference::toRecord(Certification::class)];
    }

    /**
     * The name names the program in every entry of a change.
     *
     * @return list<string>
     */
    #[\Override]
    public static function auditNamingFields(): array
    {
        return ['name'];
    }

    /**
     * The program itself, whose list of instructors schedules its classes (EVT-11).
     */
    #[\Override]
    public function instructedProgramKey(): int
    {
        return $this->id;
    }

    /**
     * Whom its instructors see, as stored: `registered` for a program read while the migration that adds
     * it is pending.
     */
    public function rosterScope(): RosterScope
    {
        return $this->roster_scope ?? RosterScope::Registered;
    }

    /**
     * Whether it is a class, which alone has instructors, a pay arrangement, certifications and reviews.
     */
    public function isClass(): bool
    {
        return $this->type === ProgramType::ClassProgram;
    }

    /**
     * How long a session of it runs, in seconds, or null where it is not set.
     */
    public function lengthSeconds(): ?int
    {
        return $this->length_seconds;
    }

    /**
     * The columns' PHP types.
     *
     * @return array<string, string>
     */
    #[\Override]
    protected function casts(): array
    {
        return [
            'length_seconds' => 'integer',
            'seats' => 'integer',
            'pricing_level_change_seconds_before' => 'integer',
            'pricing_level_change_allowed' => 'boolean',
            'cancel_seconds_before' => 'integer',
            'cancellation_fee_percent' => 'integer',
            'registration_closes_seconds_before' => 'integer',
            'keeps_materials_fee' => 'boolean',
            'agreements_asked' => 'boolean',
            'reviews_asked' => 'boolean',
            'type' => ProgramType::class,
            'audience' => ProgramAudience::class,
            'roster_scope' => RosterScope::class,
            'registration' => SessionRegistration::class,
            'retired_at' => 'immutable_datetime',
            'access_starts_before_seconds' => 'integer',
            'access_ends_after_seconds' => 'integer',
            'instructor_first_at_outside_doors' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * The record's public id, as a reference names it.
     */
    #[\Override]
    public function referenceId(): PublicId
    {
        return $this->publicId();
    }

    /**
     * The name a reference gives it.
     */
    #[\Override]
    public function referenceName(): string
    {
        return $this->name;
    }
}
