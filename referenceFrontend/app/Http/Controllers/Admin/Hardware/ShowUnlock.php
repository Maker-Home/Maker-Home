<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hardware;

use App\ApiClient\ApiPool;
use App\ApiClient\Hardware;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\FormInput;
use App\Support\Admin\HardwareWords;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/hardware/unlock`: the Unlock form (docs/design.md HW-16), a form's own page that the admin
 * home's shortcut and a piece's More open in a modal. Opened from a piece's page it names that piece
 * (`hardwareId`) and offers it alone; from the home it offers every piece the person may see, each by the
 * name of the door or tool it is located at, with the piece's name beside it where a place holds more than
 * one, and a piece located nowhere by its own name. A piece the server says cannot be unlocked now is drawn
 * disabled, with its few words. The time is hours and minutes, an hour to start.
 */
final readonly class ShowUnlock
{
    /** The most pieces the form reads, page by page. */
    private const int MOST_PIECES = 400;

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  AdminResponses  $responses  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private AdminResponses $responses,
        private Factory $views,
    ) {}

    /**
     * The form.
     *
     * @param  Request  $request  The call, with the piece it names, where it names one.
     */
    public function __invoke(Request $request): Response
    {
        $this->access->token();
        $fixed = FormInput::query($request, 'hardwareId');
        if ($fixed !== null) {
            $piece = $this->pool->readHardware($fixed)->answer();
            if ($piece instanceof Refusal) {
                return $this->responses->refusedPage($piece, 'readHardware', 'Unlock');
            }
            $pieces = [$piece];
        } else {
            $pieces = [];
            $cursor = null;
            do {
                $page = $this->pool->listHardware(cursor: $cursor, limit: 100)->answer();
                if ($page instanceof Refusal) {
                    return $this->responses->refusedPage($page, 'listHardware', 'Unlock');
                }
                $pieces = [...$pieces, ...$page->items];
                $cursor = $page->nextCursor;
            } while ($cursor !== null && count($pieces) < self::MOST_PIECES);
        }

        return new Response($this->views->make('admin.hardware.unlock', ['choices' => self::choices($pieces), 'fixed' => $fixed])->render());
    }

    /**
     * Each piece as the form offers it: its words, the few words that say why it cannot be unlocked, or null
     * where it can, and its version tag, which the form carries for each, by its id, in the order of the words.
     *
     * @param  list<Hardware>  $pieces  The pieces.
     * @return array<string, array{label: string, off: ?string, etag: string}>
     */
    public static function choices(array $pieces): array
    {
        $atPlace = [];
        foreach ($pieces as $piece) {
            if ($piece->location !== null) {
                $atPlace[$piece->location->id] = ($atPlace[$piece->location->id] ?? 0) + 1;
            }
        }
        $choices = [];
        foreach ($pieces as $piece) {
            $label = $piece->location === null ? $piece->name : ($atPlace[$piece->location->id] > 1 ? $piece->location->name.' ('.$piece->name.')' : $piece->location->name);
            $choices[$piece->id] = ['label' => $label, 'off' => $piece->cannotUnlockReason === null ? null : HardwareWords::cannotUnlock($piece->cannotUnlockReason), 'etag' => $piece->etag];
        }
        uasort($choices, static fn (array $one, array $other): int => strnatcasecmp($one['label'], $other['label']));

        return $choices;
    }
}
