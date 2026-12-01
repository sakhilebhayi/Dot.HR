<x-app-layout>
<div class="page-pad" style="max-width:860px;">
    <h1 class="rg-greet">
        @if ($unread === 0)
            You are up to date.
        @else
            <em>{{ $unread }} {{ Str::plural('notice', $unread) }}</em> not read yet.
        @endif
    </h1>
    <p class="rg-sub">Everything Dot.HR has told you, newest first. Opening a notice takes you to what it is about.</p>

    <x-flash />

    @if ($unread > 0)
        <form method="POST" action="{{ route('notifications.read-all') }}" style="margin-bottom:12px;">
            @csrf
            <button type="submit" class="dot-btn">Mark all read</button>
        </form>
    @endif

    <div class="dot-card dot-card--pad">
        @forelse ($notifications as $notification)
            <a href="{{ route('notifications.open', $notification->id) }}" class="rg-entry" style="text-decoration:none;color:inherit;">
                <div style="min-width:0;">
                    <h2 class="rg-entry__title">{{ $notification->data['title'] ?? 'Notification' }}</h2>
                    <div class="m">{{ $notification->data['message'] ?? '' }} · {{ $notification->created_at->diffForHumans() }}</div>
                </div>
                @if (! $notification->read_at)
                    <span class="dot-badge dot-badge-warn">New</span>
                @endif
            </a>
        @empty
            <p class="dot-note" style="margin:0;">No notifications yet. Leave decisions, requests and anything HR shares with you appear here.</p>
        @endforelse
    </div>

    <div style="margin-top:12px;">{{ $notifications->links() }}</div>

    <section class="dot-card dot-card--pad" style="margin-top:20px;" aria-labelledby="email-prefs">
        <h2 id="email-prefs" style="margin-top:0;">Email</h2>
        <form method="POST" action="{{ route('notifications.preferences') }}" style="display:grid;gap:10px;">
            @csrf
            <input type="hidden" name="email_optional_updates" value="0">
            <label style="display:flex;gap:8px;align-items:flex-start;font-weight:400;">
                <input type="checkbox" name="email_optional_updates" value="1" @checked($optionalEmail)>
                <span>Email me optional updates too: training and learning, feedback rounds, shift swaps and certification reminders.</span>
            </label>
            <p class="dot-note" style="margin:0;">Notices about your employment (leave, requests, documents, cases, plans, leaving, timesheets and job applications) always reach you.</p>
            <div><button type="submit" class="dot-btn">Save</button></div>
        </form>
        @if ($emailStatus)
            <p class="dot-note" style="margin:14px 0 0;"><strong>HR emails for this business:</strong> {{ $emailStatus }}.</p>
        @endif
    </section>
</div>
</x-app-layout>
