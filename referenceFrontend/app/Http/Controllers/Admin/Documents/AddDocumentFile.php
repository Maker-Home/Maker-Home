<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Documents;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Admin\FormOutcome;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use App\Support\Api\ShownRefusal;
use App\Support\Kit\FileUploads;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/documents/{documentId}/files`: put a file on a document from its form (docs/design.md CNT-3,
 * CNT-4, addDocumentFile), which makes the document's next version, and go back to its page. Its bytes go to
 * the API as they came, which decides their type from them and holds them to the size a document's file may have; the
 * frontend keeps nothing of them. The file is put at the name given, or, where none is, at its own name
 * with each run of characters a name may not hold made one hyphen, and none left before a dot
 * ({@see NAME}). A form with no file, or a name that cannot be a file's name, is not sent and is answered
 * here as the API answers a malformed field. It goes with the document's version tag the form was drawn
 * with ({@see RecordTags}), which the API asks where the name is one the document has, so a file is not
 * replaced over a version the person has not seen. A refusal goes back to the form in the API's words, with
 * the name and the tag put back and not the file, which cannot be.
 */
final readonly class AddDocumentFile
{
    /** The form's name on its page. */
    public const string FORM = 'pageFile';

    /** The field of the file. */
    public const string FILE_FIELD = 'file';

    /** The field of the name. */
    public const string NAME_FIELD = 'name';

    /** What a document file's name may be, as the operation's path declares it. */
    public const string NAME = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,119}$/';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The document's page and the form.
     * @param  FormOutcome  $outcome  How the write is answered: the one path.
     * @param  RefusalsForPeople  $refusals  The API's refusal, as the form shows it.
     * @param  FileUploads  $uploads  The file, as it arrived.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private RefusalsForPeople $refusals,
        private FileUploads $uploads,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, with the file and its name.
     * @param  string  $documentId  The document's id, from the path.
     */
    public function __invoke(Request $request, string $documentId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.documents.files.create', ['documentId' => $documentId, ...ShowDocument::fromList($request)]);
        $file = $request->files->get(self::FILE_FIELD);
        $upload = $this->uploads->read($file, 'Choose a file.');
        if ($upload->fault !== null) {
            return $this->refused($request, new ShownRefusal(RefusalCode::Malformed->value, $upload->chosen ? $upload->fault : 'Choose a file to add.', [self::FILE_FIELD => $upload->fault]), $backTo);
        }
        $name = self::nameOf(FormInput::text($request, self::NAME_FIELD), $upload->name);
        if ($name === null) {
            return $this->refused($request, new ShownRefusal(RefusalCode::Malformed->value, 'Give the file a name of letters, digits, dots, hyphens and underscores, beginning with a letter or a digit.', [self::NAME_FIELD => 'Give it a name such as rules.pdf.']), $backTo);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->refused($request, $this->refusals->untagged('addDocumentFile'), $backTo);
        }
        $put = $this->api->addDocumentFile($documentId, $name, $upload->bytes, $etag);
        if ($put instanceof Refusal) {
            return $this->refused($request, $this->refusals->forPerson($put, 'addDocumentFile'), $backTo);
        }

        return $this->outcome->done($request, $this->urls->route('admin.documents.show', ['documentId' => $documentId, ...ShowDocument::fromList($request)]), $put->name.' was added to the document.');
    }

    /**
     * The name a file is put at.
     *
     * @param  string  $given  The name typed, which is used as it is where it is not empty.
     * @param  string  $own  The file's own name, as the browser sent it.
     * @return ?string Null where neither makes a name a document's file may have.
     */
    public static function nameOf(string $given, string $own): ?string
    {
        $given = trim($given);
        $own = (string) preg_replace(['/[^A-Za-z0-9._-]+/', '/-+(?=\.)/'], ['-', ''], $own);
        $name = $given !== '' ? $given : substr(ltrim($own, '._-'), 0, 120);

        return preg_match(self::NAME, $name) === 1 ? $name : null;
    }

    /**
     * Back to the form with its refusal, and the name typed put back: the file itself cannot be, and
     * is never kept in the session.
     *
     * @param  Request  $request  The form.
     * @param  ShownRefusal  $refusal  The refusal, found here or the API's.
     * @param  string  $backTo  The form's address.
     */
    private function refused(Request $request, ShownRefusal $refusal, string $backTo): RedirectResponse
    {
        return $this->outcome->refusedShown($request, $refusal, self::FORM, $backTo, $request->only([self::NAME_FIELD, RecordTags::FIELD]));
    }
}
