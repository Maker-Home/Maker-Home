<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hardware;

use App\ApiClient\ApiClient;
use App\ApiClient\Hardware;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\FormFaults;
use App\Support\Admin\HardwareWords;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;
use Psr\Clock\ClockInterface;

/**
 * `GET /admin/hardware`: the Hardware page (docs/design.md D38, R586, R576, INT-14): everything the
 * organization has attached or placed, by name, each with its type, its location, its status and when
 * it was last seen, its version, its screen and its demonstration. The pieces are read from `listHardware` a page at a
 * time, up to {@see MOST_PAGES} pages; the page says so where more were left unread. While the page is
 * open, public/assets/parts.js reads it again every {@see READ_AGAIN_SECONDS} seconds, through this frontend, and
 * puts the new table in place of the old. For a person who may manage hardware, each piece is given its
 * screen, put in a demonstration and retired here, and a piece is added; each of those acts in place: its
 * answer redraws the list ({@see LIST}). A piece's key is made here too (Set up), replaced and revoked,
 * which asks the permission to manage API keys besides (HW-4). Set up and Replace key each answer with
 * the key shown once, on a page of their own; Revoke key's modal redraws the list. Making a device's key
 * names the building network, which the server refuses while the setting {@see BUILDING_NETWORK} is
 * empty: where the person may read settings and a piece is offered Set up, the setting is read, and Set up
 * is drawn disabled while it is empty; where they may not, Set up is drawn and the server's refusal said. The list reads itself again, which would wipe
 * anything drawn in it a moment later, so a refusal of a press on a piece's row is said as the page's
 * notice, which stays until the person closes it, with the piece's name in front ({@see rowRefusal()}).
 */
final readonly class ListHardware
{
    /** The most pages of hardware read for one page. */
    public const int MOST_PAGES = 5;

    /** The part of the page that holds the pieces, which reads itself again and which every press on the page redraws. */
    public const string LIST = 'hardwareList';

    /** The seconds between two reads of the page while it is open. */
    public const int READ_AGAIN_SECONDS = 5;

    /** The pieces on one page of hardware read. */
    private const int PAGE_SIZE = 200;

    /** What Set up says, drawn disabled, to a person who may not make API keys. */
    public const string MAKE_KEYS_NOT_HELD = "Your roles don't let you make API keys";

    /** What Replace key and Revoke key say, drawn disabled, to a person who may not manage API keys. */
    public const string MANAGE_KEYS_NOT_HELD = "Your roles don't let you manage API keys";

    /** What Set up says, drawn disabled, while the building network's setting is empty. */
    public const string NO_BUILDING_NETWORK = 'Set the building network first';

    /** The setting that lists the building network's ranges. */
    public const string BUILDING_NETWORK = 'buildingNetworkRanges';

    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $answers  The page when the API refuses.
     * @param  CurrentPerson  $access  Whether the person may manage hardware, manage API keys and read settings.
     * @param  ClockInterface  $clock  Now, for how long ago each piece was last seen.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $answers,
        private CurrentPerson $access,
        private ClockInterface $clock,
        private Factory $views,
    ) {}

    /**
     * The page.
     */
    public function __invoke(): Response
    {
        $hardware = [];
        $cursor = null;
        $pages = 0;
        do {
            $page = $this->api->listHardware(cursor: $cursor, limit: self::PAGE_SIZE);
            if ($page instanceof Refusal) {
                return $this->answers->refusedPage($page, 'listHardware', 'Hardware');
            }
            array_push($hardware, ...$page->items);
            $cursor = $page->nextCursor;
            $pages++;
        } while ($cursor !== null && $pages < self::MOST_PAGES);

        return new Response($this->views->make('admin.hardware.index', [
            'hardware' => $hardware,
            'more' => $cursor !== null,
            'now' => $this->clock->now(),
            'mayManage' => $this->access->holds(PermissionKey::AccessHardwareManage),
            'mayManageKeys' => $this->access->holds(PermissionKey::SystemIntegrationKeyManage),
            'buildingNetworkEmpty' => $this->buildingNetworkEmpty($hardware),
            'readAgain' => self::READ_AGAIN_SECONDS,
        ])->render());
    }

    /**
     * Whether the building network's setting reads empty, read only where a piece is offered Set up and
     * the person may read settings.
     *
     * @param  list<Hardware>  $hardware  The pieces the page draws.
     * @return bool False where it is not read, or its read is refused.
     */
    private function buildingNetworkEmpty(array $hardware): bool
    {
        if (! $this->access->holds(PermissionKey::SystemSettingView) || array_filter($hardware, HardwareWords::mayBeSetUp(...)) === []) {
            return false;
        }
        $setting = $this->api->readSetting(self::BUILDING_NETWORK);

        return ! $setting instanceof Refusal && ($setting->value === null || $setting->value === []);
    }

    /**
     * The name a piece's row carries as a form, so that a refusal of Set up, Replace key, Delete or End
     * the demonstration on that row is known for the piece it was about (App\Support\Admin\FormFaults).
     *
     * @param  string  $hardwareId  The piece's id.
     */
    public static function rowForm(string $hardwareId): string
    {
        return 'hardware.'.$hardwareId;
    }

    /**
     * The refusal of a press on a piece's row, as the page's notice says it: the server's words with the
     * piece's name, as its row shows it, in front, so it makes sense once the person has looked away from
     * the row. A field's words that only repeat the sentence are left out, as the refusal leaves them out.
     *
     * @param  FormFaults  $faults  What the last press left.
     * @param  list<Hardware>  $hardware  The pieces the page draws.
     * @return ?ShownRefusal Null where no row's press was refused; the server's words alone where the piece is not on the page.
     */
    public static function rowRefusal(FormFaults $faults, array $hardware): ?ShownRefusal
    {
        if ($faults->form === null || ! str_starts_with($faults->form, 'hardware.')) {
            return null;
        }
        $refusal = $faults->refusalFor($faults->form);
        if ($refusal === null) {
            return null;
        }
        foreach ($hardware as $piece) {
            if (self::rowForm($piece->id) === $faults->form) {
                $fields = array_filter($refusal->fields, static fn (string $words): bool => $words !== $refusal->message);

                return new ShownRefusal($refusal->code, $piece->name.': '.$refusal->message, $fields, $refusal->permission);
            }
        }

        return $refusal;
    }
}
