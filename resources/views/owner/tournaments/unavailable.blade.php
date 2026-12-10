<x-owner.layout :title="$title">
    @include('owner.tournaments.nav', ['active' => null])
    <section class="owner-panel">
        <div class="owner-notice owner-warning" role="alert">Recorded evidence could not be verified or exceeds the read budget. No ranking, qualification or paper performance is presented.</div>
        <p>Record: <code>{{ $id }}</code></p>
        <p class="owner-muted">Inspect the private CLI report and server logs. This page does not repair or change evidence.</p>
    </section>
</x-owner.layout>
