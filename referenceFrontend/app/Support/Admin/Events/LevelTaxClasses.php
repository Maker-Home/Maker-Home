<?php

declare(strict_types=1);

namespace App\Support\Admin\Events;

use App\ApiClient\InvoiceLineType;
use App\ApiClient\LineTypeTaxClass;
use App\ApiClient\PricingLevel;
use App\Http\Controllers\Admin\Events\EventTaxClasses;
use App\Support\Admin\FormInput;
use Illuminate\Http\Request;

/**
 * The tax class of each pricing level's seat and materials fee on the Edit forms of a course and a general
 * event that offer several levels (docs/design.md PAY-67, EVT-43): one select for each line of each level,
 * named `taxClasses[levels][<level id>][<line>]`, with the class each was drawn with under the form's drawn
 * values in the same shape, so only a line chosen otherwise is set, each with its level's id. A record with
 * one level is asked its two lines alone, as before, and the server takes its one level.
 */
final class LevelTaxClasses
{
    /** The group under the form's tax classes that holds each level's lines. */
    public const string LEVELS = 'levels';

    /**
     * The levels of a record drawn one by one: those offered, where it offers several; none otherwise.
     *
     * @param  ?list<PricingLevel>  $levels  The record's levels as the API answered them; null for none.
     * @return list<PricingLevel>
     */
    public static function drawnLevels(?array $levels): array
    {
        $offered = array_values(array_filter($levels ?? [], static fn (PricingLevel $level): bool => ! $level->retired));

        return count($offered) > 1 ? $offered : [];
    }

    /**
     * The class each line of each level is in now, by the level's id and the line's type: null for the class of its type.
     *
     * @param  ?list<LineTypeTaxClass>  $taxClasses  The lines set apart, as the API answered them.
     * @param  list<PricingLevel>  $levels  The levels drawn.
     * @return array<string, array<string, ?string>>
     */
    public static function current(?array $taxClasses, array $levels): array
    {
        $current = [];
        foreach ($levels as $level) {
            foreach (EventTaxClasses::LINES as $line) {
                $current[$level->id][$line->value] = null;
            }
        }
        foreach ($taxClasses ?? [] as $setApart) {
            $type = $setApart->lineType instanceof InvoiceLineType ? $setApart->lineType->value : $setApart->lineType;
            $level = is_string($setApart->pricingLevelId) ? $setApart->pricingLevelId : null;
            if ($level !== null && isset($current[$level]) && array_key_exists($type, $current[$level])) {
                $current[$level][$type] = $setApart->taxClassKey;
            }
        }

        return $current;
    }

    /**
     * The classes the form was drawn with, level by level; null where it drew none by level.
     *
     * @param  Request  $request  The form.
     * @param  string  $drawnField  The form's group of drawn values.
     * @return ?array<string, array<string, ?string>>
     */
    public static function drawn(Request $request, string $drawnField): ?array
    {
        $drawn = FormInput::group($request, $drawnField)[EventTaxClasses::FIELD][self::LEVELS] ?? null;

        return is_array($drawn) ? self::shaped($drawn, true) : null;
    }

    /**
     * The classes chosen, level by level, empty for the class of a line's type; none where the form sent none by level.
     *
     * @param  Request  $request  The form.
     * @return array<string, array<string, string>>
     */
    public static function chosen(Request $request): array
    {
        $chosen = FormInput::group($request, EventTaxClasses::FIELD)[self::LEVELS] ?? null;

        /** @var array<string, array<string, string>> */
        return is_array($chosen) ? self::shaped($chosen, false) : [];
    }

    /**
     * Each line of each level whose class chosen is not the one drawn, as the level's id, the line and its
     * class: the seat before the materials fee, level by level.
     *
     * @param  array<string, array<string, ?string>>  $current  The classes to compare with.
     * @param  array<string, array<string, string>>  $chosen  The classes chosen.
     * @return list<array{level: string, line: InvoiceLineType, key: ?string}>
     */
    public static function changed(array $current, array $chosen): array
    {
        $changed = [];
        foreach ($chosen as $level => $lines) {
            if (! isset($current[$level])) {
                continue;
            }
            foreach (EventTaxClasses::LINES as $line) {
                if (! array_key_exists($line->value, $lines)) {
                    continue;
                }
                $key = $lines[$line->value] === '' ? null : $lines[$line->value];
                if ($key !== ($current[$level][$line->value] ?? null)) {
                    $changed[] = ['level' => $level, 'line' => $line, 'key' => $key];
                }
            }
        }

        return $changed;
    }

    /**
     * The field of one level's line, dotted, as a refusal names it beside its select.
     *
     * @param  string  $level  The level's id.
     * @param  InvoiceLineType  $line  The line.
     */
    public static function field(string $level, InvoiceLineType $line): string
    {
        return EventTaxClasses::FIELD.'.'.self::LEVELS.'.'.$level.'.'.$line->value;
    }

    /**
     * Nested values read as level id then line type.
     *
     * @param  array<array-key, mixed>  $sent  What was sent.
     * @param  bool  $emptyAsNull  Whether an empty value is null, as a drawn value is.
     * @return array<string, array<string, ?string>>
     */
    private static function shaped(array $sent, bool $emptyAsNull): array
    {
        $shaped = [];
        foreach ($sent as $level => $lines) {
            if (! is_array($lines)) {
                continue;
            }
            foreach (EventTaxClasses::LINES as $line) {
                $value = $lines[$line->value] ?? null;
                if (is_string($value)) {
                    $shaped[(string) $level][$line->value] = $emptyAsNull && $value === '' ? null : $value;
                } elseif ($emptyAsNull) {
                    $shaped[(string) $level][$line->value] = null;
                }
            }
        }

        return $shaped;
    }
}
