<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kit;

use App\Enums\ScanTone;
use App\Services\Admin\FormOutcome;
use App\Services\Sessions\EarlyCheckIns;
use App\Services\Sessions\RosterActions;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /components/roster/scan`: a code sent by the live scan panel of the roster's parts
 * (ShowRosterParts). It answers as the teaching card does to a code accepted, "Sample Person is checked
 * in.", for any text but one that begins {@see self::EARLY}, which it answers as the card answers a scan
 * too early, with Check in under it (EVT-9); and to that Check in, the confirmation with no code, as the
 * card does, by asking for the code again. Each is kept for the next page as the card keeps its answer,
 * and the browser is sent back to the page. It keeps no code and calls nothing. It is served where
 * the component page is, and nowhere else (routes/web/kit.php).
 */
final readonly class SendScanSample
{
    /** The answer to every code. */
    public const string ANSWER = 'Sample Person is checked in.';

    /** How a sample code answered as a scan too early begins. */
    public const string EARLY = 'MHP1.early';

    /** The answer to a sample code too early, in the words the server gives. */
    public const string EARLY_ANSWER = 'This class starts Friday, December 4 at 6:00 pm. Check in anyway?';

    /**
     * @param  FormOutcome  $outcome  Where the answer is kept for the next page.
     * @param  UrlGenerator  $urls  The roster's parts.
     */
    public function __construct(
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Keep the answer and send the browser back to the page.
     *
     * @param  Request  $request  The form: a code, or the confirmation of a scan too early.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $code = FormInput::text($request, RosterActions::CREDENTIAL);
        $answer = match (true) {
            $code === '' && EarlyCheckIns::confirming($request) => ['answer' => RosterActions::SCAN_AGAIN, 'tone' => ScanTone::Warning->value],
            str_starts_with($code, self::EARLY) => ['answer' => self::EARLY_ANSWER, 'tone' => ScanTone::Warning->value, 'tooEarly' => '1'],
            default => ['answer' => self::ANSWER, 'tone' => ScanTone::Accepted->value],
        };
        $this->outcome->keep(RosterActions::SCANNED, $answer);

        return $this->outcome->shown($request, $this->urls->route('kit.roster'), 'scanParts');
    }
}
