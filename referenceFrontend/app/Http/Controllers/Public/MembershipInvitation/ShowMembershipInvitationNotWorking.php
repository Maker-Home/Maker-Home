<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\MembershipInvitation;

use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * The page an invitation's link answers with, at its own address or the invitation's page, when it does not
 * work (docs/design.md MEM-2, SEC-32), whatever the cause: it was answered, canceled, or ran out, or was never
 * one. It calls nothing, and says what to do.
 */
final readonly class ShowMembershipInvitationNotWorking
{
    /** The page's title. */
    public const string TITLE = 'This invitation no longer works';

    /**
     * @param  Factory  $views  Blade.
     */
    public function __construct(private Factory $views) {}

    /**
     * The page.
     */
    public function __invoke(): Response
    {
        return new Response($this->views->make('public.membershipInvitation.notWorking')->render(), 200, ['Cache-Control' => 'no-store, private']);
    }
}
