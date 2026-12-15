<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\MailingListCharge;
use App\ApiClient\MailingListPeopleSet;
use App\ApiClient\MailingListType;
use App\ApiClient\MailingListView;
use App\ApiClient\PeopleSetKey;
use App\ApiClient\PeopleSetRecordType;
use App\Enums\Tone;

/**
 * What the mailing list screens say of a list (docs/design.md MSG-3, MIG-25): its type, its status and
 * the people a computed list follows, in plain words. Every word is worked out from what the API
 * answered, and decides nothing.
 */
final readonly class MailingListWords
{
    /** What a list in the import's charge is said to be, as its status. */
    public const string IMPORTED = 'Managed by the import';

    /**
     * A list's type in words.
     *
     * @param  MailingListType|string  $type  Its type, as the API answered it.
     */
    public static function type(MailingListType|string $type): string
    {
        return match ($type) {
            MailingListType::Computed => 'Computed',
            MailingListType::Subscribed => 'Subscribed',
            default => Words::of($type),
        };
    }

    /**
     * A list's status: retired, in the import's charge, or in use.
     *
     * @param  MailingListView  $list  The list.
     */
    public static function status(MailingListView $list): string
    {
        return match (true) {
            $list->retiredAt !== null => 'Retired',
            $list->inCharge !== MailingListCharge::System => self::IMPORTED,
            default => 'In use',
        };
    }

    /**
     * The tone a list's status is drawn in: a list in use in success, one the import keeps in warning, a retired
     * one plain.
     *
     * @param  MailingListView  $list  The list.
     */
    public static function tone(MailingListView $list): Tone
    {
        return match (true) {
            $list->retiredAt !== null => Tone::Neutral,
            $list->inCharge !== MailingListCharge::System => Tone::Warning,
            default => Tone::Success,
        };
    }

    /**
     * Whether a list is in use and kept here, so it may be changed and retired.
     *
     * @param  MailingListView  $list  The list.
     */
    public static function keptHere(MailingListView $list): bool
    {
        return $list->retiredAt === null && $list->inCharge === MailingListCharge::System;
    }

    /**
     * How many recipients a list has, in words.
     *
     * @param  int  $size  The count.
     */
    public static function recipients(int $size): string
    {
        return $size.($size === 1 ? ' recipient' : ' recipients');
    }

    /**
     * A set of people in words, its first letter capital, as listPeopleSets says it.
     *
     * @param  MailingListPeopleSet  $set  The set.
     */
    public static function set(MailingListPeopleSet $set): string
    {
        return ucfirst($set->words);
    }

    /**
     * The people a computed list follows: the set's words with its record's name, or a sentence where the
     * record it names is gone. A set the catalogue read does not give is named by its key in words.
     *
     * @param  MailingListView  $list  The list.
     * @param  array<string, MailingListPeopleSet>  $sets  The sets listPeopleSets gave, by key; empty where it was refused.
     * @return ?string Null for a subscribed list.
     */
    public static function people(MailingListView $list, array $sets): ?string
    {
        $chosen = $list->peopleSet;
        if ($chosen === null) {
            return null;
        }
        $key = $chosen->set instanceof PeopleSetKey ? $chosen->set->value : $chosen->set;
        $set = $sets[$key] ?? null;
        $words = $set === null ? Words::of($chosen->set) : self::set($set);
        if ($chosen->record !== null) {
            return $words.': '.$chosen->record->name;
        }

        return $set !== null && $set->recordType !== null ? $words.': the record is no longer on record' : $words;
    }

    /**
     * The plural a refused read of one type of record is named by: "You can't see plans."
     *
     * @param  PeopleSetRecordType  $type  The type of record.
     */
    public static function cannotSee(PeopleSetRecordType $type): string
    {
        return 'You can\'t see '.match ($type) {
            PeopleSetRecordType::Plan => 'plans',
            PeopleSetRecordType::Role => 'roles',
            PeopleSetRecordType::Certification => 'certifications',
            PeopleSetRecordType::Event => 'events',
            PeopleSetRecordType::Program => 'programs',
        }.'.';
    }

    /**
     * The label of the field that chooses one type of record.
     *
     * @param  PeopleSetRecordType  $type  The type of record.
     */
    public static function recordLabel(PeopleSetRecordType $type): string
    {
        return match ($type) {
            PeopleSetRecordType::Plan => 'Plan',
            PeopleSetRecordType::Role => 'Role',
            PeopleSetRecordType::Certification => 'Certification',
            PeopleSetRecordType::Event => 'Event',
            PeopleSetRecordType::Program => 'Program',
        };
    }
}
