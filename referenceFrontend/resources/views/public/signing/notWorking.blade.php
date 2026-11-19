{{--
    The page a code or a link to sign the waiver leads to when it no longer works
    (App\Http\Controllers\Public\Signing\ShowSigningNotWorking): that it no longer works, and to ask the
    instructor for a new code.
--}}
@use('App\Http\Controllers\Public\Signing\ShowSigningNotWorking')
<x-layouts.public :title="ShowSigningNotWorking::TITLE" width="reading">
    <x-page-header :title="ShowSigningNotWorking::TITLE" />
    <p data-testid="signingNotWorking">{{ ShowSigningNotWorking::WHAT_TO_DO }}</p>
</x-layouts.public>
