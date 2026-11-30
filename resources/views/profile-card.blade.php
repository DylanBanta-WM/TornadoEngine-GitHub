{{-- On Profile, for people who can publish modules: their own GitHub account, used in place of the district's. --}}
@can('github.publish')
    @include('github::account', ['for' => 'me'])
@endcan
