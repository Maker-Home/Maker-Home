<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\InvoiceLineType;
use App\ApiClient\LineTypeTaxClass;
use App\ApiClient\Omitted;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalError;
use App\ApiClient\SetEventTaxClassRequest;
use App\ApiClient\TaxClass;
use App\Http\Controllers\Admin\Store\ShowItemForm;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The tax class of a general event's own seat and of its materials fee, each set apart from the class of
 * its type of line (docs/design.md PAY-67, setEventTaxClass), on the form that changes the event, as the
 * Store item's form asks its own ({@see ShowItemForm}). A class's lines are its course's, so a class is
 * asked none.
 *
 * The form offers the classes of the tax table, read only while at least one of them is taxed, and draws
 * them disabled, with the kit's sentence, for a person who may not set them: with the classes where they
 * may read the table, and empty where they may not. Each line whose class chosen is not the one the form
 * was drawn with is set, the seat first, with on whose advice and the version tag the form was drawn with,
 * before anything else is saved. The write answers nothing, so before the second line the event is read
 * again for its new tag; where the person may not read it, the empty tag is sent, which the server asks
 * none of.
 *
 * The forms that make a general event, New and Duplicate, ask the same fields, each line at the class of its
 * type, or, on Duplicate, as the event started from has it. Once the event is made, each line chosen apart
 * from the class of its type is set the same way, with the tag the creation answered
 * ({@see setChosenOnNew()}); a refusal leaves the event made and is said on its page.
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
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  RefusalsForPeople  $refusals  The tax table's refusal as a person reads it.
     * @param  FormOutcome  $outcome  Where the browser goes after a refusal.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private RefusalsForPeople $refusals,
        private FormOutcome $outcome,
    ) {}

    /**
     * What the form draws: the classes where at least one is taxed, an empty list where the person may not
     * read the table, or null, with the table's refusal where it could not be read; and whether the person
     * may set them.
     *
     * @return array{classes: ?list<TaxClass>, refusal: ?ShownRefusal, mayTax: bool}
     */
    public function choices(): array
    {
        if (! $this->access->holds(PermissionKey::MoneyTaxTableManage) && ! $this->access->holds(PermissionKey::MoneyTaxTableView)) {
            return ['classes' => [], 'refusal' => null, 'mayTax' => $this->access->holds(PermissionKey::MoneyTaxTableManage)];
        }
        $table = $this->api->readTaxTable();
        if ($table instanceof Refusal) {
            return ['classes' => null, 'refusal' => $this->refusals->forPerson($table, 'readTaxTable'), 'mayTax' => $this->access->holds(PermissionKey::MoneyTaxTableManage)];
        }

        return ['classes' => array_any($table->classes, static fn (TaxClass $class): bool => $class->taxed) ? $table->classes : null, 'refusal' => null, 'mayTax' => $this->access->holds(PermissionKey::MoneyTaxTableManage)];
    }

    /**
     * The class of each line as the form's fields hold it, by the field's dotted name: empty for the class of
     * its type. None for a class, or where the person was not given the event's classes.
     *
     * @param  ?list<LineTypeTaxClass>  $taxClasses  The event's lines set apart, as the API answered them.
     * @return array<string, string>
     */
    public static function values(?array $taxClasses): array
    {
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
     * Set each line whose class chosen is not the event's, where the form drew them and the person may set
     * them, the seat first.
     *
     * @param  string  $eventId  The event.
     * @param  ?array<string, ?string>  $current  The class of each line as the form was drawn with it; null where nothing is to be set.
     * @param  ?string  $etag  The event's version tag the form was drawn with; null where the form came without one.
     * @param  Request  $request  The form.
     * @param  string  $form  The form's name on the page a refusal goes back to.
     * @param  string  $backTo  The page a refusal goes back to.
     * @return array{set: bool, refused: ?RedirectResponse} Whether any line was set; and where one was refused, the way back to the form.
     */
    public function setChosen(string $eventId, ?array $current, ?string $etag, Request $request, string $form, string $backTo): array
    {
        $sent = $this->setEventLines($eventId, $current, $etag, $request);
        if ($sent['untagged']) {
            return ['set' => $sent['set'], 'refused' => $this->outcome->untagged($request, 'setEventTaxClass', $form, $backTo)];
        }
        if ($sent['refusal'] !== null && $sent['line'] !== null) {
            return ['set' => $sent['set'], 'refused' => $this->outcome->refused($request, self::onItsField($sent['refusal'], $sent['line']), 'setEventTaxClass', $form, $backTo,
                ['eventId' => $eventId, 'lineType' => $sent['line']->value])];
        }

        return ['set' => $sent['set'], 'refused' => null];
    }

    /**
     * Set each line of an event just made whose class chosen on the form that made it is not the one it is
     * in, where the form drew them and the person may set them, the seat first, the first with the tag the
     * creation answered. Where a line is chosen apart from the class of its type, the event is read first, so
     * that a second press of the form, which the server answers with the event the first made, sends no line
     * the first already set; where the read is refused, each line is compared with the class of its type.
     * The first line sent never takes the read's tag, so a change made since the creation is refused and not
     * written over. The event stands whatever is refused, so a refusal is not sent back to the form: it is
     * said on the event's page ({@see notSavedWords()}).
     *
     * @param  string  $eventId  The event just made.
     * @param  string  $etag  Its version tag, as the creation answered it.
     * @param  Request  $request  The form that made it.
     * @return ?ShownRefusal The refusal of a line as a person reads it; null where none was refused.
     */
    public function setChosenOnNew(string $eventId, string $etag, Request $request): ?ShownRefusal
    {
        if (! $this->choseApart($request)) {
            return null;
        }
        $read = $this->api->readEvent($eventId);
        $current = $read instanceof Refusal ? null : self::current($read->taxClasses);
        $sent = $this->setEventLines($eventId, $current ?? self::ofTheirTypes(), $etag, $request);

        return $sent['refusal'] === null ? null : $this->refusals->forPerson($sent['refusal'], 'setEventTaxClass');
    }

    /**
     * Whether the person, who may set the classes, chose a line apart from the class of its type on the
     * form that makes a record: on an event's form, and on a course's, which names its fields the same.
     *
     * @param  Request  $request  The form.
     */
    public function choseApart(Request $request): bool
    {
        if (! $this->access->holds(PermissionKey::MoneyTaxTableManage)) {
            return false;
        }
        $chosen = FormInput::named($request, self::FIELD);

        return array_any(self::LINES, static fn (InvoiceLineType $line): bool => ($chosen[$line->value] ?? '') !== '');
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
        return 'The event was created. Its tax classes were not saved: '.self::sentence($words).' Set them on its Edit form.';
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
     * Send each line whose class chosen is not the one given, where the form drew them and the person may
     * set them, the seat first, stopping at the first that is refused.
     *
     * @param  string  $eventId  The event.
     * @param  ?array<string, ?string>  $current  The class of each line to compare with; null where nothing is to be set.
     * @param  ?string  $etag  The event's version tag; null where the form came without one.
     * @param  Request  $request  The form.
     * @return array{set: bool, refusal: ?Refusal, line: ?InvoiceLineType, untagged: bool} Whether any line was set; the refusal and its line; and whether a line was to be set with no tag to send.
     */
    private function setEventLines(string $eventId, ?array $current, ?string $etag, Request $request): array
    {
        $chosen = FormInput::named($request, self::FIELD);
        if ($current === null || $chosen === [] || ! $this->access->holds(PermissionKey::MoneyTaxTableManage)) {
            return ['set' => false, 'refusal' => null, 'line' => null, 'untagged' => false];
        }
        $advisedBy = FormInput::filled($request, self::ADVISED_BY);
        $set = false;
        foreach (self::LINES as $line) {
            if (! array_key_exists($line->value, $chosen)) {
                continue;
            }
            $key = $chosen[$line->value] === '' ? null : $chosen[$line->value];
            if ($key === ($current[$line->value] ?? null)) {
                continue;
            }
            if ($etag === null) {
                return ['set' => $set, 'refusal' => null, 'line' => null, 'untagged' => true];
            }
            if ($set) {
                $read = $this->api->readEvent($eventId);
                $etag = $read instanceof Refusal ? '' : $read->etag;
            }
            $answer = $this->api->setEventTaxClass($eventId, $line, new SetEventTaxClassRequest($key, $advisedBy ?? Omitted::Field), $etag);
            if ($answer instanceof Refusal) {
                return ['set' => $set, 'refusal' => $answer, 'line' => $line, 'untagged' => false];
            }
            $set = true;
        }

        return ['set' => $set, 'refusal' => null, 'line' => null, 'untagged' => false];
    }

    /**
     * The API's refusal with the class at fault named as the form names the line's field, so it is drawn
     * beside that line's select: on this form, and on a course's, which names its fields the same.
     *
     * @param  Refusal  $refusal  The API's refusal.
     * @param  InvoiceLineType  $line  The line refused.
     */
    public static function onItsField(Refusal $refusal, InvoiceLineType $line): Refusal
    {
        $error = $refusal->error;
        $fields = [];
        foreach ($error->fields as $field => $words) {
            $fields[$field === 'taxClassKey' ? self::FIELD.'.'.$line->value : $field] = $words;
        }

        return new Refusal(new RefusalError($error->code, $error->message, $error->devMessage, $fields, $error->permission, $error->audience, $error->certifications,
            $error->checkIn, $error->heldUp, $error->changeRequest, $error->seatFree, $error->reason, $error->total, $error->registrations, $error->blockedUntil, $error->opensAt));
    }
}
