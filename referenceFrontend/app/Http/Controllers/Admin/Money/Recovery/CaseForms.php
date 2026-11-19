<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Recovery;

use App\Support\Admin\FormInput;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Request;

/**
 * Where a form of a recovery case goes back to (docs/design.md PAY-26, PAY-35): the case's page, or the
 * payments board's Open view where the form was opened from a row of the board and says so in its field
 * `return`.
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
     * @param  UrlGenerator  $urls  The case's page.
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
     * Where the browser goes once the form is done: the board's Open view, or the case's page.
     *
     * @param  Request  $request  The form.
     * @param  string  $recoveryCaseId  The case's id.
     */
    public function doneTo(Request $request, string $recoveryCaseId): string
    {
        return self::fromBoard($request)
            ? $this->board->openAddress()
            : $this->urls->route('admin.recoveryCases.show', ['recoveryCaseId' => $recoveryCaseId]);
    }
}
