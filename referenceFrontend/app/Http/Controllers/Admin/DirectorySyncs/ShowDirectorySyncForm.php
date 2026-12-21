<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\DirectorySyncs;

use App\ApiClient\ApiClient;
use App\ApiClient\ChatChannel;
use App\ApiClient\DirectorySyncTransport;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\MailingLists\MailingListChoices;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\DirectorySyncWords;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\Lists\Steps;
use App\Support\Api\ShownRefusal;
use App\Support\Kit\NoPermission;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/directory-syncs/new`: the form that adds a directory sync (docs/design.md SLK-4). It reads the
 * chat services that sync channels ({@see DirectorySyncTransports}) and the channels they list
 * (listChatChannels, every page), and offers, for each service, its channels not synced yet, or a new
 * channel by its name, private or not; and the parts of the directory with the records a part names
 * ({@see MailingListChoices}). It is a new record's page that is its form (D317), under the record head with
 * Back alone, to the Directory sync page or to the page it was opened from ({@see OpenedFrom}), and Sync where
 * Save stands, drawn disabled with every field, with the kit's words, for a person who may not add one. It
 * carries the idempotency key its save sends, kept after a sending whose outcome is not known
 * and after the dialog that confirms it is the person was cancelled. A refused read of the services or of
 * the channels is drawn with no form, and so is a site where no chat plugin that syncs channels is enabled,
 * saying so. Where the chat services hold more channels than one request reads, the form says how many it
 * shows. A program's page opens it with its part of the directory fixed to the program
 * ({@see DirectorySyncInput::fixed()}), and the form then asks which of the program's directories, as the
 * program's read names the certifications it grants ({@see DirectorySyncInput::programChoices()}); the form is sent to the page's own address with its query, so
 * the dialog that confirms it is the person is drawn over this page as it was opened.
 */
final readonly class ShowDirectorySyncForm
{
    /** The id of the page's form, which the head's Sync sends. */
    public const string FORM_ID = 'directorySyncNewForm';

    /** The most pages of channels read before the form offers what it has. */
    private const int PAGES = 20;

    /**
     * @param  ApiClient  $api  The API.
     * @param  DirectorySyncTransports  $services  The chat services that sync channels.
     * @param  MailingListChoices  $choices  The sets of people and their records.
     * @param  RefusalsForPeople  $refusals  A refused read, as the form shows it.
     * @param  Factory  $views  Blade.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     * @param  UrlGenerator  $urls  The Directory sync page, which Back leads to.
     * @param  CurrentPerson  $person  Whether the person may add a directory sync.
     */
    public function __construct(
        private ApiClient $api,
        private DirectorySyncTransports $services,
        private MailingListChoices $choices,
        private RefusalsForPeople $refusals,
        private Factory $views,
        private IdempotencyKeys $keys,
        private UrlGenerator $urls,
        private CurrentPerson $person,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left, and the part fixed in its query.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $opened = OpenedFrom::redirect($request);
        if ($opened !== null) {
            return $opened;
        }
        $this->person->token();
        $steps = OpenedFrom::backAlone($request, $this->urls->route('admin.directorySyncs.index'), DirectorySyncWords::TITLE);
        $services = $this->services->all();
        if ($services instanceof ShownRefusal || $services === []) {
            return $this->noForm($services instanceof ShownRefusal ? $services : null, $steps);
        }
        $read = $this->chatChannels();
        if ($read instanceof ShownRefusal) {
            return $this->noForm($read, $steps);
        }
        $sets = $this->choices->sets();
        $records = $sets instanceof ShownRefusal ? [] : $this->choices->records($sets);

        return new Response($this->views->make('admin.directorySyncs.form', [
            'unread' => null, 'noService' => false,
            'services' => $services,
            'channels' => self::byService($services, $read['channels']),
            'channelsShown' => $read['shown'],
            'sets' => $sets,
            'records' => $records,
            'fixed' => $this->withProgramChoices(DirectorySyncInput::fixed($request, $sets, $records)),
            'idempotencyKey' => $this->key($request),
            'steps' => $steps,
            'query' => DirectorySyncInput::query($request),
            'saveWhyOff' => $this->person->mayCall('createDirectorySync') ? null : NoPermission::WORDS,
        ])->render());
    }

    /**
     * The part of the directory the address fixes, with the choices of the program's directories where it is
     * fixed to a program ({@see DirectorySyncInput::programChoices()}), or the refusal of the program's read.
     *
     * @param  array{set: string, field: ?string, recordId: ?string, words: string}|ShownRefusal|null  $fixed  The part fixed, as {@see DirectorySyncInput::fixed()} gives it.
     * @return array{set: string, field: ?string, recordId: ?string, words: string, program: ?array{choices: array<string, string>, disabled: list<string>, hints: array<string, string>}}|ShownRefusal|null
     */
    private function withProgramChoices(array|ShownRefusal|null $fixed): array|ShownRefusal|null
    {
        if (! is_array($fixed)) {
            return $fixed;
        }
        if ($fixed['set'] !== DirectorySyncInput::COMPLETERS || $fixed['recordId'] === null) {
            return [...$fixed, 'program' => null];
        }
        $program = $this->api->readProgram($fixed['recordId']);
        if ($program instanceof Refusal) {
            return $this->refusals->forPerson($program, 'readProgram');
        }

        return [...$fixed, 'program' => DirectorySyncInput::programChoices($program->name, $program->grantedCertifications ?? [])];
    }

    /**
     * The form's page with no form: the refusal of a read it needs, or, with none, the sentence that no chat
     * plugin that syncs channels is enabled.
     *
     * @param  ?ShownRefusal  $unread  The refusal of the read of the services or the channels; null where no service syncs channels.
     * @param  Steps  $steps  Back alone.
     */
    private function noForm(?ShownRefusal $unread, Steps $steps): Response
    {
        return new Response($this->views->make('admin.directorySyncs.form', [
            'unread' => $unread, 'noService' => $unread === null,
            'services' => [], 'channels' => [], 'channelsShown' => null, 'sets' => [], 'records' => [], 'fixed' => null, 'idempotencyKey' => '',
            'steps' => $steps, 'query' => [], 'saveWhyOff' => null,
        ])->render());
    }

    /**
     * The key the form carries: the one it sent where the dialog that confirms it is the person was cancelled,
     * since the server keeps no answer for a call that asked for one; otherwise as every form keeps it.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     */
    private function key(Request $request): string
    {
        $sent = $request->old(IdempotencyKeys::FIELD);
        if ($request->session()->get(AdminFeedback::SENT_BACK) === AddDirectorySync::FORM && is_string($sent) && preg_match('/^[0-9a-f]{32}$/', $sent) === 1) {
            return $sent;
        }

        return $this->keys->forForm($request, AddDirectorySync::FORM);
    }

    /**
     * The channels of each chat service that are not synced yet, by the service's plugin id.
     *
     * @param  list<DirectorySyncTransport>  $services  The chat services that sync channels.
     * @param  list<ChatChannel>  $channels  Every channel listChatChannels gave.
     * @return array<string, list<ChatChannel>>
     */
    private static function byService(array $services, array $channels): array
    {
        $by = [];
        foreach ($services as $service) {
            $by[$service->pluginId] = array_values(array_filter($channels, static fn (ChatChannel $channel): bool => $channel->plugin->id === $service->pluginId && $channel->directorySyncId === null));
        }

        return $by;
    }

    /**
     * Every channel the chat plugins in use list, page after page, or the refusal of a read. The first read
     * asks for the list's total: where the API says the chat services hold more than it read
     * (totalSizeIsMore), `shown` is that total, the count of channels the list holds; otherwise null.
     *
     * @return array{channels: list<ChatChannel>, shown: ?int}|ShownRefusal
     */
    private function chatChannels(): array|ShownRefusal
    {
        $channels = [];
        $shown = null;
        $cursor = null;
        for ($read = 0; $read < self::PAGES; $read++) {
            $page = $this->api->listChatChannels(cursor: $cursor, limit: MailingListChoices::MOST, returnTotalSize: $read === 0 ? true : null);
            if ($page instanceof Refusal) {
                return $this->refusals->forPerson($page, 'listChatChannels');
            }
            if ($read === 0 && $page->totalSizeIsMore === true) {
                $shown = $page->totalSize;
            }
            array_push($channels, ...$page->items);
            $cursor = $page->nextCursor;
            if ($cursor === null) {
                break;
            }
        }

        return ['channels' => $channels, 'shown' => $shown];
    }
}
