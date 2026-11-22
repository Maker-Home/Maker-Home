{{--
    The one dialog that asks a person to confirm it is them (docs/design.md SEC-59, SEC-21, D200), drawn
    by the server open over the page it belongs to (App\Support\Admin\ConfirmDialog). It says in the
    server's own words what is about to be done, and offers the ways the API answered, each an ordinary
    form that sends the state, the way and the answer to the kept form's own address with its method, or
    to /confirm for a page. Without script it is a box at the top of the page and every way but a passkey
    works; assets/confirm.js opens it as a modal and sends Escape to Cancel, assets/sendOnce.js, which
    every page loads, switches a button off once it is pressed, and assets/passkey.js answers a passkey's
    challenge. Where a set-up is due it says so, of a role to a person who holds one and of taking a class's
    attendance to one who only teaches. Its heading names what it asks for (App\Support\SignIn\ConfirmHeading):
    a password, a code, a passkey, or "Confirm it is you" where it offers more than one. No field is ever drawn with a value
    but the state and the way. Cancel drops the kept form. The dialog is a page of its own by the rules of
    acting in place, so each of its forms is marked data-mh-page (the passkey's by its own mark) and none
    names a part.
--}}
@props(['dialog'])
@php
    $state = $dialog->state;
    $title = $dialog->setUpDue ? 'Set up a second factor' : \App\Support\SignIn\ConfirmHeading::for($dialog->ways);
    $ways = \App\ApiClient\AuthenticationWay::class;
    $codeWays = [
        'authenticatorCode' => ['region' => 'With a code from your authenticator app', 'label' => 'The code your app shows now', 'mode' => 'numeric', 'complete' => 'one-time-code'],
        'recoveryCode' => ['region' => 'With a recovery code', 'label' => 'Recovery code', 'mode' => 'text', 'complete' => 'off'],
        'password' => ['region' => 'With your password', 'label' => 'Password', 'mode' => null, 'complete' => 'current-password'],
    ];
@endphp
<dialog open class="mh-confirm" id="{{ \App\Services\Admin\Reauthentications::DIALOG_ID }}" data-mh-confirm data-testid="confirmDialog" aria-labelledby="confirmTitle">
    <div class="modal-content">
        <div class="modal-header">
            <h2 class="modal-title" id="confirmTitle">{{ $title }}</h2>
        </div>
        <div class="modal-body">
            @if ($dialog->action !== null)
                <p data-testid="reauthentication-action">{{ $dialog->action }}</p>
                @if ($dialog->records !== [])
                    <ul>
                        @foreach ($dialog->records as $record)
                            <li>{{ $record }}</li>
                        @endforeach
                    </ul>
                @endif
            @else
                <p data-testid="reauthentication-action">Your admin session has expired after a while without use. Confirm it is you to restore your admin access, and what you asked is done.</p>
            @endif

            @if ($dialog->error !== null)
                <div class="alert alert-danger" role="alert" data-testid="confirmError">
                    <p class="mb-0">{{ $dialog->error }}</p>
                    @foreach ($dialog->errorFields as $fieldMessage)
                        <p class="mb-0">{{ $fieldMessage }}</p>
                    @endforeach
                </div>
            @endif

            @if ($dialog->setUpDue)
                @if (app(\App\Services\Admin\CurrentPerson::class)->holdsRolePermission())
                    <p data-testid="setUpDue">Your role asks for a second factor, and you have none yet. Set one up, then do what you asked again.</p>
                @else
                    <p data-testid="setUpDue">You need a second factor to take attendance for a class you teach, and you have none yet. Set one up, then do what you asked again.</p>
                @endif
                <a class="btn btn-primary" href="/portal/security/secondFactors">Set up a second factor</a>
            @else
                @foreach ($codeWays as $way => $words)
                    @if ($dialog->offers($ways::from($way)))
                        <section class="mb-3" aria-labelledby="confirmRegion-{{ $way }}">
                            <h3 class="h4" id="confirmRegion-{{ $way }}">{{ $words['region'] }}</h3>
                            <form method="post" action="{{ $dialog->sendTo }}" data-mh-page>
                                @csrf
                                @if ($dialog->method !== 'POST')
                                    @method($dialog->method)
                                @endif
                                <input type="hidden" name="{{ \App\Services\Admin\Reauthentications::STATE_FIELD }}" value="{{ $state }}">
                                <input type="hidden" name="{{ \App\Services\Admin\Reauthentications::WAY_FIELD }}" value="{{ $way }}">
                                @if ($dialog->passwordInUse)
                                    <div class="mb-2">
                                        <label class="form-label" for="confirmInUse-{{ $way }}">Current password</label>
                                        <input class="form-control" type="password" id="confirmInUse-{{ $way }}" name="{{ \App\Services\Admin\Reauthentications::PASSWORD_IN_USE_FIELD }}" autocomplete="current-password" required>
                                    </div>
                                @endif
                                <div class="mb-2">
                                    <label class="form-label" for="confirmAnswer-{{ $way }}">{{ $words['label'] }}</label>
                                    <input class="form-control" type="{{ $way === 'password' ? 'password' : 'text' }}" id="confirmAnswer-{{ $way }}" name="{{ \App\Services\Admin\Reauthentications::ANSWER_FIELD }}" autocomplete="{{ $words['complete'] }}" @if ($words['mode'] !== null) inputmode="{{ $words['mode'] }}" @endif required>
                                </div>
                                <button type="submit" class="btn btn-primary">Confirm</button>
                            </form>
                            @if ($way === 'recoveryCode' && $dialog->elsewhere)
                                <p class="mt-2 mb-0" data-testid="passkeyElsewhere">Your passkeys belong to the sign-in pages at another address, so they cannot be used here. Use a recovery code, or set up a passkey on this site once you are in.</p>
                            @endif
                        </section>
                    @endif
                @endforeach

                @if ($dialog->offers($ways::PasskeyOrSecurityKey) && $dialog->passkeyOptions !== null)
                    <section class="mb-3" aria-labelledby="confirmRegion-passkey">
                        <h3 class="h4" id="confirmRegion-passkey">With your passkey or security key</h3>
                        <form method="post" action="{{ $dialog->sendTo }}" data-mh-passkey="get" data-mh-passkey-options="{{ $dialog->passkeyOptions }}">
                            @csrf
                            @if ($dialog->method !== 'POST')
                                @method($dialog->method)
                            @endif
                            <input type="hidden" name="{{ \App\Services\Admin\Reauthentications::STATE_FIELD }}" value="{{ $state }}">
                            <input type="hidden" name="{{ \App\Services\Admin\Reauthentications::WAY_FIELD }}" value="passkeyOrSecurityKey">
                            <input type="hidden" name="{{ \App\Services\Admin\Reauthentications::ANSWER_FIELD }}" value="">
                            @if ($dialog->passwordInUse)
                                <div class="mb-2">
                                    <label class="form-label" for="confirmInUse-passkey">Current password</label>
                                    <input class="form-control" type="password" id="confirmInUse-passkey" name="{{ \App\Services\Admin\Reauthentications::PASSWORD_IN_USE_FIELD }}" autocomplete="current-password" required>
                                </div>
                            @endif
                            <p class="text-danger" data-mh-passkey-problem hidden></p>
                            <noscript><p>JavaScript is disabled in this browser, so a passkey cannot be used. Use another way.</p></noscript>
                            <p class="text-secondary">A passkey cannot be used on a development machine reached by an IP address.</p>
                            <button type="submit" class="btn btn-primary">Use your passkey</button>
                        </form>
                    </section>
                @endif

                @php
                    $linkFor = $dialog->offers($ways::EmailedLink) && ! $dialog->passwordInUse ? app(\App\Services\Admin\Reauthentications::class)->waitingUnder($state) : null;
                @endphp
                @if ($linkFor !== null && $linkFor->reauthenticationId !== null)
                    <section class="mb-3" aria-labelledby="confirmRegion-link">
                        <h3 class="h4" id="confirmRegion-link">With a link sent to your email</h3>
                        <form method="post" action="{{ route('confirmLink.request', [], false) }}" data-mh-page>
                            @csrf
                            <input type="hidden" name="{{ \App\Http\Controllers\ConfirmLink\RequestReauthenticationLink::REAUTHENTICATION_FIELD }}" value="{{ $linkFor->reauthenticationId }}">
                            <button type="submit" class="btn btn-secondary">Email me a link</button>
                        </form>
                    </section>
                @endif

                @if ($dialog->ways === [])
                    <p data-testid="noWayHere">
                        @if ($dialog->elsewhere)
                            Your passkeys belong to the sign-in pages at another address, so they cannot be used here, and you have no recovery code left. Ask a system admin to reset your second factor.
                        @else
                            There is no way to confirm it is you on this site. Ask a system admin for help.
                        @endif
                    </p>
                @endif
            @endif
        </div>
        <div class="modal-footer">
            <a class="btn btn-link" href="{{ route('confirm.cancel', ['state' => $state]) }}" data-mh-confirm-cancel>Cancel</a>
        </div>
    </div>
</dialog>
