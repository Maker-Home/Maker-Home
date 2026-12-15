{{--
    One session's page when the API refused to read it for a reason other than its not being there or its
    audience (App\Http\Controllers\Public\Sessions\ShowSession): a draft or a private session the caller may not
    view, a limit, or the server unable to answer now. The refusal is the server's own words, in the member's
    layout for a person signed in and in the public layout for a visitor, whose header offers sign-in that
    comes back to the session, at the reading width. $refusal is App\Support\Api\ShownRefusal.
--}}
@if ($signedIn)
    <x-layouts.portal title="Classes and events" width="reading">
        <x-page-header title="Classes and events" />
        <x-refusal :refusal="$refusal" />
    </x-layouts.portal>
@else
    <x-layouts.public title="Classes and events" width="reading" :site-name="$organizationName" :sign-in-return-to="$here">
        <x-page-header title="Classes and events" />
        <x-refusal :refusal="$refusal" />
    </x-layouts.public>
@endif
