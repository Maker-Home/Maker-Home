<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Registrations;

use App\Support\Admin\FormInput;
use App\Support\Portal\OptionChangeWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /portal/registrations/option-payments/{purchaseId}`: the code a person scans to pay for a dearer
 * option on their own phone (docs/design.md EVT-44, W-134), where an admin or an instructor changed it for
 * them, as a session walk-in pays (EVT-40). It draws the address of the page that pays it, with the
 * purchase's secret this browser keeps ({@see OptionPayments}), as a QR code, and Done back to the page the
 * change was made from. The registration keeps its option until it is paid. Where this browser keeps no
 * secret for the purchase, it goes back to that page.
 */
final readonly class ShowOptionPaymentCode
{
    /** The page's title. */
    public const string TITLE = 'Pay for the change';

    /**
     * @param  OptionPayments  $payments  The purchase's secret.
     * @param  UrlGenerator  $urls  The address the code opens, and the page Done goes back to.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private OptionPayments $payments,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the page the change was made from and its session.
     * @param  string  $purchaseId  The purchase, from the path.
     */
    public function __invoke(Request $request, string $purchaseId): Response|RedirectResponse
    {
        $place = OptionChangePlace::tryFrom(FormInput::query($request, OptionChangePlace::FIELD) ?? '') ?? OptionChangePlace::Registrations;
        [$route, $parameters] = $place->back(FormInput::query($request, OptionChangePlace::EVENT) ?? '');
        $back = $place === OptionChangePlace::Registrations || ($parameters['sessionId'] ?? '') !== '' ? $this->urls->route($route, $parameters) : $this->urls->route('portal.registrations');
        $secret = $this->payments->secretOf($purchaseId);
        if ($secret === null) {
            return new RedirectResponse($back, 303);
        }

        return new Response($this->views->make('portal.registrations.optionCode', [
            'title' => self::TITLE,
            'address' => $this->urls->route('optionPayment.land', ['purchaseId' => $purchaseId, 'secret' => $secret]),
            'back' => $back,
            'words' => OptionChangeWords::CODE_WORDS,
        ])->render());
    }
}
