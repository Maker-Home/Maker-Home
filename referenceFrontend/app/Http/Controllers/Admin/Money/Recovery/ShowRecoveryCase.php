<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Recovery;

use App\ApiClient\ApiPool;
use App\ApiClient\InvoiceLineType;
use App\ApiClient\RecoveryCaseDetail;
use App\ApiClient\RecoveryCaseInclude;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Money\Billing\PayerBillingReader;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\Money\OrganizationDays;
use App\Support\Admin\BillingWords;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\Lists\Stepping;
use App\Support\Admin\RecordTags;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/recovery-cases/{recoveryCaseId}`: one case of a failed payment (PAY-21 to PAY-26, PAY-35,
 * readRecoveryCase): the payer, what it is for, what it still owes, the days
 * overdue from the day it was due, why the charge failed, where it stands, its hold, its next step, the
 * retries done, each a charge with where it stands and why it failed, and the next one to come, and each
 * invoice line it is about. Beside it, the messages sent to the payer with whether the case's link was
 * opened, and the notes the admins wrote, each a contact or not, with Add note, which opens the form that
 * adds one in the modal ({@see ShowAddRecoveryCaseNote}). An open case offers Log a contact
 * ({@see ShowLogContact}), Send a reminder ({@see SendRecoveryCaseReminder}), Hold
 * ({@see ShowHoldRecoveryCase}) or Release ({@see ReleaseRecoveryCase}), for a membership's case Extend
 * grace ({@see ShowExtendGrace}), and Close ({@see ShowCloseRecoveryCase}); a membership's case shows the
 * last day of its grace, with the extension that stands and Remove extension ({@see ClearGraceExtension}).
 * These and Add note are drawn disabled for a person who may not work cases, and Extend grace also where the
 * case says the membership is not past its last paid day, since the API extends grace only while a
 * membership is in grace. The case comes with its messages and notes; a later page of either
 * (`messagesCursor`, `notesCursor`) is read by its own list, and its refusal costs that card alone.
 *
 * The case has no field of its own, so its page stands under the record head with no Save: Log a contact
 * stands where Save would, and More holds the other acts. Opened from the payments board, whose address its
 * link carries ({@see RecoveryCaseList}), it steps through the board as filtered (readRecoveryCaseNeighbors).
 * Opened from another page of the admin screens, as the payer's page, Back alone leads there, its address
 * kept ({@see OpenedFrom}), to the Billing tab where that is the payer's page; opened any other way, Back
 * alone leads to the Billing tab of the payer's page.
 */
final readonly class ShowRecoveryCase
{
    /** Each include's cursor in the address. */
    public const array CURSORS = ['messages' => 'messagesCursor', 'notes' => 'notesCursor', 'lines' => 'linesCursor', 'charges' => 'chargesCursor'];

    /** The form that adds a note on the page, as its refusal names it. */
    public const string NOTE_FORM = 'addNote';

    /** The reminder's form on the page. */
    public const string REMINDER_FORM = 'sendReminder';

    /** The release's form on the page. */
    public const string RELEASE_FORM = 'releaseHold';

    /** The form on the page that removes an extension of the membership's grace. */
    public const string CLEAR_EXTENSION_FORM = 'clearGraceExtension';

    /** The parts a press or a modal of the head redraws (public/assets/parts.js): every part, the head first. */
    public const string HEAD = 'caseHead caseActs caseSummary messagesList notesList';

    /** The parts the note's form redraws: every part, the notes first. */
    public const string NOTES = 'notesList caseHead caseActs caseSummary messagesList';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  OrganizationDays  $days  Today.
     * @param  IdempotencyKeys  $keys  The keys the note and the reminder carry.
     * @param  AdminResponses  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     * @param  Stepping  $stepping  The way to step through the board the page was opened from.
     * @param  UrlGenerator  $urls  The payer's page, for Back alone.
     */
    public function __construct(
        private ApiPool $pool,
        private CurrentPerson $access,
        private OrganizationDays $days,
        private IdempotencyKeys $keys,
        private AdminResponses $pages,
        private Factory $views,
        private Stepping $stepping,
        private UrlGenerator $urls,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the includes' cursors and the address it was opened from in its query.
     * @param  string  $recoveryCaseId  The case's id, from the path.
     */
    public function __invoke(Request $request, string $recoveryCaseId): Response|RedirectResponse
    {
        $opened = OpenedFrom::redirect($request);
        if ($opened !== null) {
            return $opened;
        }
        $this->access->token();
        $case = $this->pool->readRecoveryCase($recoveryCaseId, implode(',', [RecoveryCaseInclude::Messages->value, RecoveryCaseInclude::Notes->value, RecoveryCaseInclude::Lines->value, RecoveryCaseInclude::Charges->value]))->answer();
        if ($case instanceof Refusal) {
            return $this->pages->refusedPage($case, 'readRecoveryCase', 'Recovery case');
        }
        $cursors = [];
        foreach (self::CURSORS as $include => $name) {
            $cursors[$include] = FormInput::query($request, $name);
        }
        $messages = $case->included?->messages;
        if ($messages !== null && $cursors['messages'] !== null) {
            $page = $this->pool->listRecoveryCaseMessages($recoveryCaseId, $cursors['messages'], returnTotalSize: true)->answer();
            $messages = $page instanceof Refusal ? ShownRefusal::of($page) : $page;
        }
        $notes = $case->included?->notes;
        if ($notes !== null && $cursors['notes'] !== null) {
            $page = $this->pool->listRecoveryCaseNotes($recoveryCaseId, $cursors['notes'], returnTotalSize: true)->answer();
            $notes = $page instanceof Refusal ? ShownRefusal::of($page) : $page;
        }
        $lines = $case->included?->lines;
        if ($lines !== null && $cursors['lines'] !== null) {
            $page = $this->pool->listRecoveryCaseLines($recoveryCaseId, $cursors['lines'], returnTotalSize: true)->answer();
            $lines = $page instanceof Refusal ? ShownRefusal::of($page) : $page;
        }
        $charges = $case->included?->charges;
        if ($charges !== null && $cursors['charges'] !== null) {
            $page = $this->pool->listRecoveryCaseCharges($recoveryCaseId, $cursors['charges'], returnTotalSize: true)->answer();
            $charges = $page instanceof Refusal ? ShownRefusal::of($page) : $page;
        }
        $open = BillingWords::caseIsOpen($case->state);
        // The membership is read for its version tag, which Remove extension carries, only where that press is
        // drawn and the person may read it; otherwise the press carries none, and the server asks none.
        $membership = $case->type === InvoiceLineType::MembershipTerm && $case->graceExtension !== null && $this->access->mayCall('readMembership')
            ? $this->pool->readMembership($case->forId)->answer() : null;

        $reminderKey = $open && $case->hold === null ? $this->keys->forForm($request, self::REMINDER_FORM) : null;

        return new Response($this->views->make('admin.money.recovery.show', [
            'case' => $case,
            'steps' => $this->stepping->steps($request, RecoveryCaseList::ROUTE, RecoveryCaseList::OPERATION, $recoveryCaseId, 'admin.recoveryCases.show', 'recoveryCaseId')
                ?? PayerBillingReader::toBilling(OpenedFrom::backAlone($request, $this->urls->route('admin.people.show', ['personId' => $case->payer->id]), $case->payer->name)),
            'kept' => OpenedFrom::kept($request),
            // Where a press's box is drawn, its refusal is drawn in it, opened again; elsewhere as a notice under the head.
            'boxDrawn' => [
                self::REMINDER_FORM => $reminderKey !== null && $this->access->mayCall('sendRecoveryCaseReminder'),
                self::RELEASE_FORM => $open && $case->hold !== null && $this->access->mayCall('releaseRecoveryCase'),
            ],
            'messages' => $messages,
            'notes' => $notes,
            'lines' => $lines,
            'charges' => $charges,
            'cursors' => $cursors,
            'today' => $this->days->today(),
            'mayExtendGrace' => $this->access->mayCall('setGraceExtension'),
            'membershipTag' => RecordTags::forForm($request, self::CLEAR_EXTENSION_FORM, $membership === null || $membership instanceof Refusal ? null : $membership->etag),
            'reminderKey' => $reminderKey,
        ])->render());
    }

    /**
     * The case's address with the includes' cursors as given, one of them changed, and the place it was opened
     * from kept.
     *
     * @param  RecoveryCaseDetail  $case  The case.
     * @param  array<string, ?string>  $cursors  Each include's cursor now.
     * @param  string  $include  The include whose page changes.
     * @param  ?string  $cursor  Its cursor; null for its first page.
     * @param  array<string, string>  $kept  The place the page was opened from, which its way back keeps ({@see OpenedFrom::kept()}).
     * @return array<string, string>
     */
    public static function pageQuery(RecoveryCaseDetail $case, array $cursors, string $include, ?string $cursor, array $kept = []): array
    {
        $query = ['recoveryCaseId' => $case->id, ...$kept];
        foreach (self::CURSORS as $part => $name) {
            $value = $part === $include ? $cursor : ($cursors[$part] ?? null);
            if ($value !== null) {
                $query[$name] = $value;
            }
        }

        return $query;
    }
}
