<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kit;

use App\Enums\ScanTone;
use App\Services\Admin\AdminFeedback;
use App\Services\Events\RosterActions;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;

/**
 * `POST /components/roster/scan`: a code sent by the live scan panel of the roster's parts
 * (ShowRosterParts). It answers as the teaching card does to a code accepted, "Sample Person is checked
 * in.", for any text, kept for the next page as the card keeps its answer, and sends the browser back
 * to the page. It reads nothing of what was sent, keeps no code and calls nothing. It is served where
 * the component page is, and nowhere else (routes/web/kit.php).
 */
final readonly class SendScanSample
{
    /** The answer to every code. */
    public const string ANSWER = 'Sample Person is checked in.';

    /**
     * @param  AdminFeedback  $feedback  Where the answer is kept for the next page.
     * @param  UrlGenerator  $urls  The roster's parts.
     */
    public function __construct(
        private AdminFeedback $feedback,
        private UrlGenerator $urls,
    ) {}

    /**
     * Keep the answer and send the browser back to the page.
     */
    public function __invoke(): RedirectResponse
    {
        $this->feedback->keep(RosterActions::SCANNED, ['answer' => self::ANSWER, 'tone' => ScanTone::Accepted->value]);

        return new RedirectResponse($this->urls->route('kit.roster'), 303);
    }
}
