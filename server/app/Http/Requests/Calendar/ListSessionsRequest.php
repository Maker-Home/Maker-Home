<?php

declare(strict_types=1);

namespace App\Http\Requests\Calendar;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\DayRange;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of listing sessions (docs/design.md EVT-2, EVT-28, EVT-29, ADM-1, API-5): a span of days, open on
 * a side left out, or a preset of days, words to search for in the name, the filters, each optional, whether
 * only what is still to come is listed, and the page.
 */
#[Describes('Words to find in the session\'s name, case ignored. A session is listed where every word is found.', field: 'search')]
#[Describes('Only sessions in one of these states, by their values with a comma between, as `draft,private`. A draft and a private session are listed only to a caller who reads every session; to any other caller a state keeps only the published and canceled sessions they may read. Left out for the calendar: the published sessions that are not private, and canceled ones until they are over.', field: 'state')]
#[Describes('Only sessions for this audience.', field: 'audience')]
#[Describes('The span\'s first day, where the organization is: only sessions that start on this day or later. Left out for a span open before.', field: 'from')]
#[Describes('Its last day, where the organization is: only sessions that start on this day or earlier, not before from, and where from is sent at most '.self::MOST_DAYS.' days after it to a caller who does not read every session; one who does is held by the page alone. Left out for a span open after.', field: 'until', checkedBeyondRules: true)]
#[Describes(DayRange::DESCRIPTION, field: 'datePreset', checkedBeyondRules: true)]
#[Describes('Only sessions that name this category.', field: 'categoryId')]
#[Describes('Only sessions of this type.', field: 'type')]
#[Describes('Only sessions of this program.', field: 'programId')]
#[Describes('Only sessions held in this area.', field: 'areaId')]
#[Describes('Only sessions this person teaches.', field: 'instructorId')]
#[Describes('Only the sessions of the run whose first session this is, that session included.', field: 'firstOfRunId')]
#[Describes('`true` for only the sessions that need a teacher: coming, of a program, and with no instructor; `false` for only the sessions that do not. Left out for both.', field: 'needsTeacher')]
#[Describes('Only sessions that are free, where every price stated is zero and a person registers here or just comes, or only those that are not.', field: 'free')]
#[Describes('Only sessions a person comes to this way: none is what a person can simply come to.', field: 'registration')]
#[Describes('True for only the sessions still to come or under way: those that have not ended by the server\'s clock. A list of what is coming asks it; a month or a week shows the whole of its days without it.', field: 'coming')]
#[Describes('True for only the sessions the signed-in caller is registered for, a registration that is not canceled; a caller nobody signed in has none.', field: 'mine')]
// Every caller may filter by state, so the filter asks no permission and is declared on the field it reads for
// most callers: one who does not read every session is kept to the published sessions, canceled or not, whose
// cancellation every caller is given, since the rows keep drafts and private sessions out. Such a caller asking for
// `state=draft` is answered an empty page, never a refusal.
#[Filter('search', reads: 'title')]
#[Filter('state', reads: 'cancellation')]
#[Filter('audience', reads: 'whoCanCome')]
#[Filter('from', reads: 'startsAt')]
#[Filter('until', reads: 'startsAt')]
#[Filter('datePreset', reads: 'startsAt')]
#[Filter('categoryId', reads: 'categories')]
#[Filter('type')]
#[Filter('programId', reads: 'program')]
#[Filter('areaId', reads: 'place')]
#[Filter('instructorId', reads: 'instructors')]
#[Filter('firstOfRunId')]
#[Filter('needsTeacher', reads: 'instructors')]
#[Filter('free', reads: 'pricingLevels')]
#[Filter('registration')]
#[Filter('coming', reads: 'startsAt')]
#[Filter('mine', reads: 'yours')]
#[DayRange(from: 'from', to: 'until', preset: 'datePreset', moments: false)]
final class ListSessionsRequest extends ApiRequest
{
    use PagedRequest;
    use SessionListFields;

    /**
     * The span, the filters, then the page.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [...$this->listRules(), ...$this->pageRules()];
    }
}
