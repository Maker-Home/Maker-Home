{{--
    The page a session walk-in code leads to when it no longer works
    (App\Http\Controllers\Public\Sessions\ShowWalkInNotWorking): that it no longer works, and to ask the
    instructor for a new one.
--}}
@use('App\Http\Controllers\Public\Sessions\ShowWalkInNotWorking')
<x-layouts.public :title="ShowWalkInNotWorking::TITLE" width="reading">
    <x-page-header :title="ShowWalkInNotWorking::TITLE" />
    <p data-testid="walkInNotWorking">{{ ShowWalkInNotWorking::WHAT_TO_DO }}</p>
</x-layouts.public>
