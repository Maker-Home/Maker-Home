<?php

declare(strict_types=1);

namespace App\Support\Admin\Sessions;

use App\ApiClient\InvoiceLineType;
use App\ApiClient\LineTypeTaxClass;
use App\ApiClient\PricingLevel;
use App\Http\Controllers\Admin\Programs\TaxClassChoices;
use App\Support\Admin\FormInput;
use Illuminate\Http\Request;

/**
 * The tax class of each pricing level's seat and materials fee on the Edit forms of a program and a general
 * session that offer several levels (docs/design.md PAY-67, EVT-43): one select for each line of each level,
 * named `taxClasses[levels][<level id>][<line>]`, with the class each was drawn with under the form's drawn
 * values in the same shape, so only a line chosen otherwise is set, each with its level's id. A record with
 * one level is asked its two lines alone, as before, and the server takes its one level.
 *
 * The forms that make a program or a session ask the two lines in each level's row, named
 * `pricingLevels[<place>][taxClasses][<line>]`, since a level has no id until it is made: once it is, each
 * row's lines are set on the level made from that row, the levels standing in the rows' order.
 */
final class LevelTaxClasses
{
    /** The group under the form's tax classes that holds each level's lines. */
    public const string LEVELS = 'levels';

    /** The group in a level's row, on the forms that make a record, that holds that level's lines. */
    public const string IN_ROW = 'taxClasses';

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
            foreach (TaxClassChoices::LINES as $line) {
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
        $drawn = FormInput::group($request, $drawnField)[TaxClassChoices::FIELD][self::LEVELS] ?? null;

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
        $chosen = FormInput::group($request, TaxClassChoices::FIELD)[self::LEVELS] ?? null;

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
            foreach (TaxClassChoices::LINES as $line) {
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
        return TaxClassChoices::FIELD.'.'.self::LEVELS.'.'.$level.'.'.$line->value;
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
            foreach (TaxClassChoices::LINES as $line) {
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

    /**
     * The lines chosen in each row that is read as a level, on the form that makes a record, in the rows'
     * order: each line by its type, empty for the class of its type.
     *
     * @param  Request  $request  The form.
     * @return list<array<string, string>>
     */
    public static function chosenInRows(Request $request): array
    {
        $rows = $request->input(PricingLevelForm::FIELD);
        $chosen = [];
        foreach (PricingLevelForm::sentDestinations($request) as $place) {
            $sent = is_array($rows) && is_array($rows[$place] ?? null) ? ($rows[$place][self::IN_ROW] ?? null) : null;
            $lines = [];
            foreach (TaxClassChoices::LINES as $line) {
                $value = is_array($sent) ? ($sent[$line->value] ?? null) : null;
                if (is_string($value)) {
                    $lines[$line->value] = $value;
                }
            }
            $chosen[] = $lines;
        }

        return $chosen;
    }

    /**
     * Whether some row chose a line apart from the class of its type.
     *
     * @param  list<array<string, string>>  $rows  The lines chosen in each row ({@see chosenInRows()}).
     */
    public static function apartInRows(array $rows): bool
    {
        return array_any($rows, static fn (array $lines): bool => array_any($lines, static fn (string $key): bool => $key !== ''));
    }

    /**
     * The lines chosen for each level of a record just made, by the level's id: where some row chose a line
     * apart, each level's are those of the row it was made from, the levels standing in the rows' order;
     * otherwise every level's are those chosen for the whole record, as a form that starts from another
     * record asks them.
     *
     * @param  list<array<string, string>>  $rows  The lines chosen in each row ({@see chosenInRows()}).
     * @param  list<PricingLevel>  $levels  The levels of the record just made, in their order.
     * @param  array<string, string>  $forEvery  The lines chosen for the whole record.
     * @return array<string, array<string, string>>
     */
    public static function byLevel(array $rows, array $levels, array $forEvery): array
    {
        $apart = self::apartInRows($rows);
        $chosen = [];
        foreach ($levels as $place => $level) {
            $chosen[$level->id] = $apart ? $rows[$place] ?? [] : $forEvery;
        }

        return $chosen;
    }
}
