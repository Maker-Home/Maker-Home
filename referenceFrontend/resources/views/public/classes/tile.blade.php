{{--
    One card of the visitor's Classes page (App\Http\Controllers\Public\Classes\PublicProgramCard), as the
    catalog's groups draw it (public.classes.groups): the kit's tile of a program, a link to its own page,
    its picture loaded late where $lazy is set.
--}}
<x-feature::sessions.program-tile :card="$card" :lazy="$lazy" />
