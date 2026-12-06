@if (session('status'))
    <div class="alert-success alert mb-5" role="status">{{ session('status') }}</div>
@endif
@if (session('error'))
    <div class="alert-error alert mb-5" role="alert">{{ session('error') }}</div>
@endif
