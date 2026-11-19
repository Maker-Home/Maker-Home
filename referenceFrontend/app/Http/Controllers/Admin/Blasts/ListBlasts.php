<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Blasts;

use App\ApiClient\ApiClient;
use App\ApiClient\BlastStatus;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/blasts`: the Blasts page (docs/design.md MSG-4, listBlasts): a page of the API's list, the
 * newest first, each blast with its status, who ordered its send, when it is sent, and how many it went
 * to and reached, summed over its channels from the server's results. The chips filter it by status, and
 * a status this frontend does not know shows every blast. New blast opens its form in a modal and is drawn
 * disabled for a person who may not write blasts.
 */
final readonly class ListBlasts
{
    /** The page's title. */
    public const string TITLE = 'Blasts';

    /** The parts a chip and the pager redraw: the chips, so the one pressed shows chosen, and the list. */
    public const string LIST = 'blastChips blastsList';

    /** How many blasts a page of the list shows. */
    private const int PAGE_SIZE = 50;

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private AdminAnswers $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the status chosen and the page's cursor.
     */
    public function __invoke(Request $request): Response
    {
        $status = BlastStatus::tryFrom(FormInput::query($request, 'status') ?? '');
        $cursor = FormInput::query($request, 'cursor');
        $blasts = $this->api->listBlasts($status, $cursor, self::PAGE_SIZE);
        if ($blasts instanceof Refusal) {
            return $this->pages->refusedPage($blasts, 'listBlasts', self::TITLE);
        }

        return new Response($this->views->make('admin.blasts.index', [
            'blasts' => $blasts,
            'status' => $status,
            'cursor' => $cursor,
            'mayWrite' => $this->access->holds(PermissionKey::MessagesBlastWrite),
        ])->render());
    }
}
