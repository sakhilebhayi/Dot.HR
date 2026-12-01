<x-app-layout>
<div class="page-pad" style="max-width:760px;">
    <h1>My work</h1>
    <p class="rg-sub">Your leave, documents, tasks and requests at {{ $team->name }} live here once your account is linked to your employee record.</p>

    <div class="dot-card dot-card--pad">
        <h2 style="font-size:16px;font-weight:500;margin:0 0 6px;">Your account is not linked to an employee record here yet</h2>
        <p style="margin:0 0 10px;">It links by itself when you sign in, if {{ $team->name }}'s HR record for you has the same email address as your account ({{ auth()->user()->email }}).</p>
        @if ($isAdmin)
            <p class="dot-note" style="margin:0;">You manage this business. Add yourself under <a href="{{ route('employees.create') }}">Employees</a> with that address, or open your record and link it to your account.</p>
        @else
            <p class="dot-note" style="margin:0;">If HR has you under a different address, ask them to correct it or link your record to your account.</p>
        @endif
    </div>
</div>
</x-app-layout>
