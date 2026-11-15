<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Readers;

use App\ApiClient\ApiClient;
use App\ApiClient\IntegrationKey;
use App\ApiClient\IntegrationKeyState;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;
use Psr\Clock\ClockInterface;

/**
 * `GET /admin/readers`: the readers, which are the working keys given the access check (docs/design.md
 * R576, D240, INT-14, R520): each with when it last called and whether it has gone quiet, what the
 * program behind it last said of itself, what it is told to show, and the demonstration it is in. The
 * keys are read from `listIntegrationKeys` a page at a time, those not revoked, up to {@see MOST_PAGES}
 * pages; the page says so where more were left unread. For a person the API lets manage keys, each
 * reader is put in a demonstration and taken out of one here.
 */
final readonly class ListReaders
{
    /** The most pages of keys read for one page of readers. */
    public const int MOST_PAGES = 5;

    /** The keys on one page of keys read. */
    private const int PAGE_SIZE = 200;

    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $answers  The page when the API refuses.
     * @param  CurrentPerson  $access  Whether the person may manage keys.
     * @param  ClockInterface  $clock  Now, for how long ago each reader called.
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
        $readers = [];
        $cursor = null;
        $pages = 0;
        do {
            $keys = $this->api->listIntegrationKeys(revoked: false, cursor: $cursor, limit: self::PAGE_SIZE);
            if ($keys instanceof Refusal) {
                return $this->answers->refusedPage($keys, 'listIntegrationKeys', 'Readers');
            }
            foreach ($keys->items as $key) {
                if (self::isReader($key)) {
                    $readers[] = $key;
                }
            }
            $cursor = $keys->nextCursor;
            $pages++;
        } while ($cursor !== null && $pages < self::MOST_PAGES);

        return new Response($this->views->make('admin.readers.index', [
            'readers' => $readers,
            'more' => $cursor !== null,
            'now' => $this->clock->now(),
            'mayManage' => $this->access->holds(PermissionKey::SystemIntegrationKeyManage),
        ])->render());
    }

    /**
     * Whether a key is a reader: it works, and it was given the access check.
     *
     * @param  IntegrationKey  $key  The key.
     */
    private static function isReader(IntegrationKey $key): bool
    {
        return $key->state === IntegrationKeyState::Working && in_array(PermissionKey::AccessCheckStart->value, $key->permissions, true);
    }
}
