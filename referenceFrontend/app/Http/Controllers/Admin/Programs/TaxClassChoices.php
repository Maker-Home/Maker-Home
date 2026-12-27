<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Programs;

use App\ApiClient\ApiPool;
use App\ApiClient\InvoiceLineType;
use App\ApiClient\LineTypeTaxClass;
use App\ApiClient\PendingCall;
use App\ApiClient\PricingLevel;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalError;
use App\ApiClient\TaxClass;
use App\ApiClient\TaxClassList;
use App\Http\Controllers\Admin\Money\Taxes\TaxForms;
use App\Http\Controllers\Admin\Sessions\SessionInput;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\Sessions\LevelTaxClasses;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\Request;

/**
 * The tax class of a record's own seat and of its materials fee, each set apart from the class of its type
 * of line, as a form asks them: the classes offered, the values a form is drawn with, the choice as sent,
 * and a refusal said at its line's field (PAY-67).
 *
 * The classes are read from the tax table only while at least one of them is taxed, and drawn disabled,
 * with the kit's sentence, for a person who may not set them, with the classes where they may read the
 * table and empty where they may not.
 */
final readonly class TaxClassChoices
{
    /** The form's group of fields, one select by type of line. */
    public const string FIELD = 'taxClasses';

    /** The form's field of on whose advice the classes are set. */
    public const string ADVISED_BY = 'advisedBy';

    /** The lines a session sets apart, in the order they are set. */
    public const array LINES = [InvoiceLineType::ClassSeat, InvoiceLineType::MaterialsFee];

    /**
     * @param  CurrentPerson  $access  What the person may do.
     * @param  RefusalsForPeople  $refusals  The refusal of the tax table or of a line, as a person reads it.
     */
    public function __construct(
        private ApiPool $pool,
        private CurrentPerson $access,
        private RefusalsForPeople $refusals,
    ) {}

    /**
     * What the form draws: the classes where at least one is taxed, an empty list where the person may not
     * read the table, or null, with the table's refusal where it could not be read; and whether the person
     * may set them, which asks that they may read the classes to choose among too.
     *
     * @return array{classes: ?list<TaxClass>, refusal: ?ShownRefusal, mayTax: bool}
     */
    public function choices(): array
    {
        return $this->choicesAnswered($this->access->mayCall('listTaxClasses') ? TaxForms::every($this->pool, $this->pool->listTaxClasses()) : null);
    }

    /**
     * Whether the person is known not to be allowed to set the classes. The lines are read from what the form
     * sent, whoever sent it, and a form that sends a line the person may not set is answered before anything is
     * sent, as its select, drawn disabled, would be; where nothing is known, the line is sent and the server
     * answers.
     */
    public function knownNotPermitted(): bool
    {
        return $this->access->knownNotPermitted('setProgramTaxClass');
    }

    /**
     * Ask, in the request's pool, for the tax table the form offers, where the person may read it. It sends
     * nothing.
     *
     * @return ?PendingCall<TaxClassList> Null where the person may not read the table, and nothing was asked.
     */
    public function askChoices(ApiPool $pool): ?PendingCall
    {
        return $this->access->mayCall('listTaxClasses') ? $pool->listTaxClasses() : null;
    }

    /**
     * What the form draws, from the tax table as it was answered.
     *
     * @param  list<TaxClass>|Refusal|null  $table  listTaxClasses' answer; null where the person may not read it, so none was read.
     * @return array{classes: ?list<TaxClass>, refusal: ?ShownRefusal, mayTax: bool}
     */
    public function choicesAnswered(array|Refusal|null $table): array
    {
        if ($table === null) {
            return ['classes' => [], 'refusal' => null, 'mayTax' => $this->access->mayCall('setProgramTaxClass')];
        }
        if ($table instanceof Refusal) {
            return ['classes' => null, 'refusal' => $this->refusals->forPerson($table, 'listTaxClasses'), 'mayTax' => $this->access->mayCall('setProgramTaxClass')];
        }

        return ['classes' => array_any($table, static fn (TaxClass $class): bool => $class->taxed) ? $table : null, 'refusal' => null, 'mayTax' => $this->access->mayCall('setProgramTaxClass')];
    }

    /**
     * The class of each line as the form's fields hold it, by the field's dotted name: empty for the class of
     * its type. None for a class, or where the person was not given the session's classes.
     *
     * @param  ?list<LineTypeTaxClass>  $taxClasses  The session's lines set apart, as the API answered them.
     * @param  ?list<PricingLevel>  $levels  The session's levels, where several are offered each level's lines are its own fields; null to ask the two lines alone.
     * @return array<string, string>
     */
    public static function values(?array $taxClasses, ?array $levels = null): array
    {
        $byLevel = LevelTaxClasses::drawnLevels($levels);
        if ($byLevel !== [] && $taxClasses !== null) {
            $values = [];
            foreach (LevelTaxClasses::current($taxClasses, $byLevel) as $level => $lines) {
                foreach ($lines as $line => $key) {
                    $values[LevelTaxClasses::field($level, InvoiceLineType::from($line))] = $key ?? '';
                }
            }

            return $values;
        }
        $current = self::current($taxClasses);
        if ($current === null) {
            return [];
        }
        $values = [];
        foreach ($current as $line => $key) {
            $values[self::FIELD.'.'.$line] = $key ?? '';
        }

        return $values;
    }

    /**
     * The class each line of the session is in now, by the line's type: null for the class of its type.
     *
     * @param  ?list<LineTypeTaxClass>  $taxClasses  The session's lines set apart, as the API answered them; null for a class, or for a person not given them.
     * @return ?array<string, ?string> Null where nothing is to be compared.
     */
    public static function current(?array $taxClasses): ?array
    {
        if ($taxClasses === null) {
            return null;
        }
        $current = [];
        foreach (self::LINES as $line) {
            $current[$line->value] = null;
        }
        foreach ($taxClasses as $setApart) {
            $type = $setApart->lineType instanceof InvoiceLineType ? $setApart->lineType->value : $setApart->lineType;
            if (array_key_exists($type, $current)) {
                $current[$type] = $setApart->taxClassKey;
            }
        }

        return $current;
    }

    /**
     * The class of each line as the change form was drawn with it, for a save that changed nothing else.
     *
     * @param  Request  $request  The form, with its drawn values.
     * @return ?array<string, ?string> Null where the form drew no class.
     */
    public static function drawn(Request $request): ?array
    {
        $drawn = FormInput::group($request, SessionInput::DRAWN)[self::FIELD] ?? null;
        if (! is_array($drawn)) {
            return null;
        }
        $current = [];
        foreach (self::LINES as $line) {
            $value = $drawn[$line->value] ?? null;
            $current[$line->value] = is_string($value) && $value !== '' ? $value : null;
        }

        return $current;
    }

    /**
     * Whether the person chose a line apart from the class of its type on the
     * form that makes a record, for the record or in a level's row: on a session's form, and on a program's,
     * which names its fields the same.
     */
    public function choseApart(Request $request): bool
    {
        $chosen = FormInput::named($request, self::FIELD);

        return array_any(self::LINES, static fn (InvoiceLineType $line): bool => ($chosen[$line->value] ?? '') !== '')
            || LevelTaxClasses::apartInRows(LevelTaxClasses::chosenInRows($request));
    }

    /**
     * Each line at the class of its type, as a record just made has them.
     *
     * @return array<string, null>
     */
    public static function ofTheirTypes(): array
    {
        $current = [];
        foreach (self::LINES as $line) {
            $current[$line->value] = null;
        }

        return $current;
    }

    /**
     * The server's words as a sentence that ends as one.
     *
     * @param  string  $words  The server's words.
     */
    public static function sentence(string $words): string
    {
        $said = rtrim($words);

        return preg_match('/[.!?]$/', $said) === 1 ? $said : $said.'.';
    }

    /**
     * The API's refusal with the class at fault named as the form names the line's field, so it is drawn
     * beside that line's select: on this form, and on a program's, which names its fields the same.
     *
     * @param  Refusal  $refusal  The API's refusal.
     * @param  InvoiceLineType  $line  The line refused.
     * @param  ?string  $level  The id of the pricing level whose line it is, where the form asks them level by level; null otherwise.
     */
    public static function onItsField(Refusal $refusal, InvoiceLineType $line, ?string $level = null): Refusal
    {
        $error = $refusal->error;
        $fields = [];
        foreach ($error->fields as $field => $words) {
            $fields[$field === 'taxClassKey' ? ($level === null ? self::FIELD.'.'.$line->value : LevelTaxClasses::field($level, $line)) : $field] = $words;
        }

        return new Refusal(new RefusalError($error->code, $error->message, $error->devMessage, $fields, $error->permission, $error->audience, $error->certifications,
            $error->checkIn, $error->linked, $error->changeRequest, $error->seatFree, $error->reason, $error->total, $error->registrations, $error->blockedUntil, $error->opensAt));
    }
}
