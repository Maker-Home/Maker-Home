<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\ApiClient\ApiClient;
use App\ApiClient\EventRange;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\SetEventLinksRequest;
use App\ApiClient\SetEventLinksRequestLinks;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /portal/teaching/{eventId}/links`: Save, on Links ({@see ShowClassLinks}) (`setEventLinks`,
 * docs/design.md EVT-11). It sends the class's links whole, in one call, with the class's version tag the
 * form was drawn with ({@see RecordTags}): every row with a title or an address, as typed, in the order of
 * their positions, rows of the same position in the order they were sent, and a row left empty not sent.
 * For a class of a run it sends the choice of events where it is not This event. A press of Add or Remove
 * with script off saves nothing and draws the form again with one row more or one row less. Saved, it lands
 * on the class's card, which says so once; refused, it goes back to the form in the server's words, the rows
 * put back in the order they were sent, so a fault the server names by a link's place is drawn at that row.
 * It touches nothing of the course's documents.
 */
final readonly class SetClassLinks
{
    /** The name of the form Links. */
    public const string FORM = 'classLinks';

    /** The rows' field, as the operation names the list. */
    public const string FIELD = 'links';

    /** The field of the choice of events of a run. */
    public const string RANGE = 'range';

    /** What the card says once the links are saved. */
    public const string SAVED = 'The links were saved.';

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  The form's page and the class's card.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Save them.
     *
     * @param  Request  $request  The form's request.
     * @param  string  $eventId  The class.
     */
    public function __invoke(Request $request, string $eventId): RedirectResponse
    {
        $page = $this->urls->route('portal.teaching.links', ['eventId' => $eventId]);
        $sentBack = $this->outcome->rowsChanged($request, self::FORM, $page);
        if ($sentBack !== null) {
            return $sentBack;
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'setEventLinks', self::FORM, $page);
        }
        $rows = self::ordered(FormInput::group($request, self::FIELD));
        $request->merge([self::FIELD => $rows]);
        $range = EventRange::tryFrom(FormInput::text($request, self::RANGE));
        $set = $this->api->setEventLinks(
            $eventId,
            new SetEventLinksRequest(
                array_map(static fn (array $row): SetEventLinksRequestLinks => new SetEventLinksRequestLinks($row['title'], $row['address']), $rows),
                $range === null || $range === EventRange::ThisEvent ? Omitted::Field : $range,
            ),
            $etag,
        );
        if ($set instanceof Refusal) {
            return $this->outcome->refused($request, $set, 'setEventLinks', self::FORM, $page);
        }

        return $this->outcome->done($request, $this->urls->route('portal.teaching.class', ['eventId' => $eventId]), self::SAVED);
    }

    /**
     * The rows sent, as the list the server takes: each with a title or an address, in the order of their
     * positions, a row with no whole number for one after those with one, rows of the same position in the
     * order they were sent, each numbered again by its place.
     *
     * @param  array<array-key, mixed>  $sent  The rows as the form sent them, by their places.
     * @return list<array{title: string, address: string, position: string}>
     */
    public static function ordered(array $sent): array
    {
        $rows = [];
        foreach (array_values($sent) as $at => $row) {
            $row = is_array($row) ? $row : [];
            $title = is_string($row['title'] ?? null) ? $row['title'] : '';
            $address = is_string($row['address'] ?? null) ? $row['address'] : '';
            if (trim($title) === '' && trim($address) === '') {
                continue;
            }
            $position = is_string($row['position'] ?? null) ? FormInput::wholeNumberOf(trim($row['position'])) : null;
            $rows[] = ['title' => $title, 'address' => $address, 'at' => $at, 'position' => $position ?? PHP_INT_MAX];
        }
        usort($rows, static fn (array $one, array $other): int => [$one['position'], $one['at']] <=> [$other['position'], $other['at']]);

        return array_map(static fn (array $row, int $place): array => ['title' => $row['title'], 'address' => $row['address'], 'position' => (string) ($place + 1)], $rows, array_keys($rows));
    }
}
