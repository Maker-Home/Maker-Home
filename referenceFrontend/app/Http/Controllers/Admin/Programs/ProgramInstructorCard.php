<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Programs;

use App\ApiClient\ApiPool;
use App\ApiClient\PendingCall;
use App\ApiClient\ProgramInstructorList;
use App\ApiClient\Refusal;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\RefererPage;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Request;

/**
 * What the Instructors card of a program's page draws (docs/design.md CERT-11, listProgramInstructors): a
 * page of the program's instructors, by name, each active for the program or not, or the list's refusal as
 * the page shows it. The page draws each control whether or not the admin may make its call, and disabled
 * where they may not: Add an instructor `addProgramInstructor`, Pause teaching and Resume teaching
 * `changeProgramInstructor`, Remove `removeProgramInstructor`. A name is a link to the person's page
 * where the admin may call `readPerson` (`links`), and plain words otherwise.
 */
final readonly class ProgramInstructorCard
{
    /** The query's name of the list's cursor. */
    public const string CURSOR = 'instructors';

    /** The name a refusal of a row's Pause teaching, Resume teaching or Remove carries, which the card draws inside itself. */
    public const string FORM = 'programInstructor';

    /**
     * Where a refused row's press goes back to: the program's page as the press was made on it, with the
     * Referer's query, so a later page of the instructors stays that page; the bare page where the press
     * came from anywhere else ({@see RefererPage}).
     *
     * @param  Request  $request  The press.
     * @param  string  $page  The program's page.
     */
    public static function backTo(Request $request, string $page): string
    {
        return RefererPage::at($request, $page) ?? $page;
    }

    /** How many instructors a page of the card shows. */
    private const int PAGE = 50;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  RefusalsForPeople  $refusals  The list's refusal, as the page shows it.
     * @param  UrlGenerator  $urls  Each instructor's page.
     */
    public function __construct(
        private ApiPool $pool,
        private CurrentPerson $access,
        private RefusalsForPeople $refusals,
        private UrlGenerator $urls,
    ) {}

    /**
     * The page of the program's instructors, added to the request's pool, as {@see of()} reads it.
     *
     * @param  string  $programId  The program's id.
     * @param  ?string  $cursor  The cursor of the page asked for; null for the first.
     * @return PendingCall<ProgramInstructorList>
     */
    public function ask(string $programId, ?string $cursor): PendingCall
    {
        return $this->pool->listProgramInstructors($programId, $cursor, self::PAGE, returnTotalSize: true);
    }

    /**
     * The card's facts.
     *
     * @param  string  $programId  The program's id.
     * @param  ?string  $cursor  The cursor of the page asked for; null for the first.
     * @param  ?PendingCall<ProgramInstructorList>  $asked  The page, asked with the same arguments ({@see ask()}); null to read it here.
     * @return array{list: ProgramInstructorList|ShownRefusal, links: array<string, string>}
     */
    public function of(string $programId, ?string $cursor, ?PendingCall $asked = null): array
    {
        $listed = ($asked ?? $this->ask($programId, $cursor))->answer();
        $links = [];
        foreach ($listed instanceof Refusal ? [] : $listed->items as $row) {
            if ($this->access->mayOpenPerson($row->person->id)) {
                $links[$row->person->id] = $this->urls->route('admin.people.show', ['personId' => $row->person->id]);
            }
        }

        return [
            'list' => $listed instanceof Refusal ? $this->refusals->forPerson($listed, 'listProgramInstructors') : $listed,
            'links' => $links,
        ];
    }
}
