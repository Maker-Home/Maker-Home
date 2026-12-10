{{--
    The Feedback button (docs/design.md ADM-19), drawn by the page shell on every page for a person signed in
    through this browser and on no other page, nor at a kiosk: the Feedback widget's stub, loaded deferred from
    the frontend's own address (App\Support\FeedbackWidget), which sends a report to the frontend's endpoint
    (routes/web/feedback.php) with the form's secret, the project and the release the frontend runs; and a
    very small blue button of the kit's primary colour floating at the bottom right, which opens the widget's
    panel (`data-feedback`). The panel takes the same blue through --feedback-accent (public/assets/app.css).
    Nothing is drawn where the widget's package is not installed, nor while the organization's setting
    `feedbackButton` is off, read from readOrganization as the shell already reads it once a request
    (App\Services\Admin\OrganizationTime), with no call of its own. Where that read fails, the button is
    drawn as the setting starts. The endpoint keeps taking reports whatever the setting says.
--}}
@props(['kiosk' => false])
@php
    $stub = ! $kiosk && request()->hasSession() && app(\App\Services\SignIn\SignedInSession::class)->isSignedIn() ? app(\App\Support\FeedbackWidget::class)->stubAddress() : null;
    if ($stub !== null) {
        try {
            $buttonOn = app(\App\Services\Admin\OrganizationTime::class)->organization()?->feedbackButton ?? true;
        } catch (\RuntimeException $failure) {
            report($failure);
            $buttonOn = true;
        }
        $stub = $buttonOn ? $stub : null;
    }
@endphp
@if ($stub !== null)
    <script src="{{ $stub }}" defer data-endpoint="{{ route('feedback.send', [], false) }}" data-project="referenceFrontend" data-release="{{ app(\App\Support\CheckoutVersion::class)->commit() ?? '' }}" data-fields="{{ json_encode(['_token' => csrf_token()], JSON_THROW_ON_ERROR) }}"></script>
    <x-button variant="primary" testid="feedbackButton" class="mh-feedback-button" type="button" data-feedback>Feedback</x-button>
@endif
