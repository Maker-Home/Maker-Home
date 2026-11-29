<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Recovery;

use App\Http\Controllers\Admin\Money\MoneyForms;
use App\Http\Middleware\AnswerModal;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\RefererPage;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Request;

/**
 * Where a form of a recovery case goes back to (docs/design.md PAY-26, PAY-35, ADM-1): the case's page as it
 * was opened, its way back and its stepping kept ({@see casePage()}), or the payments board where the form was opened from a row of the board and says so in its field `return`:
 * the board as the person had it, where the press came from it ({@see MoneyForms::backToList()}), so the
 * press is answered in place there (public/assets/parts.js), and else its Open view. A press sent in
 * place (by public/assets/parts.js or the modal) that does not say which board it came from goes to the
 * case's page instead, a page of its own the script loads whole, with the board as its way back: the Open view
 * stands at the board's own path, so the script would redraw its rows under the bar and the address of the
 * board the person had.
 * The field takes that one word and nothing else, so no form leads the browser to an address it was
 * given.
 */
final readonly class CaseForms
{
    /** The field that says where the form goes back to. */
    public const string RETURN = 'return';

    /** Its one value: the payments board. */
    public const string BOARD = 'board';

    /**
     * @param  UrlGenerator  $urls  The case's page, and the board's.
     * @param  RecoveryCaseList  $board  The board's Open view.
     */
    public function __construct(
        private UrlGenerator $urls,
        private RecoveryCaseList $board,
    ) {}

    /**
     * Whether the form was sent from the payments board.
     *
     * @param  Request  $request  The form.
     */
    public static function fromBoard(Request $request): bool
    {
        return FormInput::text($request, self::RETURN) === self::BOARD;
    }

    /**
     * Where the browser goes once the form is done: the board as the person had it; or, from the board,
     * with no way to tell how the person had it, its Open view for a form sent as a page and the case's
     * page for one sent in place, the board its way back; or the case's page as it was opened.
     *
     * @param  Request  $request  The form.
     * @param  string  $recoveryCaseId  The case's id.
     */
    public function doneTo(Request $request, string $recoveryCaseId): string
    {
        if (! self::fromBoard($request)) {
            return $this->casePage($request, $recoveryCaseId);
        }

        $board = MoneyForms::backToList($request, $this->urls->route(RecoveryCaseList::ROUTE));
        if ($board !== null) {
            return $board;
        }

        return self::sentInPlace($request)
            ? OpenedFrom::on($request, $this->urls->route('admin.recoveryCases.show', ['recoveryCaseId' => $recoveryCaseId]), $this->urls->route(RecoveryCaseList::ROUTE, [], false))
            : $this->board->openAddress();
    }

    /**
     * The case's page a press made on it comes back to: as the press's Referer gives it, its query and so the
     * page it was opened from kept, where the press was made on it; the page's own address otherwise, as for a
     * form drawn as a page of its own.
     *
     * @param  Request  $request  The press.
     * @param  string  $recoveryCaseId  The case's id.
     */
    public function casePage(Request $request, string $recoveryCaseId): string
    {
        $page = $this->urls->route('admin.recoveryCases.show', ['recoveryCaseId' => $recoveryCaseId]);

        return RefererPage::at($request, $page) ?? $page;
    }

    /**
     * Whether the press goes back to the board: from the board, to the board's address it is answered with.
     *
     * @param  Request  $request  The form.
     * @param  string  $doneTo  Where it goes back to ({@see doneTo()}).
     */
    public function backToBoard(Request $request, string $doneTo): bool
    {
        return self::fromBoard($request) && parse_url($doneTo, PHP_URL_PATH) === parse_url($this->urls->route(RecoveryCaseList::ROUTE), PHP_URL_PATH);
    }

    /**
     * Whether the form was sent in place: by public/assets/parts.js, or from the modal.
     *
     * @param  Request  $request  The form.
     */
    private static function sentInPlace(Request $request): bool
    {
        return $request->headers->has(AnswerModal::TARGET_HEADER) || $request->headers->has(AnswerModal::HEADER);
    }
}
