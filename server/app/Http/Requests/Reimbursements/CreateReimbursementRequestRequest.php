<?php

declare(strict_types=1);

namespace App\Http\Requests\Reimbursements;

use App\Enums\Reimbursements\ReimbursementMethod;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Ledger\LedgerFields;
use App\Http\Requests\Sessions\SessionFields;
use App\Services\Reimbursements\ReimbursementReceipts;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Files\Base64Files;
use App\Support\Memberships\Money;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The input of asking for a reimbursement (docs/design.md PAY-74, PAY-75): the amount, what it was for, the way
 * it is asked for, the session where it is asked on one, and one to three pictures of the receipt, each a file's
 * bytes in base64.
 */
#[Describes('What is asked, in the organization\'s currency, above nothing.', field: 'amount')]
#[Describes('A count of minor units, above nothing. Nothing is refused with invalidArgument.', field: 'amount.amount')]
#[Describes('An ISO 4217 currency code: the organization\'s, or it is refused with invalidArgument.', field: 'amount.currency')]
#[Describes('What it was for, in one short line.', field: 'description')]
#[Describes('How the person asks to be paid back: paidOut, handed over by check, cash or transfer, or credit on their account. The treasurer may change it at approval.', field: 'method')]
#[Describes('The session it is asked on, which must name the person as an instructor, canceled or not and its attendance submitted or not. Left out for none. A session that is not there or does not name the person is refused with unknownReference.', field: 'sessionId')]
#[Describes('The receipt: one to three pictures of it, a photo or a screenshot, each the bytes of a PNG, JPEG or WebP picture of at most 5 MB and 8,192 pixels on a side, in base64, the standard alphabet, padded.', field: 'receiptsBase64')]
#[Describes('One picture of the receipt, in base64. Its type is decided from its bytes; another type, a larger file or an empty one is refused with fileRefused, naming it.', field: 'receiptsBase64.*', checkedBeyondRules: true)]
#[Example(['amount' => ['amount' => 4250, 'currency' => 'USD'], 'description' => 'Plywood and wood glue for the students', 'method' => 'paidOut', 'sessionId' => 'h4Tq9ZsLw2RxK7nVb5McJp', 'receiptsBase64' => ['iVBORw0KGgo=']])]
final class CreateReimbursementRequestRequest extends ApiRequest
{
    /** The most characters of what it was for. */
    public const int DESCRIPTION_MAX = 200;

    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'amount' => ['required', 'array'],
            'amount.amount' => ['required', 'integer:strict', 'min:1', 'max:'.Money::LARGEST],
            'amount.currency' => ['required', 'string', LedgerFields::CURRENCY_PATTERN],
            'description' => ['required', 'string', 'min:1', 'max:'.self::DESCRIPTION_MAX],
            'method' => ['required', Rule::enum(ReimbursementMethod::class)],
            'sessionId' => ['sometimes', 'string', SessionFields::ID_PATTERN],
            'receiptsBase64' => ['required', 'list', 'min:1', 'max:'.ReimbursementReceipts::MOST],
            'receiptsBase64.*' => ['required', 'string', 'min:4', 'max:'.Base64Files::length(2 * ReimbursementReceipts::MAX_BYTES)],
        ];
    }

    /**
     * The check the rules cannot state: each receipt is base64 of the standard alphabet, padded.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return ['receiptsBase64.*' => function (Validator $validator): void {
            $receipts = $this->input('receiptsBase64');
            if (! is_array($receipts)) {
                return;
            }
            foreach ($receipts as $index => $text) {
                $field = "receiptsBase64.{$index}";
                if (! $validator->errors()->has($field) && is_string($text) && ! Base64Files::isBase64($text)) {
                    $validator->errors()->add($field, 'The receipt could not be read.');
                }
            }
        }];
    }

    /**
     * What is asked.
     */
    public function amount(): Money
    {
        return LedgerFields::money((array) $this->validated('amount'));
    }

    /**
     * What it was for.
     */
    public function description(): string
    {
        return (string) $this->validated('description');
    }

    /**
     * The way it is asked for.
     */
    public function way(): ReimbursementMethod
    {
        return ReimbursementMethod::from((string) $this->validated('method'));
    }

    /**
     * The class it is asked on; null for none.
     */
    public function sessionId(): ?string
    {
        $value = $this->validated('sessionId');

        return is_string($value) ? $value : null;
    }

    /**
     * The receipts' bytes, each decoded into a temporary file kept in memory and rewound, in the order sent.
     *
     * @return list<\SplFileObject>
     */
    public function receipts(): array
    {
        return array_values(array_map(static fn (mixed $text): \SplFileObject => Base64Files::decoded((string) $text), (array) $this->validated('receiptsBase64')));
    }
}
