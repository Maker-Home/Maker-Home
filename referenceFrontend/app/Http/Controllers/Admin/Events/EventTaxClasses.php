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
 */
final readonly class EventTaxClasses
{
    /** The form's group of fields, one select by type of line. */
    public const string FIELD = 'taxClasses';

    /** The form's field of on whose advice the classes are set. */
    public const string ADVISED_BY = 'advisedBy';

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
        $chosen = FormInput::named($request, self::FIELD);
        if ($current === null || $chosen === [] || ! $this->access->holds(PermissionKey::MoneyTaxTableManage)) {
            return ['set' => false, 'refused' => null];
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
                return ['set' => $set, 'refused' => $this->outcome->untagged($request, 'setEventTaxClass', $form, $backTo)];
            }
            if ($set) {
                $read = $this->api->readManagedEvent($eventId);
                $etag = $read instanceof Refusal ? '' : $read->etag;
            }
            $answer = $this->api->setEventTaxClass($eventId, $line, new SetEventTaxClassRequest($key, $advisedBy ?? Omitted::Field), $etag);
            if ($answer instanceof Refusal) {
                return ['set' => $set, 'refused' => $this->outcome->refused($request, self::onItsField($answer, $line), 'setEventTaxClass', $form, $backTo,
                    ['eventId' => $eventId, 'lineType' => $line->value])];
            }
            $set = true;
        }

        return ['set' => $set, 'refused' => null];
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
