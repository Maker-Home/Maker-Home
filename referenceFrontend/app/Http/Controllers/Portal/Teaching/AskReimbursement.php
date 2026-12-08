<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\ApiClient\ApiClient;
use App\ApiClient\CreateReimbursementRequestRequest;
use App\ApiClient\CreateReimbursementRequestRequestAmount;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Http\Controllers\Admin\Money\MoneyForms;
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
 * `POST /portal/teaching/{eventId}/reimbursements`: Send request, from Ask for a reimbursement
 * ({@see ShowAskReimbursement}, `createReimbursementRequest`, docs/design.md INS-9): the amount, read in the
 * currency the form carries, what it was for, and the receipt's pictures, one to three, each passed on as it
 * arrived in base64, with the key the form carries, so a second press asks once (API-4). An amount that cannot be
 * read, no words, or no picture is marked and nothing is sent. The card comes back and says "Request sent" once,
 * redrawing the person's requests ({@see ShowTeachingCard::REIMBURSEMENTS}). A refusal goes back to the form in
 * the server's words, a fault of a receipt beside the field it was chosen in, what was typed kept and the pictures
 * asked for again.
 */
final readonly class AskReimbursement
{
    /** The form's name. */
    public const string FORM = 'askReimbursement';

    /** The fields of the receipt's pictures, the first required, by the place each is sent at. */
    public const array RECEIPTS = ['receipt', 'receipt2', 'receipt3'];

    /** What the card says once the request is sent. */
    public const string SENT = 'Request sent';

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  The form's page and the class's card.
     * @param  FileUploads  $uploads  The pictures, as they arrived.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
        private FileUploads $uploads,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form's request, with the pictures.
     * @param  string  $eventId  The class.
     */
    public function __invoke(Request $request, string $eventId): RedirectResponse
    {
        $backTo = $this->urls->route('portal.teaching.reimbursements.new', ['eventId' => $eventId]);
        $currency = MoneyForms::currency($request);
        $typed = FormInput::filled($request, 'amount');
        $amount = $typed === null ? null : MoneyAmount::minorUnits($typed, $currency);
        $description = FormInput::text($request, 'description');
        $faults = [];
        $receipts = [];
        $sentFrom = [];
        foreach (self::RECEIPTS as $place => $field) {
            $file = $request->files->get($field);
            $request->files->remove($field);
            $upload = $this->uploads->read($file, 'Take a picture of the receipt, or choose one.');
            if ($upload->fault !== null && ($place === 0 || $upload->chosen)) {
                $faults[$field] = $upload->fault;
            } elseif ($upload->fault === null) {
                $receipts[] = base64_encode($upload->bytes);
                $sentFrom[] = $field;
            }
        }
        if ($amount === null || $amount < 1) {
            $faults['amount'] = 'Enter the amount you paid, such as 42.50.';
        }
        if ($description === '') {
            $faults['description'] = 'Say what it was for.';
        }
        if ($faults !== [] || $amount === null) {
            return $this->outcome->refusedShown($request, new ShownRefusal(RefusalCode::Malformed->value, MoneyForms::NOT_SENT, $faults), self::FORM, $backTo, notKept: self::RECEIPTS);
        }
        $asked = $this->api->createReimbursementRequest($eventId, new CreateReimbursementRequestRequest(new CreateReimbursementRequestRequestAmount($amount, $currency), $description, $receipts), FormInput::text($request, IdempotencyKeys::FIELD));
        if ($asked instanceof Refusal && self::namesReceipts($asked)) {
            return $this->outcome->refusedShown($request, self::besideTheirFields(ShownRefusal::of($asked), $sentFrom), self::FORM, $backTo, notKept: self::RECEIPTS);
        }
        if ($asked instanceof Refusal) {
            return $this->outcome->refused($request, $asked, 'createReimbursementRequest', self::FORM, $backTo, notKept: self::RECEIPTS);
        }

        return $this->outcome->done($request, $this->urls->route('portal.teaching.class', ['eventId' => $eventId]), self::SENT);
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
