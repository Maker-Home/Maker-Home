<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching\Pay;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\InstructorEarning;
use App\ApiClient\Refusal;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormFaults;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /portal/teaching/pay/earnings/{instructorEarningId}/question`: Ask about this, from a line on Your
 * pay (docs/design.md INS-7), a page of its own that opens in the modal: "Ask the treasurer about this
 * line", the line's class, amount and status, Your question, and Send ({@see AskAboutEarning}). It
 * reads the page of the person's own lines it was opened from (`listPersonInstructorEarnings`, the
 * signed-in person, the kept cursor) and finds the line among them, so the person sees which line they
 * ask about; nothing of the line comes from the address. A line not among them (another person's, or an
 * id that names none), or a read refused, draws the form with nothing of any line, and is answered not
 * found when it is sent, as one that does not exist. It keeps the page of lines and the year it was opened from, so Send goes back to them. A refusal comes
 * back at the top and beside Your question, in the server's words, what was typed kept.
 */
final readonly class ShowAskAboutEarning
{
    /** The page's title. */
    public const string TITLE = 'Ask the treasurer about this line';

    /** The form's name on its page. */
    public const string FORM = 'askAboutEarning';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Who is signed in.
     * @param  UrlGenerator  $urls  Where the form goes, and the way back.
     * @param  Session  $session  What the last sending of the form left.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private UrlGenerator $urls,
        private Session $session,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the page of lines and the year it was opened from.
     * @param  string  $instructorEarningId  The line, from the path.
     */
    public function __invoke(Request $request, string $instructorEarningId): Response
    {
        $kept = self::keptOf($request);
        $line = $this->line($instructorEarningId, $kept[ShowPay::CURSOR] ?? null);

        return new Response($this->views->make('portal.teaching.pay.ask', [
            'title' => self::TITLE,
            'line' => $line,
            'etag' => RecordTags::forForm($request, self::FORM, $line?->etag),
            'form' => self::FORM,
            'kept' => $kept,
            'faults' => FormFaults::fromSession($this->session),
            'action' => $this->urls->route('portal.teaching.pay.question', ['instructorEarningId' => $instructorEarningId]),
            'back' => $this->urls->route('portal.teaching.pay', $kept),
        ])->render());
    }

    /**
     * The line among the signed-in person's own on the page of lines the form was opened from; null where it
     * is not among them, or the read is refused.
     *
     * @param  string  $instructorEarningId  The line, from the path.
     * @param  ?string  $cursor  The page of lines; null for the first.
     */
    private function line(string $instructorEarningId, ?string $cursor): ?InstructorEarning
    {
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return null;
        }
        $listed = $this->api->listPersonInstructorEarnings($token->personId, null, $cursor, ShowPay::PAGE);
        if ($listed instanceof Refusal) {
            return null;
        }

        return array_find($listed->items, static fn (InstructorEarning $line): bool => $line->id === $instructorEarningId);
    }

    /**
     * The page of lines and the year a form was opened from or sends back to, from its query or its form,
     * each left out where it is not given.
     *
     * @param  Request  $request  The request.
     * @return array<string, string>
     */
    public static function keptOf(Request $request): array
    {
        $kept = [];
        foreach ([ShowPay::CURSOR, ShowPay::YEAR_FIELD] as $field) {
            $value = $request->input($field, $request->query($field));
            if (is_string($value) && $value !== '' && preg_match('/^[A-Za-z0-9_\-=.]{1,512}$/', $value) === 1) {
                $kept[$field] = $value;
            }
        }

        return $kept;
    }
}
