<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Picks;

use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Kit\NoPermission;
use App\Support\Kit\Pills;
use App\Support\Search\TypedWords;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The one page of a search a line of pills adds from (<x-pills-field>, docs/codingStandards.md, Pages;
 * resources/views/admin/picks/search.blade.php): up to {@see MOST} things of a set whose name holds the
 * words searched for (the field `search`, of the address or of a POST's body), each with its type's
 * words where the set has several. With script the line's combobox (<x-combobox picks="many">) asks it
 * by POST and reads its rows into the list under the line. With script off it
 * is a page of its own, opened by the line's add control with the form's typing kept
 * (App\Services\Admin\FormOutcome::rowsChanged()): it keeps that typing for one more page while the
 * person searches, and each result leads back to the form with the thing added ({@see AddPick}), Cancel
 * back to the form as it was typed. A person who may not make the set's list call is told so in the kit's
 * sentence, and nothing is asked.
 */
final readonly class PickSearch
{
    /** The most things the page lists. */
    public const int MOST = 20;

    /**
     * @param  CurrentPerson  $access  Who is calling, read first, and what they may call.
     * @param  RefusalsForPeople  $refusals  A refused list as a person reads it.
     * @param  Factory  $views  Blade.
     * @param  FormOutcome  $outcome  Keeps the form's typing while the person searches, with script off.
     */
    public function __construct(
        private CurrentPerson $access,
        private RefusalsForPeople $refusals,
        private Factory $views,
        private FormOutcome $outcome,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the words searched for in its query or its body.
     * @param  string  $title  The page's title ("Add a certification").
     * @param  list<string>  $operations  The list calls the search makes, each of which the person must be allowed.
     * @param  \Closure(string): (list<array{id: string, name: string, type: ?string}>|Refusal)  $find  The things whose name holds the words, empty words for any, at most {@see MOST}.
     * @param  string  $operation  The operation a refusal is read as.
     * @param  ?string  $within  The record the set is within, carried in the page's address ({@see Pills::WITHIN}); null for a set of its own.
     * @param  ?string  $none  The words where nothing is found and nothing was typed, for a set that can be empty (a program with no instructors); null for the kit's.
     */
    public function page(Request $request, string $title, array $operations, \Closure $find, string $operation, ?string $within = null, ?string $none = null): Response
    {
        $this->access->token();
        $words = TypedWords::sent($request)->text;
        $line = FormInput::query($request, Pills::FOR);
        $back = $this->outcome->pillSearchBack($request, $line);
        $allowed = array_filter($operations, fn (string $one): bool => ! $this->access->mayCall($one)) === [];
        $found = $allowed ? $find($words) : [];
        $refusal = $found instanceof Refusal ? $this->refusals->forPerson($found, $operation) : null;

        return new Response($this->views->make('admin.picks.search', [
            'title' => $title,
            'source' => $request->route()?->getName(),
            'within' => $within,
            'none' => $words === '' ? $none : null,
            'words' => $words,
            'line' => $back === null ? null : $line,
            'back' => $back,
            'whyOff' => $allowed ? null : NoPermission::WORDS,
            'found' => $found instanceof Refusal ? [] : $found,
            'refusal' => $refusal,
        ])->render(), $refusal === null ? 200 : AdminResponses::statusOf($refusal));
    }

    /**
     * The things whose name holds the words, ignoring case, by name, at most {@see MOST}.
     *
     * @param  list<array{id: string, name: string, type: ?string}>  $things  The things.
     * @param  string  $words  The words; empty for any.
     * @return list<array{id: string, name: string, type: ?string}>
     */
    public static function matching(array $things, string $words): array
    {
        $words = mb_strtolower($words);
        $found = array_values(array_filter($things, static fn (array $thing): bool => $words === '' || str_contains(mb_strtolower($thing['name']), $words)));
        usort($found, static fn (array $one, array $other): int => [mb_strtolower($one['name']), $one['id']] <=> [mb_strtolower($other['name']), $other['id']]);

        return array_slice($found, 0, self::MOST);
    }
}
