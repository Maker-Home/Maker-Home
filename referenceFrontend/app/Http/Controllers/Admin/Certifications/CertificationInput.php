<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Certifications;

use App\ApiClient\Certification;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\ApiClient\RenewalMethod;
use App\ApiClient\RequirementInput;
use App\Support\Admin\FormInput;
use Illuminate\Http\Request;

/**
 * A certification's own fields as its page's form, and a new certification's, sends them (docs/design.md
 * CERT-1, CERT-6, CERT-15): the name, the description, the area it is managed from where the form drew its
 * choice ({@see AREA_DRAWN}), the three figures of days, the ways it renews, its two courses where the form
 * drew their choices ({@see COURSES_DRAWN}), whether it is granted by hand and whether people are removed from
 * the course's channel, and its requirements where the form drew them (RequirementRows::DRAWN). A figure that
 * is not a whole number is refused on its field before anything is sent ({@see figures()}).
 *
 * The page carries, beside the fields, {@see DRAWN} ({@see digest()}): a digest of what its fields held when
 * drawn, worked out from the certification as read by the same steps a save reads what was sent, so a save
 * sends the certification's change only where a field was typed otherwise. Where the two differ for a reason
 * no person typed, the change is sent with the values as they stand, which changes nothing.
 */
final readonly class CertificationInput
{
    /** The hidden field that says the form drew the choice of area. */
    public const string AREA_DRAWN = 'areaDrawn';

    /** The hidden field that says the form drew the choices of course. */
    public const string COURSES_DRAWN = 'coursesDrawn';

    /** The hidden field that carries the validity the page was drawn with. */
    public const string DRAWN_VALIDITY = 'drawnValidityDays';

    /** The hidden field that carries the digest of the fields as drawn. */
    public const string DRAWN = 'fieldsDrawn';

    /** The fields that take a whole number of days, by the operation's name, as the form names them. */
    private const array DAY_FIELDS = ['validityDays', 'renewalOpensDays', 'renewableDaysAfterExpiry'];

    /**
     * The three figures typed, each a whole number of days or null where left empty; a refusal on the
     * fields that are not whole numbers.
     *
     * @param  Request  $request  The form.
     * @return array{validityDays: ?int, renewalOpensDays: ?int, renewableDaysAfterExpiry: ?int}|Refusal
     */
    public static function figures(Request $request): array|Refusal
    {
        $figures = ['validityDays' => null, 'renewalOpensDays' => null, 'renewableDaysAfterExpiry' => null];
        $faults = [];
        foreach (self::DAY_FIELDS as $field) {
            $typed = FormInput::filled($request, $field);
            if ($typed === null) {
                continue;
            }
            if (preg_match('/^\d{1,5}$/', $typed) !== 1) {
                $faults[$field] = 'Give a whole number of days.';

                continue;
            }
            $figures[$field] = (int) $typed;
        }
        if ($faults !== []) {
            return new Refusal(new RefusalError(RefusalCode::Malformed->value, 'Some of what you entered is not right.', 'The frontend could not send a figure that is not a whole number of days.', $faults, null, null, null, null, null, null, null, null, null, null, null, null));
        }

        return $figures;
    }

    /**
     * The ways of renewal ticked, each once, as the operation takes them; one this frontend does not know
     * is not sent.
     *
     * @param  Request  $request  The form.
     * @return list<RenewalMethod>
     */
    public static function methods(Request $request): array
    {
        $methods = [];
        foreach (FormInput::values($request, 'renewalMethods') as $value) {
            $method = RenewalMethod::tryFrom($value);
            if ($method !== null && ! in_array($method, $methods, true)) {
                $methods[] = $method;
            }
        }

        return $methods;
    }

    /**
     * The area chosen, where the form drew its choice and the save reads it: an id, or null for the whole
     * organization; left out otherwise.
     *
     * @param  Request  $request  The form.
     * @param  bool  $reads  Whether the save reads the group.
     */
    public static function area(Request $request, bool $reads): string|Omitted|null
    {
        return $reads && $request->request->has(self::AREA_DRAWN) ? FormInput::filled($request, 'areaId') : Omitted::Field;
    }

    /**
     * A course chosen, where the form drew the choices and the save reads them: an id, or null for none;
     * left out otherwise.
     *
     * @param  Request  $request  The form.
     * @param  string  $field  `courseId` or `refresherCourseId`.
     * @param  bool  $reads  Whether the save reads the group.
     */
    public static function course(Request $request, string $field, bool $reads): string|Omitted|null
    {
        return $reads && $request->request->has(self::COURSES_DRAWN) ? FormInput::filled($request, $field) : Omitted::Field;
    }

    /**
     * The requirements to send whole, where the form drew them; left out otherwise. The rows sent are kept
     * for the form's next drawing numbered as the operation numbers them, so a refusal of a row is drawn
     * on that row.
     *
     * @param  Request  $request  The form.
     * @return list<RequirementInput>|Omitted
     */
    public static function requirements(Request $request): array|Omitted
    {
        if (! $request->request->has(RequirementRows::DRAWN)) {
            return Omitted::Field;
        }
        $sent = RequirementRows::sent($request);
        $request->merge([RequirementRows::FIELD => $sent]);

        return RequirementRows::inputs($sent);
    }

    /**
     * The digest of what a form's fields send, read by the same steps a save reads them: the fields the
     * certification's change sends, its documents apart (CarriedDocuments sends them only where they
     * changed). A line's end is read as one, whatever the browser sent, and the ways of renewal as a set.
     *
     * @param  Request  $request  The form, or the form as its fields were drawn ({@see drawnDigest()}).
     */
    public static function digest(Request $request): string
    {
        $text = static fn (string $field): string => str_replace("\r\n", "\n", FormInput::text($request, $field));
        // The ways of renewal as a set: the boxes post in their own order, whatever order the read gave.
        $methods = array_map(static fn (RenewalMethod $method): string => $method->value, self::methods($request));
        sort($methods);

        return hash('sha256', json_encode([
            $text('name'),
            $text('description'),
            $request->request->has(self::AREA_DRAWN) ? FormInput::filled($request, 'areaId') : false,
            array_map(static fn (string $field): ?string => FormInput::filled($request, $field), self::DAY_FIELDS),
            $methods,
            $request->request->has(self::COURSES_DRAWN) ? [FormInput::filled($request, 'courseId'), FormInput::filled($request, 'refresherCourseId')] : false,
            FormInput::ticked($request, 'grantedByHand'),
            FormInput::ticked($request, 'removesFromCourseChannel'),
            $request->request->has(RequirementRows::DRAWN) ? RequirementRows::sent($request) : false,
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * The digest of a certification's fields as its page draws them, before anything is typed.
     *
     * @param  Certification  $certification  The certification as read.
     * @param  bool  $areaDrawn  Whether the page draws the choice of area.
     * @param  bool  $coursesDrawn  Whether it draws the choices of course.
     * @param  bool  $requirementsDrawn  Whether it draws the requirements.
     */
    public static function drawnDigest(Certification $certification, bool $areaDrawn, bool $coursesDrawn, bool $requirementsDrawn): string
    {
        $fields = [
            'name' => $certification->name,
            'description' => $certification->description,
            'validityDays' => $certification->validityDays === null ? '' : (string) $certification->validityDays,
            'renewalOpensDays' => (string) $certification->renewalOpensDays,
            'renewableDaysAfterExpiry' => (string) $certification->renewableDaysAfterExpiry,
            'renewalMethods' => array_map(static fn (RenewalMethod|string $method): string => $method instanceof RenewalMethod ? $method->value : $method, $certification->renewalMethods),
            'grantedByHand' => $certification->grantedByHand ? '1' : '0',
            'removesFromCourseChannel' => $certification->removesFromCourseChannel ? '1' : '0',
        ];
        if ($areaDrawn) {
            $fields += [self::AREA_DRAWN => '1', 'areaId' => $certification->area->id ?? ''];
        }
        if ($coursesDrawn) {
            $fields += [self::COURSES_DRAWN => '1', 'courseId' => $certification->course->id ?? '', 'refresherCourseId' => $certification->refresherCourse->id ?? ''];
        }
        if ($requirementsDrawn) {
            $fields += [RequirementRows::DRAWN => '1', RequirementRows::FIELD => RequirementRows::rows($certification->requirements, false, [])];
        }

        return self::digest(Request::create('/', 'POST', $fields));
    }
}
