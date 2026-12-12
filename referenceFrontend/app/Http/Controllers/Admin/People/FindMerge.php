<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\Enums\PageReason;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\RespondsWith;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/people/{personId}/merges/find`, and the same by POST, which the box's script asks as a person types: Merge records (docs/design.md MEM-14): a search of the roll
 * ({@see PersonSearch}) whose every person found has Review, which opens the page that compares the two
 * records and merges the one found into this one ({@see ShowMerge}).
 */
#[RespondsWith(PageReason::ScriptCall)]
final readonly class FindMerge
{
    /** What each person found offers. */
    public const string ACT = 'merge';

    /**
     * @param  PersonSearch  $search  The search.
     * @param  CurrentPerson  $access  Who is calling, read first.
     */
    public function __construct(private PersonSearch $search, private CurrentPerson $access) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the words and the cursor in its query, or the words in its body for a POST.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): Response
    {
        $this->access->token();

        return $this->search->page($request, $personId, 'Merge records', 'admin.people.merges.find', self::ACT);
    }
}
