<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Recovery;

use App\ApiClient\ApiClient;
use App\ApiClient\InvoiceLineType;
use App\ApiClient\RecoveryCaseDetail;
use App\ApiClient\RecoveryCaseInclude;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\Money\OrganizationDays;
use App\Support\Admin\BillingWords;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RecordTags;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/recoveryCases/{recoveryCaseId}`: one case of a failed payment (docs/design.md PAY-21 to
 * PAY-26, PAY-35, R647, R172, readRecoveryCase): the payer, what it is for, what it still owes, the days
 * overdue from the day it was due, why the charge failed, where it stands, its hold, its next step, the
 * retries done, each a charge with where it stands and why it failed, and the next one to come, and each
 * invoice line it is about. Beside it, the messages sent to the payer with whether the case's link was
 * opened, and the notes the admins wrote, each a contact or not, with the form that adds one. An open
 * case offers Log a contact ({@see ShowLogContact}), Send a reminder ({@see SendRecoveryCaseReminder}),
 * Hold ({@see ShowHoldRecoveryCase}) or Release ({@see ReleaseRecoveryCase}), for a membership's case
 * Extend grace ({@see ShowExtendGrace}), and Close ({@see ShowCloseRecoveryCase}); a membership's case
 * shows the last day of its grace, with the extension that stands and Remove extension
 * ({@see ClearGraceExtension}). These and the note's form are drawn disabled for a person who may not
 * work cases, and Extend grace also where the case says the membership is not past its last paid day,
 * since the API extends grace only while a membership is in grace. It reads the case once with its
 * messages and notes; a later page of either (`messagesCursor`, `notesCursor`) is read by its own list.
 */
final readonly class ShowRecoveryCase
{
    /** Each include's cursor in the address. */
    public const array CURSORS = ['messages' => 'messagesCursor', 'notes' => 'notesCursor'];

    /** The form that adds a note on the page, as its refusal names it. */
    public const string NOTE_FORM = 'addNote';

    /** The reminder's form on the page. */
    public const string REMINDER_FORM = 'sendReminder';

    /** The release's form on the page. */
    public const string RELEASE_FORM = 'releaseHold';

    /** The form on the page that removes an extension of the membership's grace. */
    public const string CLEAR_EXTENSION_FORM = 'clearGraceExtension';

    /** The parts a press or a modal of the head redraws (public/assets/parts.js): every part, the head first. */
    public const string HEAD = 'caseHead caseSummary messagesList notesList';

    /** The parts the note's form redraws: every part, the notes first. */
    public const string NOTES = 'notesList caseHead caseSummary messagesList';

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  OrganizationDays  $days  Today.
     * @param  IdempotencyKeys  $keys  The keys the note and the reminder carry.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private OrganizationDays $days,
        private IdempotencyKeys $keys,
        private AdminAnswers $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the includes' cursors in its query.
     * @param  string  $recoveryCaseId  The case's id, from the path.
     */
    public function __invoke(Request $request, string $recoveryCaseId): Response
    {
        $case = $this->api->readRecoveryCase($recoveryCaseId, RecoveryCaseInclude::Messages->value.','.RecoveryCaseInclude::Notes->value);
        if ($case instanceof Refusal) {
            return $this->pages->refusedPage($case, 'readRecoveryCase', 'Recovery case');
        }
        $cursors = [];
        foreach (self::CURSORS as $include => $name) {
            $cursors[$include] = FormInput::query($request, $name);
        }
        $messages = $case->included?->messages;
        if ($messages !== null && $cursors['messages'] !== null) {
            $page = $this->api->listRecoveryCaseMessages($recoveryCaseId, $cursors['messages'], returnTotalSize: true);
            $messages = $page instanceof Refusal ? ShownRefusal::of($page) : $page;
        }
        $notes = $case->included?->notes;
        if ($notes !== null && $cursors['notes'] !== null) {
            $page = $this->api->listRecoveryCaseNotes($recoveryCaseId, $cursors['notes'], returnTotalSize: true);
            $notes = $page instanceof Refusal ? ShownRefusal::of($page) : $page;
        }
        $open = BillingWords::caseIsOpen($case->standing);
        // The membership is read for its version tag, which Remove extension carries, only where that press is
        // drawn and the person may read it; otherwise the press carries none, and the server asks none.
        $membership = $case->type === InvoiceLineType::MembershipTerm && $case->graceExtension !== null && $this->access->mayCall('readMembership')
            ? $this->api->readMembership($case->forId) : null;

        return new Response($this->views->make('admin.money.recovery.show', [
            'case' => $case,
            'messages' => $messages,
            'notes' => $notes,
            'cursors' => $cursors,
            'today' => $this->days->today(),
            'mayExtendGrace' => $this->access->mayCall('extendGrace'),
            'mayAddNote' => $this->access->mayCall('addRecoveryCaseNote'),
            'membershipTag' => RecordTags::forForm($request, self::CLEAR_EXTENSION_FORM, $membership === null || $membership instanceof Refusal ? null : $membership->etag),
            'noteKey' => $notes !== null ? $this->keys->forForm($request, self::NOTE_FORM) : null,
            'reminderKey' => $open && $case->hold === null ? $this->keys->forForm($request, self::REMINDER_FORM) : null,
        ])->render());
    }

    /**
     * The case's address with the includes' cursors as given, one of them changed.
     *
     * @param  RecoveryCaseDetail  $case  The case.
     * @param  array<string, ?string>  $cursors  Each include's cursor now.
     * @param  string  $include  The include whose page changes.
     * @param  ?string  $cursor  Its cursor; null for its first page.
     * @return array<string, string>
     */
    public static function pageQuery(RecoveryCaseDetail $case, array $cursors, string $include, ?string $cursor): array
    {
        $query = ['recoveryCaseId' => $case->id];
        foreach (self::CURSORS as $part => $name) {
            $value = $part === $include ? $cursor : ($cursors[$part] ?? null);
            if ($value !== null) {
                $query[$name] = $value;
            }
        }

        return $query;
    }
}
