@if (session('status'))
<div class="dot-flash dot-flash-ok" role="status">{{ session('status') }}</div>
@endif
@if (session('error'))
<div class="dot-flash dot-flash-err" role="alert">{{ session('error') }}</div>
@endif
@if (session('warning'))
<div class="dot-flash dot-flash-warn" role="status">{{ session('warning') }}</div>
@endif
