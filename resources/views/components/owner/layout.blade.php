@props(['title', 'wide' => false])
<x-layouts.app :title="$title" :wide="$wide">
    <div @class(['owner-page', 'owner-settings' => $wide])>
        <header class="owner-hero">
            <p class="owner-eyebrow">TRADEMINATOR · SERVER OWNER</p>
            <h1>{{ $title }}</h1>
            @if (Route::has('owner.news'))<a href="{{ route('owner.news') }}">News Intelligence</a>@endif
            @if (Route::has('owner.server-settings'))<a href="{{ route('owner.server-settings') }}">Server settings</a>@endif
            <p>Global operations and account management · Times in <x-timezone-label /></p>
        </header>
        @if(session('status'))<div class="owner-notice" role="status">{{ session('status') }}</div>@endif
        @if($errors->any())
            <div class="owner-notice owner-warning" role="alert"><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
        @endif
        {{ $slot }}
    </div>
</x-layouts.app>
