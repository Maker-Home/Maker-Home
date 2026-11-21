<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Courses;

use App\ApiClient\ApiClient;
use App\ApiClient\Course;
use App\ApiClient\InvoiceLineType;
use App\ApiClient\Omitted;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\ApiClient\SetCourseTaxClassRequest;
use App\ApiClient\TaxClass;
use App\Http\Controllers\Admin\Events\EventTaxClasses;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The tax class of the seat and of the materials fee of every class of a course, each set apart from the
 * class of its type of line (docs/design.md PAY-67, setCourseTaxClass), on the form that changes the course,
 * as a general event's form asks its own ({@see EventTaxClasses}), with the same fields, words and order.
 *
 * The form offers the classes of the tax table as the event's does ({@see EventTaxClasses::choices()}).
 * Each line whose class chosen is not the one the form was drawn with is set, the seat first, with on whose
 * advice and the version tag the form was drawn with, before anything else is saved. The write answers
 * nothing, so before the second line the course is read again for its new tag; where the person may not
 * read it, the empty tag is sent, which the server asks none of. The form that makes a course asks none:
 * a course not yet made has no tag to send.
 *
 * A class's form draws its course's two classes read only, beside its course's prices ({@see forClass()}).
 */
final readonly class CourseTaxClasses
{
    /** The form's group of fields, one select by type of line, named as the event's form names them. */
    public const string FIELD = EventTaxClasses::FIELD;

    /** The form's field of on whose advice the classes are set. */
    public const string ADVISED_BY = EventTaxClasses::ADVISED_BY;

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  FormOutcome  $outcome  Where the browser goes after a refusal.
     * @param  RefusalsForPeople  $refusals  The tax table's refusal as a person reads it.
     * @param  EventTaxClasses  $events  The classes offered, as a general event's form offers them.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private FormOutcome $outcome,
        private RefusalsForPeople $refusals,
        private EventTaxClasses $events,
    ) {}

    /**
     * What the change form draws: as a general event's form draws it.
     *
     * @return array{classes: ?list<TaxClass>, refusal: ?ShownRefusal, mayTax: bool}
     */
    public function choices(): array
    {
        return $this->events->choices();
    }

    /**
     * The class of each line as the change form was drawn with it, carried under the form's drawn values.
     *
     * @param  Request  $request  The form, with its drawn values.
     * @return ?array<string, ?string> Null where the form drew no class.
     */
    public static function drawn(Request $request): ?array
    {
        $drawn = FormInput::group($request, CourseInput::DRAWN)[self::FIELD] ?? null;
        if (! is_array($drawn)) {
            return null;
        }
        $current = [];
        foreach (EventTaxClasses::LINES as $line) {
            $value = $drawn[$line->value] ?? null;
            $current[$line->value] = is_string($value) && $value !== '' ? $value : null;
        }

        return $current;
    }

    /**
     * Set each line whose class chosen is not the course's, where the form drew them and the person may set
     * them, the seat first.
     *
     * @param  string  $courseId  The course.
     * @param  ?array<string, ?string>  $current  The class of each line as the form was drawn with it; null where nothing is to be set.
     * @param  ?string  $etag  The course's version tag the form was drawn with; null where the form came without one.
     * @param  Request  $request  The form.
     * @param  string  $form  The form's name on the page a refusal goes back to.
     * @param  string  $backTo  The page a refusal goes back to.
     * @return array{set: bool, refused: ?RedirectResponse} Whether any line was set; and where one was refused, the way back to the form.
     */
    public function setChosen(string $courseId, ?array $current, ?string $etag, Request $request, string $form, string $backTo): array
    {
        $chosen = FormInput::named($request, self::FIELD);
        if ($current === null || $chosen === [] || ! $this->access->holds(PermissionKey::MoneyTaxTableManage)) {
            return ['set' => false, 'refused' => null];
        }
        $advisedBy = FormInput::filled($request, self::ADVISED_BY);
        $set = false;
        foreach (EventTaxClasses::LINES as $line) {
            if (! array_key_exists($line->value, $chosen)) {
                continue;
            }
            $key = $chosen[$line->value] === '' ? null : $chosen[$line->value];
            if ($key === ($current[$line->value] ?? null)) {
                continue;
            }
            if ($etag === null) {
                return ['set' => $set, 'refused' => $this->outcome->untagged($request, 'setCourseTaxClass', $form, $backTo)];
            }
            if ($set) {
                $read = $this->api->readCourse($courseId);
                $etag = $read instanceof Refusal ? '' : $read->etag;
            }
            $answer = $this->api->setCourseTaxClass($courseId, $line, new SetCourseTaxClassRequest($key, $advisedBy ?? Omitted::Field), $etag);
            if ($answer instanceof Refusal) {
                return ['set' => $set, 'refused' => $this->outcome->refused($request, EventTaxClasses::onItsField($answer, $line), 'setCourseTaxClass', $form, $backTo,
                    ['courseId' => $courseId, 'lineType' => $line->value])];
            }
            $set = true;
        }

        return ['set' => $set, 'refused' => null];
    }

    /**
     * What a class's form draws of its course's classes, read only: each line's label and the name of its
     * class, or the words for the class of its type; or the tax table's refusal where a class's name could
     * not be read. Null where the course's answer gives no classes, as to a person who may not read the table.
     *
     * @param  Course|ShownRefusal|null  $course  The class's course as readCourse answered it.
     * @return ?array{lines: list<array{0: string, 1: string, 2: string}>, refusal: ?ShownRefusal} Each line as its type, label and class.
     */
    public function forClass(Course|ShownRefusal|null $course): ?array
    {
        $current = $course instanceof Course ? EventTaxClasses::current($course->taxClasses) : null;
        if ($current === null) {
            return null;
        }
        $names = [];
        if (array_filter($current, static fn (?string $key): bool => $key !== null) !== []) {
            $table = $this->api->readTaxTable();
            if ($table instanceof Refusal) {
                return ['lines' => [], 'refusal' => $this->refusals->forPerson($table, 'readTaxTable')];
            }
            foreach ($table->classes as $class) {
                $names[$class->key] = $class->name;
            }
        }
        $lines = [];
        foreach ([[InvoiceLineType::ClassSeat, 'Tax class of the seat', 'As class seats'], [InvoiceLineType::MaterialsFee, 'Tax class of the materials fee', 'As materials fees']] as [$line, $label, $asType]) {
            $key = $current[$line->value] ?? null;
            $lines[] = [$line->value, $label, $key === null ? $asType : ($names[$key] ?? $key)];
        }

        return ['lines' => $lines, 'refusal' => null];
    }
}
