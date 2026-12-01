<x-app-layout>
    <x-slot name="title">{{ $team->name }} settings</x-slot>
    <div class="page-pad" style="max-width:980px;">
        <h1>{{ $team->name }}</h1>
        <p class="rg-sub">
            @if ($team->isInfoDotCompany())
                Who belongs to this business here. People and their roles come from InfoDot: add, remove or change someone there and Dot.HR follows.
            @else
                Who belongs to this workspace and what each person can do.
            @endif
        </p>
        <div>
            @livewire('teams.update-team-name-form', ['team' => $team])

            @livewire('teams.team-member-manager', ['team' => $team])

            @if (Gate::check('delete', $team) && ! $team->personal_team)
                <x-section-border />

                @livewire('teams.delete-team-form', ['team' => $team])
            @endif
        </div>
    </div>
</x-app-layout>
