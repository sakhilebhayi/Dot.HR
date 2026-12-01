<x-app-layout>
<div class="page-pad" style="padding:2rem clamp(1.1rem,4vw,2.5rem) 3rem;">
    <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:1.5rem;flex-wrap:wrap;gap:1rem;">
        <div>
            <h1 style="margin:0 0 0.2rem;">Positions</h1>
            <p class="dot-note" style="margin:0;">Roles in this team and how many people hold each. A position describes work, not a person.</p>
        </div>
        @can('create', App\Models\Position::class)
        <a href="{{ route('positions.create') }}" class="dot-btn dot-btn-primary">
            <span class="material-symbols-rounded" style="font-size:16px;">add</span>
            Add position
        </a>
        @endcan
    </div>

    <x-flash />

    <div class="dot-card table-scroll" tabindex="0" role="region" aria-label="Positions" style="overflow-x:auto;">
        <table style="width:100%;border-collapse:collapse;font-size:0.83rem;">
            <thead>
                <tr style="border-bottom:1px solid var(--rg-rule);">
                    <th class="dot-th">Title</th>
                    <th class="dot-th">Department</th>
                    <th class="dot-th" style="text-align:right;">People</th>
                    @can('create', App\Models\Position::class)<th class="dot-th"></th>@endcan
                </tr>
            </thead>
            <tbody>
                @forelse ($positions as $position)
                <tr style="border-bottom:1px solid var(--rg-rule);">
                    <td class="dot-td" style="color:var(--rg-ink);font-weight:600;">{{ $position->title }}</td>
                    <td class="dot-td" style="color:var(--rg-muted);">{{ $position->department ?? '—' }}</td>
                    <td class="dot-td dot-figure" style="text-align:right;color:var(--rg-muted);">{{ $position->employees_count }}</td>
                    @can('update', $position)
                    <td class="dot-td" style="text-align:right;white-space:nowrap;">
                        <a href="{{ route('positions.edit', $position) }}" class="dot-btn dot-btn-ghost">Edit</a>
                    </td>
                    @endcan
                </tr>
                @empty
                <tr><td colspan="4" class="dot-td" style="padding:1.5rem 1rem;color:var(--rg-muted);text-align:center;">No positions yet.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
</x-app-layout>
