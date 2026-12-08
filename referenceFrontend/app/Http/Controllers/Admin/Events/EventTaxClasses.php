<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiPool;
use App\ApiClient\InvoiceLineType;
use App\ApiClient\LineTypeTaxClass;
use App\ApiClient\Omitted;
use App\ApiClient\PendingCall;
use App\ApiClient\PricingLevel;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalError;
use App\ApiClient\SetEventTaxClassRequest;
use App\ApiClient\TaxClass;
use App\ApiClient\TaxTable;
use App\Http\Controllers\Admin\Store\ItemFormChoices;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\Events\LevelTaxClasses;
use App\Support\Admin\FormInput;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The tax class of a general event's own seat and of its materials fee, each set apart from the class of
 * its type of line (docs/design.md PAY-67, setEventTaxClass), on the form that changes the event, as the
 * Store item's page asks its own ({@see ItemFormChoices}). A class's lines are its course's, so a class is
 * asked none.
 *
 * The form offers the classes of the tax table, read only while at least one of them is taxed, and draws
 * them disabled, with the kit's sentence, for a person who may not set them: with the classes where they
 * may read the table, and empty where they may not. Each line whose class chosen is not the one the form
 * was drawn with is set, the seat first, with on whose advice and the version tag the form was drawn with,
 * before anything else is saved ({@see toSetOnChange()}). The form's controller sends each line itself:
 * each write answers the event with its new tag, which the next line, and the save after the lines, send
 * back, so nothing is read again for a tag.
 *
 * The forms that make a general event, New and Duplicate, ask the same fields, each line at the class of its
 * type, or, on Duplicate, as the event started from has it. Once the event is made, each line chosen apart
 * from the class of its type is set the same way, the first with the tag the creation answered
 * ({@see toSetOnNew()}); a refusal leaves the event made and is said on its page.
 */
final readonly class EventTaxClasses
{
    /** The form's group of fields, one select by type of line. */
    public const string FIELD = 'taxClasses';

    /** The form's field of on whose advice the classes are set. */
    public const string ADVISED_BY = 'advisedBy';

    /** What the event's page is told, for the notice that stays, where a class of the event just made was refused. */
    public const string NOT_SAVED = 'eventTaxClassesNotSaved';

    /** The lines an event sets apart, in the order they are set. */
    public const array LINES = [InvoiceLineType::ClassSeat, InvoiceLineType::MaterialsFee];

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  RefusalsForPeople  $refusals  The refusal of the tax table or of a line, as a person reads it.
     * @param  FormOutcome  $outcome  Where the browser goes after a refusal.
     */
    public function __construct(
        private ApiPool $pool,
        private CurrentPerson $access,
        private RefusalsForPeople $refusals,
        private FormOutcome $outcome,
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
        return $this->choicesAnswered($this->access->mayCall('readTaxTable') ? $this->pool->readTaxTable()->answer() : null);
    }

    /**
     * Whether the person is known not to be allowed to set the classes ({@see CurrentPerson::knownNotPermitted()}).
     * The lines are read from what the form sent, whoever sent it, and a form that sends a line the person may
     * not set is answered before anything is sent, as its select, drawn disabled, would be
     * (App\Services\Admin\FormOutcome::notPermitted()); where nothing is known, the line is sent and the server answers.
     */
    public function knownNotPermitted(): bool
    {
        return $this->access->knownNotPermitted('setEventTaxClass');
    }

    /**
     * Ask, in the request's pool, for the tax table the form offers, where the person may read it
     * ({@see choices()}). It sends nothing.
     *
     * @param  ApiPool  $pool  The request's reads sent together.
     * @return ?PendingCall<TaxTable> Null where the person may not read the table, and nothing was asked.
     */
    public function askChoices(ApiPool $pool): ?PendingCall
    {
        return $this->access->mayCall('readTaxTable') ? $pool->readTaxTable() : null;
    }

    /**
     * What the form draws, from the tax table as it was answered ({@see choices()}).
     *
     * @param  TaxTable|Refusal|null  $table  readTaxTable's answer; null where the person may not read it, and it was not read.
     * @return array{classes: ?list<TaxClass>, refusal: ?ShownRefusal, mayTax: bool}
     */
    public function choicesAnswered(TaxTable|Refusal|null $table): array
    {
        if ($table === null) {
            return ['classes' => [], 'refusal' => null, 'mayTax' => $this->access->mayCall('setEventTaxClass')];
        }
        if ($table instanceof Refusal) {
            return ['classes' => null, 'refusal' => $this->refusals->forPerson($table, 'readTaxTable'), 'mayTax' => $this->access->mayCall('setEventTaxClass')];
        }

        return ['classes' => array_any($table->classes, static fn (TaxClass $class): bool => $class->taxed) ? $table->classes : null, 'refusal' => null, 'mayTax' => $this->access->mayCall('setEventTaxClass')];
    }

    /**
     * The class of each line as the form's fields hold it, by the field's dotted name: empty for the class of
     * its type. None for a class, or where the person was not given the event's classes.
     *
     * @param  ?list<LineTypeTaxClass>  $taxClasses  The event's lines set apart, as the API answered them.
     * @param  ?list<PricingLevel>  $levels  The event's levels, where several are offered each level's lines are its own fields ({@see LevelTaxClasses}); null to ask the two lines alone.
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
     * The class each line of the event is in now, by the line's type: null for the class of its type.
     *
     * @param  ?list<LineTypeTaxClass>  $taxClasses  The event's lines set apart, as the API answered them; null for a class, or for a person not given them.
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
        $drawn = FormInput::group($request, EventInput::DRAWN)[self::FIELD] ?? null;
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
     * The lines to set on the change form: each whose class chosen is not the one the form was drawn with,
     * where the form drew them and sent them, the seat first ({@see toSet()}).
     *
     * @param  Request  $request  The form, with its drawn values.
     * @return list<array{line: InvoiceLineType, body: SetEventTaxClassRequest, level: ?string}>
     */
    public function toSetOnChange(Request $request): array
    {
        $byLevel = LevelTaxClasses::drawn($request, EventInput::DRAWN);
        if ($byLevel !== null) {
            return $this->toSetByLevel($byLevel, LevelTaxClasses::chosen($request), $request);
        }

        return $this->toSet(self::drawn($request), $request);
    }

    /**
     * Each line of each level whose class chosen is not the one given, with
     * what its write sends: the class, on whose advice and the level's id (EVT-43).
     *
     * @param  array<string, array<string, ?string>>  $current  The class of each line of each level to compare with.
     * @param  array<string, array<string, string>>  $chosen  The classes chosen.
     * @param  Request  $request  The form.
     * @return list<array{line: InvoiceLineType, body: SetEventTaxClassRequest, level: ?string}>
     */
    private function toSetByLevel(array $current, array $chosen, Request $request): array
    {
        $advisedBy = FormInput::filled($request, self::ADVISED_BY);

        return array_map(static fn (array $changed): array => ['line' => $changed['line'], 'body' => new SetEventTaxClassRequest($changed['key'], $advisedBy ?? Omitted::Field, $changed['level']), 'level' => $changed['level']], LevelTaxClasses::changed($current, $chosen));
    }

    /**
     * The lines to set on an event just made: each whose class chosen on the form that made it is not the one
     * it is in, where the form drew them and sent them, the seat first. Where a line is chosen
     * apart from the class of its type, the event is read first, so that a second press of the form, which
     * the server answers with the event the first made, sends no line the first already set; where the read
     * is refused, each line is compared with the class of its type. The read gives no tag: the first line is
     * sent with the tag the creation answered, so a change made since is refused and not written over.
     *
     * @param  string  $eventId  The event just made.
     * @param  Request  $request  The form that made it.
     * @return list<array{line: InvoiceLineType, body: SetEventTaxClassRequest, level: ?string}>
     */
    public function toSetOnNew(string $eventId, Request $request): array
    {
        if (! $this->choseApart($request)) {
            return [];
        }
        $read = $this->pool->readEvent($eventId)->answer();
        $rows = LevelTaxClasses::chosenInRows($request);
        // Where it was made with several levels, each level's lines are those chosen in the row it was made from, or those chosen for the whole of it (EVT-43).
        $levels = $read instanceof Refusal ? [] : LevelTaxClasses::drawnLevels($read->pricingLevels);
        if ($levels !== []) {
            return $this->toSetByLevel(LevelTaxClasses::current($read->taxClasses, $levels), LevelTaxClasses::byLevel($rows, $levels, FormInput::named($request, self::FIELD)), $request);
        }

        return $this->toSet(($read instanceof Refusal ? null : self::current($read->taxClasses)) ?? self::ofTheirTypes(), $request, LevelTaxClasses::apartInRows($rows) ? $rows[0] : FormInput::named($request, self::FIELD));
    }

    /**
     * Where a line of the change form is refused, the way back to the form, with the server's words beside
     * that line's select.
     *
     * @param  Request  $request  The form.
     * @param  Refusal  $refusal  The refusal.
     * @param  InvoiceLineType  $line  The line refused.
     * @param  string  $eventId  The event.
     * @param  string  $form  The form's name on its page.
     * @param  string  $backTo  The form's page.
     * @param  ?string  $level  The id of the pricing level whose line was refused, where the form asks them level by level; null otherwise.
     */
    public function refusedOnForm(Request $request, Refusal $refusal, InvoiceLineType $line, string $eventId, string $form, string $backTo, ?string $level = null): RedirectResponse
    {
        return $this->outcome->refused($request, self::onItsField($refusal, $line, $level), 'setEventTaxClass', $form, $backTo, ['eventId' => $eventId, 'lineType' => $line->value]);
    }

    /**
     * Where a line of an event just made is refused, the words its page says, in a notice that stays
     * ({@see notSavedWords()}).
     *
     * @param  Refusal  $refusal  The refusal.
     */
    public function refusedOnNew(Refusal $refusal): string
    {
        return self::notSavedWords($this->refusals->forPerson($refusal, 'setEventTaxClass')->message);
    }

    /**
     * Whether the person chose a line apart from the class of its type on the
     * form that makes a record, for the record or in a level's row: on an event's form, and on a course's,
     * which names its fields the same.
     *
     * @param  Request  $request  The form.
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
     * The words the event's page says, in a notice that stays, where it was just made and a line's class
     * was refused; null where none was.
     *
     * @param  AdminFeedback  $feedback  Where they were kept.
     */
    public static function notSaved(AdminFeedback $feedback): ?string
    {
        return $feedback->kept(self::NOT_SAVED)['words'] ?? null;
    }

    /**
     * The words of that notice.
     *
     * @param  string  $words  The server's words for the class refused.
     */
    public static function notSavedWords(string $words): string
    {
        return 'The event was created. Its tax classes were not saved: '.self::sentence($words).' Set them on its page.';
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
     * Each line whose class chosen is not the one given, where the form drew them and sent them, the seat
     * first, with what its write sends: the class, or none for the class of its type, and on
     * whose advice. The caller sends each in turn, the first with the tag it holds and each after with the
     * tag the one before answered, stopping at the first refused.
     *
     * @param  ?array<string, ?string>  $current  The class of each line to compare with; null where nothing is to be set.
     * @param  Request  $request  The form.
     * @param  ?array<string, string>  $chosen  The lines chosen; null for the form's own fields of the record's lines.
     * @return list<array{line: InvoiceLineType, body: SetEventTaxClassRequest, level: ?string}>
     */
    private function toSet(?array $current, Request $request, ?array $chosen = null): array
    {
        $chosen ??= FormInput::named($request, self::FIELD);
        if ($current === null || $chosen === []) {
            return [];
        }
        $advisedBy = FormInput::filled($request, self::ADVISED_BY);
        $lines = [];
        foreach (self::LINES as $line) {
            if (! array_key_exists($line->value, $chosen)) {
                continue;
            }
            $key = $chosen[$line->value] === '' ? null : $chosen[$line->value];
            if ($key !== ($current[$line->value] ?? null)) {
                $lines[] = ['line' => $line, 'body' => new SetEventTaxClassRequest($key, $advisedBy ?? Omitted::Field), 'level' => null];
            }
        }

        return $lines;
    }

    /**
     * The API's refusal with the class at fault named as the form names the line's field, so it is drawn
     * beside that line's select: on this form, and on a course's, which names its fields the same.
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
