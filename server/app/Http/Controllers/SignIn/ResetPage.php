<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn;

use App\Enums\SignInPages\LinkKind;
use App\Http\Requests\SignInPages\AddressRequest;
use App\Jobs\SignInPages\SendSignInLink;
use App\Support\SignInPages\SignInPagesAddresses;
use App\Support\SignInPages\SignInPagesQueue;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Routing\Redirector;

/**
 * The page that asks for a link to set a new password (docs/design.md SEC-16, SEC-20): it answers at
 * once, and the same for every address, and leaves whether to send the link to a job, so the page does
 * the same work whether or not the address is on file. A new link leaves any older one working.
 */
final readonly class ResetPage extends SignInPageController
{
    /**
     * @param  Factory  $views  Draws the pages.
     * @param  Redirector  $redirect  Sends the browser on.
     * @param  Dispatcher  $jobs  Pushes the job that sends the link.
     * @param  SignInPagesQueue  $queue  The queue it goes on.
     */
    public function __construct(
        Factory $views,
        Redirector $redirect,
        private Dispatcher $jobs,
        private SignInPagesQueue $queue,
    ) {
        parent::__construct($views, $redirect);
    }

    /**
     * The page.
     */
    public function show(): Response
    {
        return $this->page('signIn.reset');
    }

    /**
     * Ask for the link.
     *
     * @param  AddressRequest  $form  The address.
     */
    public function send(AddressRequest $form): RedirectResponse
    {
        $this->jobs->dispatch((new SendSignInLink($form->address(), LinkKind::Reset))->onQueue($this->queue->name));

        return $this->onTo(SignInPagesAddresses::LINK_SENT);
    }
}
