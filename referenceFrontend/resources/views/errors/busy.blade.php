{{--
    A request that waited too long for another request of the same browser to finish (config/session.php):
    nothing was done, and the person tries again. It is not an error page: nothing failed. It is drawn
    while the other request holds the browser's session, so it asks the API nothing: it passes the
    system's own name, where the page shell would read the organization's with the browser's sign-in,
    which only the request that holds the session may renew.
--}}
<x-layouts.public title="Try again" :site-name="\App\Services\Admin\OrganizationTime::NO_NAME">
    <div class="page-header d-print-none">
        <h1 class="page-title">Try again</h1>
    </div>
    <div class="card" data-testid="busy">
        <div class="card-body">
            <p class="mb-0">Another page you opened in this browser was still being answered, so nothing was done here. Wait a moment and try again.</p>
        </div>
    </div>
</x-layouts.public>
