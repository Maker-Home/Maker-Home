{{--
    A program's page for a visitor when the API refused to read it for a reason other than its not being there
    (App\Http\Controllers\Public\Classes\ShowPublicProgram): a program for members, a limit, or the server unable
    to answer now. The refusal is the server's own words, in the public layout, whose header offers sign-in
    that comes back to the member's page of the program, at the reading width. $refusal is
    App\Support\Api\ShownRefusal.
--}}
@use('App\Http\Controllers\Public\Classes\ShowClasses')
<x-layouts.public :title="ShowClasses::TITLE" width="reading" :site-name="$organizationName" :sign-in-return-to="$signInReturnTo">
    <x-page-header :title="ShowClasses::TITLE" :back="$back" back-label="Classes" />
    <x-refusal :refusal="$refusal" />
</x-layouts.public>
