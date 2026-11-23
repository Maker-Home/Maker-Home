<?php

declare(strict_types=1);

namespace App\Http\Requests\Documents;

use App\Http\Requests\Agreements\AgreementFields;
use App\Http\Requests\ApiRequest;
use App\Services\Documents\DocumentSigningColumns;
use App\Services\Documents\DocumentVersionPdfs;
use App\Services\Memberships\MembershipDays;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Documents\DocumentText;
use App\Support\Documents\DocumentWriting;
use App\Support\Documents\PlainDocumentText;
use Illuminate\Validation\Validator;

/**
 * The input of publishing a version of a document (docs/design.md CNT-4, CNT-7, AGR-1): its whole text, the title
 * and the body; or, for an agreement, the title and the version given as a PDF, its bytes in base64 in place of the
 * body; or, for a link, the title and its web address. Whether the document is a link is asked under its lock. The version it was written from is the document's version tag the call takes in If-Match (API-26). Who may read the document and
 * whether it is listed are changed by changeDocument, and are refused here as fields this operation does not
 * take. A version of a document that must be signed may require everyone to sign again, by a day after today.
 */
#[Describes('The whole text of the next version. A text that is the current version\'s again writes nothing, and the version the document stands at is answered.')]
#[Describes('What the document is called, one line; a document always has a title.', field: 'title', checkedBeyondRules: true)]
#[Describes('The document\'s text, whole, written in the Markdown that the body of createDocument defines and held to the same characters; it may be empty. A link refuses it. Exactly one of body, pdfBase64 and linkAddress is given.', field: 'body', checkedBeyondRules: true)]
#[Describes('The version given as a PDF, in place of body: the PDF\'s bytes in base64, the standard alphabet, padded, up to 5,000,000 bytes. Only a document that must be signed takes one. Its type is decided from its bytes. Exactly one of body, pdfBase64 and linkAddress is given.', field: 'pdfBase64', checkedBeyondRules: true)]
#[Describes('The web address of a link, in place of body, as createDocument takes it. A link stays a link: a version of it takes title and linkAddress alone, and every other document refuses linkAddress. Exactly one of body, pdfBase64 and linkAddress is given.', field: 'linkAddress')]
#[Describes('The day by which everyone who signed an earlier version must sign this one, to require everyone to sign again. From that day, in the organization\'s time zone, a signature of an earlier version no longer counts. It is after today in the organization\'s time zone, so that people have time to sign, it is taken only on a document that must be signed, and it is refused while the server\'s update has not finished. Null or left out where earlier signatures still count.', field: 'signAgainBy', checkedBeyondRules: true)]
#[Example(['title' => 'Workshop rules', 'body' => "# Before you start\n\n- Sign in at the desk.\n- Wear safety glasses."])]
final class PublishDocumentVersionRequest extends ApiRequest
{
    /** How many characters of base64 are decoded at a time: a whole number of groups of four, a megabyte of text. */
    private const int DECODED_CHUNK = 4 * 262_144;

    /**
     * The fields: the title required, and the body or the PDF in base64, one of the two; the day to sign again by
     * optional.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            ...DocumentFields::textRules(),
            'body' => ['sometimes', 'string', 'max:'.DocumentText::BODY_MAX, PlainDocumentText::body()],
            'pdfBase64' => ['sometimes', 'string', 'min:1', 'max:'.DocumentVersionPdfs::BASE64_MAX],
            'linkAddress' => DocumentFields::linkAddressRules(),
            'signAgainBy' => ['sometimes', 'nullable', 'string', AgreementFields::DAY_FORMAT],
        ];
    }

    /**
     * The checks the rules cannot state: a title sent is not empty; exactly one of the body, the PDF and the
     * address is sent;
     * the PDF is base64 of the standard alphabet, padded; and a day to sign again by is after today in
     * the organization's days, so that nobody is shut out the moment the version is published, and is refused
     * while the migration that keeps it has not run, since a version is never changed and the day would be lost
     * for good. Whether the document must be signed is asked under its lock, as the version is written.
     *
     * @param  MembershipDays  $days  Today.
     * @param  DocumentSigningColumns  $column  Whether a version keeps its day yet, asked only when a day is sent.
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(MembershipDays $days, DocumentSigningColumns $column): array
    {
        $sent = $this->all();
        $hasBody = array_key_exists('body', $sent);
        $hasPdf = array_key_exists('pdfBase64', $sent);

        return [
            ...DocumentFields::titleCheck($this),
            ...DocumentFields::givenOnceCheck($this, ['body' => 'the text', 'pdfBase64' => 'a PDF', 'linkAddress' => 'a web address']),
            'pdfBase64' => function (Validator $validator) use ($hasBody, $hasPdf): void {
                if (! $hasPdf || $hasBody || $validator->errors()->has('pdfBase64')) {
                    return;
                }
                if (! is_string($this->input('pdfBase64')) || ! self::isBase64($this->input('pdfBase64'))) {
                    $validator->errors()->add('pdfBase64', 'This is not a PDF in base64.');
                }
            },
            'signAgainBy' => function (Validator $validator) use ($days, $column): void {
                $day = $this->input('signAgainBy');
                if ($validator->errors()->has('signAgainBy') || ! is_string($day)) {
                    return;
                }
                if ($day <= $days->today()) {
                    $validator->errors()->add('signAgainBy', 'Choose a day after today, so that people have time to sign.');
                } elseif (! $column->isThere()) {
                    $validator->errors()->add('signAgainBy', 'You can\'t require everyone to sign again until the update finishes.');
                }
            },
        ];
    }

    /**
     * The body is the admin's own text, so a blank one is taken: a document may be a title and its files.
     *
     * @return list<string>
     */
    #[\Override]
    protected function ownValues(): array
    {
        return DocumentFields::OWN_VALUES;
    }

    /**
     * The text asked for, its body with every line ended by a line feed; or the link asked for.
     */
    public function writing(): DocumentWriting
    {
        return DocumentFields::writing($this);
    }

    /**
     * The version's title, as sent.
     */
    public function title(): string
    {
        return (string) $this->validated('title');
    }

    /**
     * The version given as a PDF: its bytes, decoded into a temporary file kept in memory and rewound; null where
     * the text was sent. It is decoded a part at a time, each part let go at once, so the bytes are held once.
     */
    public function pdf(): ?\SplFileObject
    {
        $text = $this->validated('pdfBase64');
        if (! is_string($text)) {
            return null;
        }
        $file = new \SplTempFileObject(-1);
        for ($at = 0, $length = strlen($text); $at < $length; $at += self::DECODED_CHUNK) {
            $file->fwrite((string) base64_decode(substr($text, $at, self::DECODED_CHUNK), true));
        }
        $file->rewind();

        return $file;
    }

    /**
     * Whether a value is base64 of the standard alphabet, padded: its length a multiple of four, every character
     * but at most two `=` at its end of `A-Z`, `a-z`, `0-9`, `+` and `/`, and decoded as such, a part at a time.
     *
     * @param  string  $text  The value as sent.
     */
    private static function isBase64(#[\SensitiveParameter] string $text): bool
    {
        $length = strlen($text);
        if ($length === 0 || $length % 4 !== 0) {
            return false;
        }
        $padding = str_ends_with($text, '==') ? 2 : (str_ends_with($text, '=') ? 1 : 0);
        if (strspn($text, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/', 0, $length - $padding) !== $length - $padding) {
            return false;
        }

        for ($at = 0; $at < $length; $at += self::DECODED_CHUNK) {
            if (base64_decode(substr($text, $at, self::DECODED_CHUNK), true) === false) {
                return false;
            }
        }

        return true;
    }

    /**
     * The day by which everyone must sign the version again, `Y-m-d`; null for none.
     */
    public function signAgainBy(): ?string
    {
        $day = $this->validated('signAgainBy');

        return is_string($day) ? $day : null;
    }
}
