<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Documents;

use App\ApiClient\ApiClient;
use App\ApiClient\DocumentSummary;
use App\ApiClient\Refusal;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\Request;

/**
 * The documents a course or a certification carries, as its page's card and its Choose documents form
 * draw them (docs/design.md CNT-7, changeCourse, changeCertification): the form ticks every document not
 * deleted that the caller may read (listDocuments), those the record carries first, in its order, and the
 * rest by title, and sends the ticked ones whole, in the order they are drawn. After a refusal the ticks
 * sent are drawn first, in the order they were sent, so a refusal the server gives for one of them, by its
 * place in the list, stands beside it. Who may choose which, and how many, is the server's to answer.
 */
final readonly class CarriedDocuments
{
    /** The form's name on its page, as its refusal names it. */
    public const string FORM = 'carriedDocuments';

    /** The field of the documents ticked, as the operations name it. */
    public const string FIELD = 'documentIds';

    /** The hidden field that says the form was drawn, so that a form sent with nothing ticked is told from one never sent. */
    public const string DRAWN = 'documentIdsDrawn';

    /** The most documents a course or a certification carries, which the form says. */
    public const int MOST = 20;

    /** The most documents one call of the list asks for: the largest page the API gives. */
    private const int PAGE = 200;

    /** The most pages of the list the form reads. */
    private const int MOST_PAGES = 5;

    /**
     * @param  ApiClient  $api  The API.
     * @param  RefusalsForPeople  $refusals  The list's refusal, as the form shows it.
     */
    public function __construct(
        private ApiClient $api,
        private RefusalsForPeople $refusals,
    ) {}

    /**
     * The form's rows, each a document with whether it is ticked, or the list's refusal.
     *
     * @param  list<DocumentSummary>  $carried  The documents the record carries, in its order.
     * @param  Request  $request  The request, with what the form's last sending left.
     * @return list<array{id: string, title: string, signing: bool, chosen: bool}>|ShownRefusal
     */
    public function rows(array $carried, Request $request): array|ShownRefusal
    {
        $listed = [];
        $cursor = null;
        for ($page = 0; $page < self::MOST_PAGES; $page++) {
            $read = $this->api->listDocuments(cursor: $cursor, limit: self::PAGE);
            if ($read instanceof Refusal) {
                return $this->refusals->forPerson($read, 'listDocuments');
            }
            foreach ($read->items as $document) {
                if ($document->retiredAt === null) {
                    $listed[$document->id] = ['id' => $document->id, 'title' => $document->title, 'signing' => $document->signing !== null];
                }
            }
            $cursor = $read->nextCursor;
            if ($cursor === null) {
                break;
            }
        }
        $known = $listed;
        foreach ($carried as $document) {
            $known[$document->id] ??= ['id' => $document->id, 'title' => $document->title, 'signing' => $document->signing];
        }
        $chosen = self::sentBefore($request) ?? array_map(static fn (DocumentSummary $document): string => $document->id, $carried);
        $rows = [];
        foreach ($chosen as $id) {
            if (isset($known[$id])) {
                $rows[$id] = $known[$id] + ['chosen' => true];
            }
        }
        foreach ($listed as $id => $document) {
            $rows[$id] ??= $document + ['chosen' => false];
        }

        return array_values($rows);
    }

    /**
     * The documents ticked, each once, in the order they were drawn.
     *
     * @param  Request  $request  The form.
     * @return list<string>
     */
    public static function sent(Request $request): array
    {
        return array_values(array_unique(FormInput::values($request, self::FIELD)));
    }

    /**
     * The documents ticked when the form was last sent and refused, in the order they were sent; null where
     * it was not.
     *
     * @param  Request  $request  The request, with what the form's last sending left.
     * @return ?list<string>
     */
    private static function sentBefore(Request $request): ?array
    {
        if (! $request->hasSession() || $request->old(self::DRAWN) === null) {
            return null;
        }
        $old = $request->old(self::FIELD);

        return is_array($old) ? array_values(array_filter($old, is_string(...))) : [];
    }
}
