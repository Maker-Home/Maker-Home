<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching\Practice;

use App\Enums\PageReason;
use App\Http\Controllers\Tours\KeepTourTaken;
use App\Services\Tours\ToursTaken;
use App\Support\Admin\RespondsWith;
use Illuminate\Http\Response;

/**
 * `POST /tours/practiceDone`: keep, with the signed-in person, that they did the practice class
 * (docs/design.md POR-21, API-27). The script of the page of classes (public/assets/portal/practice.js) sends
 * it, with no body, where the page says practice attendance was just submitted, and once where the
 * browser's own note says done and the person's app data does not. It sends `changeAppData` naming that
 * one key alone ({@see ToursTaken::keepPracticeDone()}), and answers nothing the page needs: 204 where
 * the server kept it, and otherwise a status that says it did not, the browser's note then standing in
 * its place.
 */
#[RespondsWith(PageReason::ScriptCall)]
final readonly class KeepPracticeDone
{
    /**
     * @param  ToursTaken  $tours  The person's tours taken and practice class done, as the frontend keeps them.
     */
    public function __construct(
        private ToursTaken $tours,
    ) {}

    /**
     * Keep the practice class as done.
     */
    public function __invoke(): Response
    {
        return KeepTourTaken::respond($this->tours->keepPracticeDone() ? 204 : 502);
    }
}
