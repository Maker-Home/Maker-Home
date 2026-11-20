<?php

declare(strict_types=1);

namespace App\Http\Controllers\Hardware;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;

/**
 * The screen a browser that is hardware shows for its type (docs/design.md HW-13): one class for each
 * type that has one, named by the type's value in {@see ShowHardware::screens()}, each with its own view.
 * It reads what it draws through the hardware's own client, and decides nothing about the type.
 */
interface HardwareScreen
{
    /**
     * The hardware's page, as its type draws it.
     *
     * @param  ApiClient  $api  The client whose every call is the hardware's.
     * @param  ?int  $pace  The hardware's pace in seconds, as the server answered it; null where it gave none.
     * @param  ?Refusal  $unread  The refusal of the hardware's read of itself, where this load's read was
     *                            refused and the screen is drawn from what was answered before; null where
     *                            it was answered.
     */
    public function draw(ApiClient $api, ?int $pace, ?Refusal $unread): Response|RedirectResponse;
}
