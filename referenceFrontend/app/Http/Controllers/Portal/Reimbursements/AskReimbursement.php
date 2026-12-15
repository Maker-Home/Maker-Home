<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Reimbursements;

use App\ApiClient\ApiClient;
use App\ApiClient\CreateReimbursementRequestRequest;
use App\ApiClient\CreateReimbursementRequestRequestAmount;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\ReimbursementMethod;
use App\Http\Controllers\Admin\Money\MoneyForms;
use App\Http\Controllers\Portal\Payments\ShowPayments;
use App\Http\Controllers\Portal\Teaching\ShowTeachingCard;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\MoneyAmount;
use App\Support\Api\ShownRefusal;
use App\Support\Kit\FileUploads;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /portal/payments/reimbursements`, from Billing, and `POST /portal/teaching/{sessionId}/reimbursements`, from
 * a class's card: Send request, from Ask for a reimbursement ({@see ShowAskReimbursement},
 * `createReimbursementRequest`, docs/design.md PAY-74): for the person signed in, the amount, read in the currency
 * the form carries, what it was for, the way, Paid out or Credit, the class where it is asked on one, and the
 * receipt's pictures, one to three, the rows of the form's one picture field that takes several, each passed on
 * as it arrived in base64, in the rows' order, with the key the form carries, so a second press asks once (API-4).
 * A press of + Add a picture or Remove with script off draws the form again with one row more or one row less and
 * sends nothing ({@see FormOutcome::rowsChanged()}). An amount that cannot be read, no words, no way, no picture
 * at all or a picture that cannot be read is marked, beside its row, and nothing is sent. The page it was asked from comes back and says "Request sent" once, redrawing the person's
 * requests ({@see ShowPayments::REIMBURSEMENTS}, {@see ShowTeachingCard::REIMBURSEMENTS}). A refusal goes back to
 * the form in the server's words, a fault of a receipt beside the row it was chosen in, what was typed and the
 * rows kept and the pictures asked for again.
 */
final readonly class AskReimbursement
{
    /** The form's name. */
    public const string FORM = 'askReimbursement';

    /** The field of the receipt's pictures, one picture field that takes several, each row's sent as `receipts[<place>][picture]`. */
    public const string RECEIPTS = 'receipts';

    /** The most pictures of a receipt a request takes, the API's own (PictureLimitsAgreeTest holds them alike). */
    public const int MOST_RECEIPTS = 3;

    /** What the page says once the request is sent. */
    public const string SENT = 'Request sent';

    /** The field of the way it is paid back. */
    public const string METHOD = 'method';

    /**
     * @param  CurrentPerson  $access  Who asks, for themselves.
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  The form's page, Billing and the class's card.
     * @param  FileUploads  $uploads  The pictures, as they arrived.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
        private FileUploads $uploads,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form's request, with the pictures.
     * @param  ?string  $sessionId  The class it is asked on, from a card's path; null from Billing.
     */
    public function __invoke(Request $request, ?string $sessionId = null): RedirectResponse
    {
        $backTo = $sessionId === null ? $this->urls->route('portal.payments.reimbursements.new') : $this->urls->route('portal.teaching.reimbursements.new', ['sessionId' => $sessionId]);
        $rows = $this->outcome->rowsChanged($request, self::FORM, $backTo);
        if ($rows !== null) {
            return $rows;
        }
        $page = $sessionId === null ? $this->urls->route('portal.payments') : $this->urls->route('portal.teaching.session', ['sessionId' => $sessionId]);
        $method = ReimbursementMethod::tryFrom(FormInput::text($request, self::METHOD));
        $currency = MoneyForms::currency($request);
        $typed = FormInput::filled($request, 'amount');
        $amount = $typed === null ? null : MoneyAmount::minorUnits($typed, $currency);
        $description = FormInput::text($request, 'description');
        $faults = [];
        $receipts = [];
        $sentFrom = [];
        $files = $request->files->get(self::RECEIPTS);
        $files = is_array($files) ? $files : [];
        $request->files->remove(self::RECEIPTS);
        $kept = $request->input(self::RECEIPTS);
        $places = self::places(is_array($kept) ? $kept : [], $files);
        $notKept = array_map(static fn (int $place): string => self::RECEIPTS.'.'.$place.'.picture', $places);
        $noneChosen = 'Take a picture of the receipt, or choose one.';
        foreach ($places as $place) {
            $row = $files[$place] ?? null;
            $upload = $this->uploads->read(is_array($row) ? ($row['picture'] ?? null) : null, $noneChosen);
            if ($upload->fault !== null && $upload->chosen) {
                $faults[self::RECEIPTS.'.'.$place.'.picture'] = $upload->fault;
            } elseif ($upload->fault === null) {
                $receipts[] = base64_encode($upload->bytes);
                $sentFrom[] = self::RECEIPTS.'.'.$place.'.picture';
            }
        }
        if ($receipts === [] && $faults === []) {
            $faults[self::RECEIPTS.'.'.$places[0].'.picture'] = $noneChosen;
        }
        if ($amount === null || $amount < 1) {
            $faults['amount'] = 'Enter the amount you paid, such as 42.50.';
        }
        if ($description === '') {
            $faults['description'] = 'Say what it was for.';
        }
        if ($method === null) {
            $faults[self::METHOD] = 'Choose Paid out or Credit.';
        }
        $personId = $this->access->id();
        if ($faults !== [] || $amount === null || $method === null || $personId === null) {
            return $this->outcome->refusedShown($request, new ShownRefusal(RefusalCode::InvalidArgument->value, MoneyForms::NOT_SENT, $faults), self::FORM, $backTo, notKept: $notKept);
        }
        $asked = $this->api->createReimbursementRequest($personId, new CreateReimbursementRequestRequest(new CreateReimbursementRequestRequestAmount($amount, $currency), $description, $method, $receipts, $sessionId ?? Omitted::Field), FormInput::text($request, IdempotencyKeys::FIELD));
        if ($asked instanceof Refusal && self::namesReceipts($asked)) {
            return $this->outcome->refusedShown($request, self::besideTheirFields(ShownRefusal::of($asked), $sentFrom), self::FORM, $backTo, notKept: $notKept);
        }
        if ($asked instanceof Refusal) {
            return $this->outcome->refused($request, $asked, 'createReimbursementRequest', self::FORM, $backTo, notKept: $notKept);
        }

        return $this->outcome->done($request, $page, self::SENT);
    }

    /**
     * The places of the receipt's rows, in the order drawn: each row the form sent, by its field that keeps the
     * row or by its picture, and the first place where it sent none.
     *
     * @param  array<array-key, mixed>  $kept  The rows' fields as the form sent them, by place.
     * @param  array<array-key, mixed>  $files  The rows' pictures, by place.
     * @return non-empty-list<int>
     */
    private static function places(array $kept, array $files): array
    {
        $places = [];
        foreach ([...array_keys($kept), ...array_keys($files)] as $place) {
            if (is_int($place) || ctype_digit($place)) {
                $places[(int) $place] = (int) $place;
            }
        }
        ksort($places);

        return $places === [] ? [0] : array_values($places);
    }

    /**
     * Whether a refusal names a receipt, by its place among the receipts sent.
     *
     * @param  Refusal  $refusal  The API's refusal.
     */
    private static function namesReceipts(Refusal $refusal): bool
    {
        foreach (array_keys($refusal->error->fields) as $field) {
            if (str_starts_with((string) $field, 'receiptsBase64.')) {
                return true;
            }
        }

        return false;
    }

    /**
     * A refusal whose fault of a receipt, named by its place among the receipts sent, is put beside the field the
     * receipt was chosen in, since a field left empty sends nothing and the places close up.
     *
     * @param  ShownRefusal  $refusal  The refusal.
     * @param  list<string>  $sentFrom  The field each receipt sent was chosen in, in the order sent.
     */
    private static function besideTheirFields(ShownRefusal $refusal, array $sentFrom): ShownRefusal
    {
        $fields = [];
        foreach ($refusal->fields as $field => $words) {
            $place = str_starts_with($field, 'receiptsBase64.') ? substr($field, strlen('receiptsBase64.')) : null;
            $fields[$place !== null && ctype_digit($place) && isset($sentFrom[(int) $place]) ? $sentFrom[(int) $place] : $field] = $words;
        }

        return new ShownRefusal($refusal->code, $refusal->message, $fields, $refusal->permission);
    }
}
