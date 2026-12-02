<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Courses;

use App\ApiClient\ApiPool;
use App\ApiClient\Course;
use App\ApiClient\InvoiceLineType;
use App\ApiClient\Omitted;
use App\ApiClient\PendingCall;
use App\ApiClient\Refusal;
use App\ApiClient\SetCourseTaxClassRequest;
use App\ApiClient\TaxClass;
use App\ApiClient\TaxTable;
use App\Http\Controllers\Admin\Events\EventTaxClasses;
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
 * The tax class of the seat and of the materials fee of every class of a course, each set apart from the
 * class of its type of line (docs/design.md PAY-67, setCourseTaxClass), on the form that changes the course,
 * as a general event's form asks its own ({@see EventTaxClasses}), with the same fields, words and order.
 *
 * The form offers the classes of the tax table as the event's does ({@see EventTaxClasses::choices()}).
 * Each line whose class chosen is not the one the form was drawn with is set, the seat first, with on whose
 * advice and the version tag the form was drawn with, before anything else is saved ({@see toSetOnChange()}).
 * The form's controller sends each line itself: each write answers the course with its new tag, which the
 * next line, and the save after the lines, send back, so nothing is read again for a tag.
 *
 * The form that makes a course asks the same fields, each line at the class of its type. Once the course is
 * made, each line chosen apart from the class of its type is set the same way, the first with the tag the
 * creation answered ({@see toSetOnNew()}); a refusal leaves the course made and is said on its page.
 *
 * A class's form draws its course's two classes read only, beside its course's prices ({@see forClass()}).
 */
final readonly class CourseTaxClasses
{
    /** The form's group of fields, one select by type of line, named as the event's form names them. */
    public const string FIELD = EventTaxClasses::FIELD;

    /** The form's field of on whose advice the classes are set. */
    public const string ADVISED_BY = EventTaxClasses::ADVISED_BY;

    /** What the course's page is told, for the notice that stays, where a class of the course just made was refused. */
    public const string NOT_SAVED = 'courseTaxClassesNotSaved';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  FormOutcome  $outcome  Where the browser goes after a refusal.
     * @param  RefusalsForPeople  $refusals  The refusal of the tax table or of a line, as a person reads it.
     * @param  EventTaxClasses  $events  The classes offered, as a general event's form offers them.
     */
    public function __construct(
        private ApiPool $pool,
        private CurrentPerson $access,
        private FormOutcome $outcome,
        private RefusalsForPeople $refusals,
        private EventTaxClasses $events,
    ) {}

    /**
     * What the forms that make and change a course draw: as a general event's form draws it.
     *
     * @return array{classes: ?list<TaxClass>, refusal: ?ShownRefusal, mayTax: bool}
     */
    public function choices(): array
    {
        return $this->events->choices();
    }

    /**
     * Whether the person is known not to be allowed to set the classes ({@see CurrentPerson::knownNotPermitted()}).
     * The lines are read from what the form sent, whoever sent it, and a form that sends a line the person may
     * not set is answered before anything is sent, as its select, drawn disabled, would be
     * (App\Services\Admin\FormOutcome::notPermitted()); where nothing is known, the line is sent and the server answers.
     */
    public function knownNotPermitted(): bool
    {
        return $this->access->knownNotPermitted('setCourseTaxClass');
    }

    /**
     * Whether the form that makes a course chose a line apart from the class of its type, which the person is
     * known not to be allowed to set ({@see knownNotPermitted()}): the form is then answered before the course
     * is made, as its select, drawn disabled, would be.
     *
     * @param  Request  $request  The form that makes the course.
     */
    public function chosenOnNewWithoutPermission(Request $request): bool
    {
        return $this->knownNotPermitted() && $this->events->choseApart($request);
    }

    /**
     * The tax classes offered, from the tax table asked with the page's other reads, as {@see choices()} reads them.
     *
     * @param  TaxTable|Refusal|null  $table  The table; null where the person may not read it.
     * @return array{classes: ?list<TaxClass>, refusal: ?ShownRefusal, mayTax: bool}
     */
    public function choicesAnswered(TaxTable|Refusal|null $table): array
    {
        return $this->events->choicesAnswered($table);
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
     * The lines to set on the change form: each whose class chosen is not the one the form was drawn with,
     * where the form drew them and sent them, the seat first ({@see toSet()}).
     *
     * @param  Request  $request  The form, with its drawn values.
     * @return list<array{line: InvoiceLineType, body: SetCourseTaxClassRequest, level: ?string}>
     */
    public function toSetOnChange(Request $request): array
    {
        $byLevel = LevelTaxClasses::drawn($request, CourseInput::DRAWN);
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
     * @return list<array{line: InvoiceLineType, body: SetCourseTaxClassRequest, level: ?string}>
     */
    private function toSetByLevel(array $current, array $chosen, Request $request): array
    {
        $advisedBy = FormInput::filled($request, self::ADVISED_BY);

        return array_map(static fn (array $changed): array => ['line' => $changed['line'], 'body' => new SetCourseTaxClassRequest($changed['key'], $advisedBy ?? Omitted::Field, $changed['level']), 'level' => $changed['level']], LevelTaxClasses::changed($current, $chosen));
    }

    /**
     * The lines to set on a course just made: each whose class chosen on the form that made it is not the one
     * it is in, where the form drew them and sent them, the seat first. Where a line is chosen
     * apart from the class of its type, the course is read first, so that a second press of the form, which
     * the server answers with the course the first made, sends no line the first already set; where the read
     * is refused, each line is compared with the class of its type. The read gives no tag: the first line is
     * sent with the tag the creation answered, so a change made since is refused and not written over.
     *
     * @param  string  $courseId  The course just made.
     * @param  Request  $request  The form that made it.
     * @return list<array{line: InvoiceLineType, body: SetCourseTaxClassRequest, level: ?string}>
     */
    public function toSetOnNew(string $courseId, Request $request): array
    {
        if (! $this->events->choseApart($request)) {
            return [];
        }
        $read = $this->pool->readCourse($courseId)->answer();
        $rows = LevelTaxClasses::chosenInRows($request);
        // Where it was made with several levels, each level's lines are those chosen in the row it was made from, or those chosen for the whole of it (EVT-43).
        $levels = $read instanceof Refusal ? [] : LevelTaxClasses::drawnLevels($read->pricingLevels);
        if ($levels !== []) {
            return $this->toSetByLevel(LevelTaxClasses::current($read->taxClasses, $levels), LevelTaxClasses::byLevel($rows, $levels, FormInput::named($request, self::FIELD)), $request);
        }

        return $this->toSet(($read instanceof Refusal ? null : EventTaxClasses::current($read->taxClasses)) ?? EventTaxClasses::ofTheirTypes(), $request, LevelTaxClasses::apartInRows($rows) ? $rows[0] : FormInput::named($request, self::FIELD));
    }

    /**
     * Where a line of the change form is refused, the way back to the form, with the server's words beside
     * that line's select.
     *
     * @param  Request  $request  The form.
     * @param  Refusal  $refusal  The refusal.
     * @param  InvoiceLineType  $line  The line refused.
     * @param  string  $courseId  The course.
     * @param  string  $form  The form's name on its page.
     * @param  string  $backTo  The form's page.
     * @param  ?string  $level  The id of the pricing level whose line was refused, where the form asks them level by level; null otherwise.
     */
    public function refusedOnForm(Request $request, Refusal $refusal, InvoiceLineType $line, string $courseId, string $form, string $backTo, ?string $level = null): RedirectResponse
    {
        return $this->outcome->refused($request, EventTaxClasses::onItsField($refusal, $line, $level), 'setCourseTaxClass', $form, $backTo, ['courseId' => $courseId, 'lineType' => $line->value]);
    }

    /**
     * Where a line of a course just made is refused, the words its page says, in a notice that stays
     * ({@see notSavedWords()}).
     *
     * @param  Refusal  $refusal  The refusal.
     */
    public function refusedOnNew(Refusal $refusal): string
    {
        return self::notSavedWords($this->refusals->forPerson($refusal, 'setCourseTaxClass')->message);
    }

    /**
     * The words the course's page says, in a notice that stays, where it was just made and a line's class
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
        return 'The course was created. Its tax classes were not saved: '.EventTaxClasses::sentence($words).' Set them on this page.';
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
     * @return list<array{line: InvoiceLineType, body: SetCourseTaxClassRequest, level: ?string}>
     */
    private function toSet(?array $current, Request $request, ?array $chosen = null): array
    {
        $chosen ??= FormInput::named($request, self::FIELD);
        if ($current === null || $chosen === []) {
            return [];
        }
        $advisedBy = FormInput::filled($request, self::ADVISED_BY);
        $lines = [];
        foreach (EventTaxClasses::LINES as $line) {
            if (! array_key_exists($line->value, $chosen)) {
                continue;
            }
            $key = $chosen[$line->value] === '' ? null : $chosen[$line->value];
            if ($key !== ($current[$line->value] ?? null)) {
                $lines[] = ['line' => $line, 'body' => new SetCourseTaxClassRequest($key, $advisedBy ?? Omitted::Field), 'level' => null];
            }
        }

        return $lines;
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
        return $this->forClassAnswered($course, self::readsForClass($course) ? $this->pool->readTaxTable()->answer() : null);
    }

    /**
     * Ask, in the request's pool, for the tax table a class's form names its course's classes from, where
     * the course's answer sets a line apart from the class of its type ({@see forClass()}). It sends nothing.
     *
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  Course|ShownRefusal|null  $course  The class's course as readCourse answered it.
     * @return ?PendingCall<TaxTable> Null where no class is to be named, and nothing was asked.
     */
    public function askForClass(ApiPool $pool, Course|ShownRefusal|null $course): ?PendingCall
    {
        return self::readsForClass($course) ? $pool->readTaxTable() : null;
    }

    /**
     * What a class's form draws of its course's classes, from the tax table as it was answered
     * ({@see forClass()}).
     *
     * @param  Course|ShownRefusal|null  $course  The class's course as readCourse answered it.
     * @param  TaxTable|Refusal|null  $table  readTaxTable's answer; null where it was not read, as where no line is set apart.
     * @return ?array{lines: list<array{0: string, 1: string, 2: string}>, refusal: ?ShownRefusal} Each line as its type, label and class.
     */
    public function forClassAnswered(Course|ShownRefusal|null $course, TaxTable|Refusal|null $table): ?array
    {
        $current = $course instanceof Course ? EventTaxClasses::current($course->taxClasses) : null;
        if ($current === null) {
            return null;
        }
        $names = [];
        if ($table !== null) {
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

    /**
     * Whether a class's form reads the tax table: where its course's answer gives the classes and sets a
     * line apart from the class of its type, whose name is then drawn.
     *
     * @param  Course|ShownRefusal|null  $course  The class's course as readCourse answered it.
     */
    private static function readsForClass(Course|ShownRefusal|null $course): bool
    {
        $current = $course instanceof Course ? EventTaxClasses::current($course->taxClasses) : null;

        return $current !== null && array_filter($current, static fn (?string $key): bool => $key !== null) !== [];
    }
}
