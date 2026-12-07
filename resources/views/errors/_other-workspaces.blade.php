{{-- The person's own other workspaces, by name only, each a one-click switch. Shared by the pages that close a workspace
     (not-entitled, and platform-unavailable when a company is held closed). --}}
@if ($workspaces->isNotEmpty())
    <div style="border-top: 1px solid var(--line); padding-top: 24px; margin-top: -24px;">
        <p style="font-size: 15px; line-height: 1.6; color: var(--ink-soft); margin: 0 0 8px;">Or carry on in another of your workspaces:</p>
        <ul style="list-style: none; margin: 0; padding: 0; display: flex; flex-wrap: wrap; justify-content: center; gap: 0 20px;">
            @foreach ($workspaces as $workspace)
                <li>
                    <form method="POST" action="{{ route('current-team.update') }}" style="margin: 0;">
                        @method('PUT')
                        @csrf
                        <input type="hidden" name="team_id" value="{{ $workspace->id }}">
                        <button type="submit" class="ne-quiet" style="color: var(--ink); font-size: 15px; font-weight: 600; padding: 12px 0; max-width: 100%; overflow-wrap: anywhere;"><span class="link-underline" style="padding-bottom: 1px;">{{ $workspace->personal_team ? 'Your personal workspace' : $workspace->name }}</span></button>
                    </form>
                </li>
            @endforeach
        </ul>
    </div>
@endif
