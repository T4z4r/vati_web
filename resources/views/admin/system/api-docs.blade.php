@extends('layouts.admin')
@section('title', __('API Documentation'))
@section('content')
<style>
    .docs-wrap { max-width: 1100px; margin: 0 auto; }
    .docs-hero { padding: 28px; border-radius: 16px; color: #fff; background: linear-gradient(120deg,#102a43,#176b87); margin-bottom: 22px; }
    .docs-hero h1 { margin: 0 0 8px; font-size: 1.8rem; }
    .docs-hero p { margin: 0; opacity: .86; }
    .docs-card { background: #fff; border: 1px solid #e5eaf0; border-radius: 12px; padding: 22px; margin-bottom: 18px; }
    .docs-card h2 { font-size: 1.1rem; margin: 0 0 14px; }
    .docs-table { width:100%; border-collapse:collapse; }
    .docs-table th,.docs-table td { text-align:left; padding:10px 12px; border-bottom:1px solid #edf0f3; vertical-align:top; }
    .docs-table th { color:#536475; font-size:.8rem; text-transform:uppercase; }
    .method { display:inline-block; min-width:58px; text-align:center; padding:3px 7px; border-radius:5px; font-weight:700; font-size:.75rem; background:#e6f6ef; color:#167448; }
    .method.post,.method.put,.method.patch,.method.delete { background:#fff2df;color:#9a5a00; }
    code { color:#145c77; }
</style>
<div class="docs-wrap">
    <div class="docs-hero">
        <h1>{{ __('API Documentation') }}</h1>
        <p>{{ __('VATI REST API v1 reference. All endpoints use JSON unless a file upload is specified.') }}</p>
    </div>
    <div class="docs-card">
        <h2>{{ __('Getting started') }}</h2>
        <p>{{ __('Base URL') }}: <code>{{ url('/api/v1') }}</code></p>
        <p>{{ __('Send') }} <code>Accept: application/json</code> {{ __('with every request. Authenticated routes require a Sanctum bearer token:') }} <code>Authorization: Bearer &lt;token&gt;</code>.</p>
        <p>{{ __('Login with') }} <code>POST /auth/login</code> {{ __('to obtain a token. Public routes include login, password reset, and app update information. Protected routes return 401 without a valid token; permissions may return 403.') }}</p>
        <p class="mb-0">{{ __('For an interactive API client, use the maintained Postman collection in the project postman folder.') }}</p>
    </div>
    <div class="docs-card">
        <h2>{{ __('Authentication and app') }}</h2>
        <table class="docs-table"><thead><tr><th>{{ __('Method') }}</th><th>{{ __('Endpoint') }}</th><th>{{ __('Description') }}</th></tr></thead><tbody>
            <tr><td><span class="method post">POST</span></td><td><code>/auth/login</code></td><td>{{ __('Authenticate and receive an API token.') }}</td></tr>
            <tr><td><span class="method post">POST</span></td><td><code>/auth/forgot-password</code></td><td>{{ __('Request a password reset link.') }}</td></tr>
            <tr><td><span class="method post">POST</span></td><td><code>/auth/reset-password</code></td><td>{{ __('Reset a password with a valid token.') }}</td></tr>
            <tr><td><span class="method get">GET</span></td><td><code>/app/latest</code></td><td>{{ __('Get the latest mobile app release.') }}</td></tr>
            <tr><td><span class="method get">GET</span></td><td><code>/app/update-check</code></td><td>{{ __('Check whether an app update is available.') }}</td></tr>
        </tbody></table>
    </div>
    <div class="docs-card">
        <h2>{{ __('API resources') }}</h2>
        <table class="docs-table"><thead><tr><th>{{ __('Resource') }}</th><th>{{ __('Common endpoints') }}</th><th>{{ __('Description') }}</th></tr></thead><tbody>
            @foreach([
                ['Dashboard', 'GET /dashboard', 'Operational summary and metrics.'],
                ['Members', 'GET, POST /members · GET, PUT /members/{member}', 'Member records, KYC, photos, documents and passbooks.'],
                ['Groups', 'GET, POST /groups · GET, PUT /groups/{group}', 'Groups and group portfolios.'],
                ['Loan applications', 'GET, POST /loan-applications · GET, PUT /loan-applications/{id}', 'Applications, workflow, compliance and documents.'],
                ['Loans', 'GET /loans · GET /loans/{loan}/schedule · POST /loans/{loan}/disburse', 'Loan details, schedules, disbursements and settlement.'],
                ['Payments', 'GET /payments · POST /loans/{loan}/payments · POST /payments/{id}/reverse', 'Payments and reversals.'],
                ['Loan products', 'GET, POST /loan-products', 'Loan product setup.'],
                ['Notifications', 'GET /notifications', 'User notifications.'],
                ['System', 'GET /system/settings · GET /system/audit-logs · GET /system/data/summary', 'Settings, audit records and data summaries (permission restricted).'],
            ] as [$resource, $endpoints, $description])
                <tr><td><strong>{{ __($resource) }}</strong></td><td><code>{{ $endpoints }}</code></td><td>{{ __($description) }}</td></tr>
            @endforeach
        </tbody></table>
    </div>
    <div class="docs-card">
        <h2>{{ __('Conventions') }}</h2>
        <ul class="mb-0">
            <li>{{ __('Successful responses use JSON and an HTTP 2xx status. Validation errors return 422 with field details.') }}</li>
            <li>{{ __('Paginated list endpoints accept page and per_page where supported.') }}</li>
            <li>{{ __('Use the endpoint route list and Postman collection for request fields and response schemas; access is controlled by the signed-in user’s roles and permissions.') }}</li>
        </ul>
    </div>
</div>
@endsection
