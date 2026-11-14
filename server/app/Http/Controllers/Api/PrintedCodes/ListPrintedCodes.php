<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\PrintedCodes;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\PrintedCodes\PrintedCode;
use App\Models\People\Person;
use App\Models\PrintedCodes\PrintedCode as PrintedCodeRecord;
use App\Services\PrintedCodes\PrintedCodes;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List a person's printed codes (docs/design.md ACC-4, D195): each one's label, when it was made and, for
 * one revoked, when, the newest first and revoked ones included. Never a code itself, which is shown only
 * when it is made. A person the caller may not see is answered not found, exactly as an id that names
 * nobody (R129).
 */
final readonly class ListPrintedCodes
{
    /**
     * @param  PrintedCodes  $codes  The codes.
     */
    public function __construct(private PrintedCodes $codes) {}

    /**
     * One page of the person's codes.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  Person  $personId  The person the path named.
     * @return Page<PrintedCode>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, Person $personId): Page|Refusal
    {
        $page = $this->codes->page($personId, $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new Page(array_map(static fn (PrintedCodeRecord $code): PrintedCode => PrintedCode::of($code), $page->items), $page->nextCursor);
    }
}
