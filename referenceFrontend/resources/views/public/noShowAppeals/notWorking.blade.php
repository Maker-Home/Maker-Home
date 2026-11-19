{{--
    The page a no-show's appeal link leads to when it no longer stands
    (App\Http\Controllers\Public\NoShowAppeals\ShowNoShowAppealLinkNotWorking, EVT-22, SEC-32): that the
    link can't be used, that an appeal already sent will be decided and told, and the way to sign in to see it.
--}}
@use('App\Http\Controllers\Public\NoShowAppeals\ShowNoShowAppealLink')
<x-layouts.public :title="ShowNoShowAppealLink::TITLE" width="reading">
    <x-page-header :title="ShowNoShowAppealLink::TITLE" />
    <x-card title="What you can do" id="noShowAppealNotWorkingTitle" testid="noShowAppealLinkNotWorking">
        <p data-testid="noShowAppealLinkNotWorkingWords">This link can't be used any more. If you already sent an appeal, you'll be told when it is decided. You can also sign in to see it.</p>
        <a class="btn btn-primary" href="{{ route('signIn.start', ['returnTo' => '/portal/registrations']) }}" data-testid="noShowAppealLinkSignIn">Sign in</a>
    </x-card>
</x-layouts.public>
