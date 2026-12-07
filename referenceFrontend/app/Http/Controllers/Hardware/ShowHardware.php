<?php

declare(strict_types=1);

namespace App\Http\Controllers\Hardware;

use App\ApiClient\ApiClient;
use App\ApiClient\HardwareLayout;
use App\ApiClient\HardwareType;
use App\ApiClient\Refusal;
use App\Http\Controllers\Hardware\Tablet\CheckInTabletScreen;
use App\Http\Controllers\Hardware\Tablet\SignAgreementScreen;
use App\Services\Admin\OrganizationTime;
use App\Support\Hardware\HardwareApi;
use App\Support\Hardware\HardwareKeys;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;

/**
 * `GET /hardware`: the page of the hardware this browser is (docs/design.md HW-13, HW-7). With no key
 * kept, the browser goes to the set-up page. Otherwise the hardware reads itself
 * (`readCurrentIntegrationKey`) through its own client, and the page is the screen its record names: for a
 * type that states its layouts, the screen of the layout set on its record in {@see layoutScreens()}, and for
 * any other type the screen its type's value names in {@see screens()}, one class and one view for each that
 * has one. Where none is named, the page says which hardware the browser is set up as, and that there is
 * nothing to show: a wall display's screen its own program draws, or a web page. The frontend decides nothing
 * about a type: it picks the screen the value names. What the read answers of the hardware's name, type
 * and pace is noted beside the key, so that where a later read is refused the screen is still drawn as
 * that type, at that pace, saying it was not updated. An answer of `noCredential` forgets the key, and the
 * browser goes to the set-up page.
 */
final readonly class ShowHardware
{
    /**
     * The screen of each type that has one, by the type's value. A wall display has none here: its own
     * program draws its screen.
     *
     * @return array<string, class-string<HardwareScreen>>
     */
    public static function screens(): array
    {
        return [
            HardwareType::CheckInTablet->value => CheckInTabletScreen::class,
        ];
    }

    /**
     * The screen of each layout this frontend draws, by the layout's value, for a type that states its
     * layouts (HW-9): Sign an agreement, the station's page (HW-12, HW-14).
     *
     * @return array<string, class-string<HardwareScreen>>
     */
    public static function layoutScreens(): array
    {
        return [
            HardwareLayout::SignAgreement->value => SignAgreementScreen::class,
        ];
    }

    /**
     * @param  HardwareKeys  $keys  The key this browser keeps.
     * @param  HardwareApi  $hardware  The hardware's own client.
     * @param  Container  $container  Makes the screen.
     * @param  Factory  $views  Blade.
     * @param  UrlGenerator  $urls  The addresses the browser is sent to.
     */
    public function __construct(
        private HardwareKeys $keys,
        private HardwareApi $hardware,
        private Container $container,
        private Factory $views,
        private UrlGenerator $urls,
    ) {}

    /**
     * The page.
     */
    public function __invoke(): Response|RedirectResponse
    {
        $key = $this->keys->key();
        if ($key === null) {
            return new RedirectResponse($this->urls->route('hardware.setUp'), 303);
        }
        $api = $this->hardware->client($key);
        $current = $api->readCurrentIntegrationKey();
        if ($current instanceof Refusal) {
            if ($this->hardware->forgetsOn($current)) {
                return new RedirectResponse($this->urls->route('hardware.setUp'), 303);
            }
            $name = $this->keys->name() ?? '';
            $type = $this->keys->type();
            $pace = $this->keys->pace();
            $unread = $current;
            $layout = null;
        } elseif ($current->hardware === null) {
            return $this->nothingToShow($api, $current->name);
        } else {
            $name = $current->hardware->name;
            $type = $current->hardware->type instanceof HardwareType ? $current->hardware->type->value : $current->hardware->type;
            $pace = $current->heartbeatIntervalSeconds;
            $this->keys->note($name, $type, $pace);
            $unread = null;
            $layout = $current->hardware->type instanceof HardwareType && $current->hardware->type->layouts() !== null ? $current->hardware->screen->layout : null;
        }
        $screen = $layout !== null ? (self::layoutScreens()[$layout] ?? null) : ($type === null ? null : (self::screens()[$type] ?? null));
        if ($screen === null) {
            return $this->nothingToShow($api, $name);
        }

        return $this->container->make($screen)->draw($api, $pace, $unread);
    }

    /**
     * The page of a type with no screen here, with the organization's name read as the hardware.
     *
     * @param  ApiClient  $api  The hardware's client.
     * @param  string  $name  The name of the hardware, or of its key where the key stands for none.
     */
    private function nothingToShow(ApiClient $api, string $name): Response
    {
        $time = new OrganizationTime($api);

        return new Response($this->views->make('hardware.nothingToShow', ['name' => $name, 'siteName' => $time->name(), 'organizationLogo' => $time->logo($time->name())])->render());
    }
}
