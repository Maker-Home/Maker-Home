<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Hardware;

use App\Http\Requests\Hardware\ListHardwareRequest;
use App\Http\Resources\Hardware\HardwareList;
use App\Services\Hardware\HardwareAnswers;
use App\Services\Hardware\HardwareService;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * List the hardware (docs/design.md D38, INT-14): every piece the organization has attached or placed, by
 * name, retired ones included, each with where it stands, its heartbeat, what it shows and its
 * demonstration. The Hardware page reads it when it opens and again every few seconds while it is open.
 */
final readonly class ListHardware
{
    /**
     * @param  HardwareService  $hardware  The hardware.
     * @param  HardwareAnswers  $answers  The answer for each piece.
     */
    public function __construct(
        private HardwareService $hardware,
        private HardwareAnswers $answers,
    ) {}

    /**
     * One page of the hardware.
     *
     * @param  ListHardwareRequest  $request  The filters and the page.
     * @return HardwareList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(ListHardwareRequest $request): HardwareList|Refusal
    {
        $page = $this->hardware->page($request->page(), $request->kind(), $request->state(), $request->quiet());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new HardwareList($this->answers->of($page->items, Caller::of($request)), $page->nextCursor);
    }
}
