<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Violations;

use App\Http\Controllers\Admin\People\PersonViolationsReader;
use App\Http\Controllers\Admin\People\ShowPerson;
use App\Http\Controllers\Admin\Programs\ChangeProgram;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\PersonSections;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Request;

/**
 * Where Withdraw and Review of a violation come back to (docs/design.md VIO-5, VIO-8): each is a form's own page
 * opened in a modal from two pages, the violation's own page and the Violations tab of the person's page. The
 * tab's opener names it in the address's field {@see ON} as `person`, which the form carries; the form then
 * leads back to the person's page, redrawing the tab's parts, and otherwise to the violation's page, redrawing
 * it whole. Either way the list the page was opened from goes with it.
 */
final readonly class ViolationModals
{
    /** The field that names the page the form was opened from. */
    public const string ON = 'on';

    /** The value of {@see ON} for the Violations tab of the person's page. */
    public const string PERSON = 'person';

    /**
     * @param  UrlGenerator  $urls  The two pages.
     */
    public function __construct(private UrlGenerator $urls) {}

    /**
     * Whether the form was opened from the person's page.
     *
     * @param  Request  $request  The page's or the form's request.
     */
    public static function onPerson(Request $request): bool
    {
        return (FormInput::query($request, self::ON) ?? FormInput::filled($request, self::ON)) === self::PERSON;
    }

    /**
     * What the form's own address and its fields carry: where it was opened from, and the list that page was.
     *
     * @param  Request  $request  The page's or the form's request.
     * @return array<string, string>
     */
    public static function carried(Request $request): array
    {
        $list = self::onPerson($request) ? ChangeProgram::listOf($request) : [];

        return [...($list === [] ? OpenedFrom::keptOrSent($request) : $list), ...(self::onPerson($request) ? [self::ON => self::PERSON] : [])];
    }

    /**
     * The page the form leads back to; for the person's page, its Violations tab where `$tab` asks it, as the
     * form's Cancel does.
     *
     * @param  Request  $request  The page's or the form's request.
     * @param  string  $violationId  The violation.
     * @param  string  $personId  The violation's person.
     * @param  bool  $tab  Whether the person's page is opened on its Violations tab.
     */
    public function back(Request $request, string $violationId, string $personId, bool $tab = false): string
    {
        $list = array_diff_key(self::carried($request), [self::ON => true]);

        return self::onPerson($request)
            ? $this->urls->route(ShowPerson::ROUTE, ['personId' => $personId, ...$list]).($tab ? '#'.PersonSections::VIOLATIONS : '')
            : $this->urls->route('admin.violations.show', ['violationId' => $violationId, ...$list]);
    }

    /**
     * The parts of the page the form leads back to that it redraws.
     *
     * @param  Request  $request  The form's request.
     */
    public static function parts(Request $request): string
    {
        return self::onPerson($request) ? PersonViolationsReader::PARTS : ShowViolation::WHOLE;
    }
}
