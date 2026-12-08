<x-app-layout>
<div class="page-pad" style="padding:2rem clamp(1.1rem,4vw,2.5rem) 3rem;max-width:640px;">
    <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:1.5rem;gap:1rem;">
        <div>
            <h1 style="margin:0 0 0.2rem;">{{ $leaveRequest->employee->fullName() }}</h1>
            <p class="dot-note" style="margin:0;">
                @if ($canSeeReason){{ $leaveRequest->typeLabel() }} &middot; @endif
                {{ $leaveRequest->start_date->format('M j') }}&ndash;{{ $leaveRequest->end_date->format('M j, Y') }}
                @if ($leaveRequest->half_day) &middot; {{ $leaveRequest->half_day === 'am' ? 'morning' : 'afternoon' }} only @endif
                &middot; {{ rtrim(rtrim(number_format($leaveRequest->workingDays(), 1), '0'), '.') ?: '0' }} working day(s)
            </p>
        </div>
        <span class="dot-badge {{ ['approved' => 'dot-badge-ok', 'pending' => 'dot-badge-warn', 'denied' => 'dot-badge-bad'][$leaveRequest->status] ?? 'dot-badge-muted' }}">{{ ucfirst($leaveRequest->status) }}</span>
    </div>

    <x-flash />

    <div class="dot-card" style="padding:1.5rem;margin-bottom:1.5rem;">
        <div class="dot-label">Reason</div>
        @if ($canSeeReason)
            <div style="color:var(--rg-ink);font-size:0.85rem;white-space:pre-line;">{{ $leaveRequest->reason ?: '—' }}</div>
        @else
            <div class="dot-note">Not shown to your role. HR administrators and the employee can read it.</div>
        @endif

        <div class="dot-label" style="margin-top:1rem;">Requested by</div>
        <div style="color:var(--rg-ink);font-size:0.85rem;">{{ $leaveRequest->requestedBy?->name ?? 'A former user' }}</div>

        @if ($leaveRequest->reviewedBy)
        <div class="dot-label" style="margin-top:1rem;">Decided by</div>
        <div style="color:var(--rg-ink);font-size:0.85rem;">{{ $leaveRequest->reviewedBy->name }} on {{ $leaveRequest->reviewed_at->format('M j, Y') }}</div>
        @endif
    </div>

    @if ($leaveRequest->status === 'pending')
        @if ($decision->allowed())
        @if ($decidesOwn)
            <p class="dot-note" style="margin:0 0 0.75rem;">This is your own leave. You are the only admin, so you decide it, and your decision is kept in the audit log.</p>
        @endif
        <div style="display:flex;gap:0.75rem;">
            <form method="POST" action="{{ route('leave-requests.approve', $leaveRequest) }}">
                @csrf
                <button type="submit" class="dot-btn dot-btn-primary">Approve</button>
            </form>
            <form method="POST" action="{{ route('leave-requests.deny', $leaveRequest) }}">
                @csrf
                <button type="submit" class="dot-btn dot-btn-danger">Deny</button>
            </form>
        </div>
        @elseif ($decision->message())
            <p class="dot-note" style="margin:0;">This is your own leave, so another admin approves or denies it.</p>
        @endif

        @if ($canCancel)
        <form method="POST" action="{{ route('leave-requests.cancel', $leaveRequest) }}" style="margin-top:0.75rem;" data-confirm="Cancel this request?">
            @csrf
            <button type="submit" class="dot-btn dot-btn-ghost">Cancel request</button>
        </form>
        @endif
    @endif

    @can('revoke', $leaveRequest)
    {{-- EA-7 (F-06): approved leave can be taken back, with a reason the person sees. --}}
    <form method="POST" action="{{ route('leave-requests.revoke', $leaveRequest) }}" class="dot-card dot-card--pad" style="margin-top:1.25rem;display:grid;gap:8px;max-width:560px;">
        @csrf
        <label for="revoke-reason">Take back this approved leave</label>
        <textarea id="revoke-reason" name="reason" class="dot-input" rows="2" maxlength="500" required aria-describedby="revoke-help">{{ old('reason') }}</textarea>
        <p id="revoke-help" class="dot-note" style="margin:0;">They see this reason under their bell, and the days go back to their balance.</p>
        @error('reason')<p class="rg-field-error" role="alert">{{ $message }}</p>@enderror
        <div><button type="submit" class="dot-btn dot-btn-danger">Take back leave</button></div>
    </form>
    @endcan

    @if ($canDelete)
    <form method="POST" action="{{ route('leave-requests.destroy', $leaveRequest) }}" style="margin-top:1.5rem;" data-confirm="Remove this leave record? It is kept for {{ config('hr.retention_days') }} days, then deleted for good.">
        @csrf
        @method('DELETE')
        <button type="submit" class="dot-btn dot-btn-danger">Remove record</button>
    </form>
    @endif
</div>
</x-app-layout>
