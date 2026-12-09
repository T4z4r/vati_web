<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Dashboard') · VATI</title>
    <link rel="icon" type="image/png" href="{{ asset('images/vati_app_icon.png') }}">
    <link rel="stylesheet" href="{{ asset('css/phosphor.css') }}">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet">
    <link rel="stylesheet" href="{{ asset('css/vati.css') }}">
    <link rel="stylesheet" href="{{ asset('css/form-loading.css') }}">
    <script src="{{ asset('js/form-loading.js') }}" defer></script>
</head>

<body class="admin-shell" data-loading-text="{{ __('Loading...') }}">
    <aside class="sidebar" id="sidebar" aria-label="Sidebar">
        <a class="brand light" href="{{ route('admin.dashboard') }}"><img class="brand-mark"
                src="{{ asset('images/vati_app_icon_foreground.png') }}"
                alt="VATI logo"><span><strong>VATI</strong><small>Microfinance Limited</small></span></a>
        <nav>
            <p class="nav-label">{{ __('Overview') }}</p>
            <a class="{{ request()->routeIs('admin.dashboard') ? 'active' : '' }}"
                href="{{ route('admin.dashboard') }}"><span class="ph ph-squares-four nav-icon"
                    aria-hidden="true"></span> {{ __('Dashboard') }}</a>
            <a class="{{ request()->routeIs('admin.account.*') ? 'active' : '' }}"
                href="{{ route('admin.account.show') }}"><span class="ph ph-user-circle nav-icon"
                    aria-hidden="true"></span> {{ __('My Account') }}</a>
            <p class="nav-label">{{ __('Operations') }}</p>
            @can('view-groups')
                <a class="{{ request()->routeIs('admin.groups.*') ? 'active' : '' }}"
                    href="{{ route('admin.groups.index') }}"><span class="ph ph-users-four nav-icon"
                        aria-hidden="true"></span> {{ __('Groups') }}</a>
            @endcan
            @can('view-members')
                <a class="{{ request()->routeIs('admin.members.*') ? 'active' : '' }}"
                    href="{{ route('admin.members.index') }}"><span class="ph ph-users nav-icon"
                        aria-hidden="true"></span> {{ __('Members') }}</a>
            @endcan
            @can('view-group-visits')
                <a class="{{ request()->routeIs('admin.group-visits.*') ? 'active' : '' }}"
                    href="{{ route('admin.group-visits.index') }}"><span class="ph ph-map-pin nav-icon"
                        aria-hidden="true"></span> {{ __('Group Visits') }}</a>
            @endcan
            @can('view-loan-applications')
                <a class="{{ request()->routeIs('admin.loan-applications.*') ? 'active' : '' }}"
                    href="{{ route('admin.loan-applications.index') }}"><span class="ph ph-file-text nav-icon"
                        aria-hidden="true"></span>
                    {{ __('Applications') }}</a>
            @endcan
            @can('view-loans')
                <a class="{{ request()->routeIs('admin.loans.*') ? 'active' : '' }}"
                    href="{{ route('admin.loans.index') }}"><span class="ph ph-currency-circle-dollar nav-icon"
                        aria-hidden="true"></span>
                    {{ __('Loans & Collections') }}</a>
            @endcan
            @can('view-payments')
                <a class="{{ request()->routeIs('admin.repayments.*') ? 'active' : '' }}"
                    href="{{ route('admin.repayments.index') }}"><span class="ph ph-hand-coins nav-icon"
                        aria-hidden="true"></span>
                    {{ __('Repayments') }}</a>
            @endcan
            @role('super_admin|head_office_admin')
                <p class="nav-label">{{ __('Management') }}</p>
                @can('view-loan-products')
                    <a class="{{ request()->routeIs('admin.loan-products.*') ? 'active' : '' }}"
                        href="{{ route('admin.loan-products.index') }}"><span class="ph ph-wallet nav-icon"
                            aria-hidden="true"></span>
                        {{ __('Loan Products') }}</a>
                @endcan
                @can('view-reports')
                    <a class="{{ request()->routeIs('admin.reports.*') ? 'active' : '' }}"
                        href="{{ route('admin.reports.index') }}"><span class="ph ph-chart-line-up nav-icon"
                            aria-hidden="true"></span> {{ __('Reports') }}</a>
                @endcan
                <a class="{{ request()->routeIs('admin.organization.*') ? 'active' : '' }}"
                    href="{{ route('admin.organization.index') }}"><span class="ph ph-tree-structure nav-icon"
                        aria-hidden="true"></span>
                    {{ __('Organization') }}</a>
                <a class="{{ request()->routeIs('admin.users.*') ? 'active' : '' }}"
                    href="{{ route('admin.users.index') }}"><span class="ph ph-user-gear nav-icon"
                        aria-hidden="true"></span> {{ __('Staff Accounts') }}</a>
                <a class="{{ request()->routeIs('admin.roles.*') ? 'active' : '' }}"
                    href="{{ route('admin.roles.permissions.index') }}"><span class="ph ph-shield-check nav-icon"
                        aria-hidden="true"></span> {{ __('Roles & Permissions') }}</a>
            @endrole

            @role('super_admin|head_office_admin')
                <p class="nav-label">{{ __('SYSTEM') }}</p>
                <a class="{{ request()->routeIs('admin.system.overview') ? 'active' : '' }}"
                    href="{{ route('admin.system.overview') }}"><span class="ph ph-desktop nav-icon"
                        aria-hidden="true"></span> {{ __('System Overview') }}</a>
                <a class="{{ request()->routeIs('admin.system.audit') ? 'active' : '' }}"
                    href="{{ route('admin.system.audit') }}"><span class="ph ph-clock-counter-clockwise nav-icon"
                        aria-hidden="true"></span> {{ __('Audit Trail') }}</a>
                <a class="{{ request()->routeIs('admin.system.holidays.*') ? 'active' : '' }}"
                    href="{{ route('admin.system.holidays.index') }}"><span class="ph ph-calendar-blank nav-icon"
                        aria-hidden="true"></span> {{ __('Holidays') }}</a>
                <a class="{{ request()->routeIs('admin.system.settings') ? 'active' : '' }}"
                    href="{{ route('admin.system.settings') }}"><span class="ph ph-gear nav-icon"
                        aria-hidden="true"></span> {{ __('System Settings') }}</a>
                <a class="{{ request()->routeIs('admin.system.api-docs') ? 'active' : '' }}"
                    href="{{ route('admin.system.api-docs') }}"><span class="ph ph-book-open nav-icon"
                        aria-hidden="true"></span> {{ __('API Documentation') }}</a>
                <a class="{{ request()->routeIs('admin.system.data') ? 'active' : '' }}"
                    href="{{ route('admin.system.data') }}"><span class="ph ph-database nav-icon"
                        aria-hidden="true"></span> {{ __('Data Management') }}</a>
                <a class="{{ request()->routeIs('admin.system.app-versions*') ? 'active' : '' }}"
                    href="{{ route('admin.system.app-versions') }}"><span class="ph ph-package nav-icon"
                        aria-hidden="true"></span> {{ __('App Versions') }}</a>
            @endrole
        </nav>
        <div class="sidebar-foot"><span class="status-dot"></span>
            <div><strong>{{ __('System online') }}</strong><small>{{ now()->format('d M Y') }}</small></div>
        </div>
    </aside>
    <div class="sidebar-overlay" id="sidebarOverlay"></div>
    <div class="main-area">
        <header class="topbar">
            <button class="menu-btn" id="sidebarToggle" type="button" aria-label="{{ __('Toggle sidebar') }}"
                aria-expanded="true" title="{{ __('Collapse sidebar') }}"><span class="ph ph-list"
                    aria-hidden="true"></span></button>
            <div class="crumb"><small>{{ __('VATI OPERATIONS') }}</small><strong>@yield('title', __('Dashboard'))</strong></div>
            <div class="top-actions">
                <a class="icon-btn" href="{{ request()->fullUrl() }}" title="{{ __('Refresh') }}"
                    aria-label="{{ __('Refresh page') }}"><span class="ph ph-arrow-clockwise"
                        aria-hidden="true"></span></a>
                <div class="lang-switch" role="group" aria-label="Language">
                    <a href="{{ route('locale.switch', 'sw') }}"
                        class="{{ app()->getLocale() === 'sw' ? 'active' : '' }}">SW</a>
                    <a href="{{ route('locale.switch', 'en') }}"
                        class="{{ app()->getLocale() === 'en' ? 'active' : '' }}">EN</a>
                </div>
                <span class="branch-chip">{{ auth()->user()->branch?->branch_name ?? __('All branches') }}</span>
                <div class="avatar">{{ strtoupper(substr(auth()->user()->name, 0, 2)) }}</div>
                <div class="user-meta">
                    <strong>{{ auth()->user()->name }}</strong><small>{{ str_replace('_', ' ', auth()->user()->getRoleNames()->first() ?? __('staff')) }}</small>
                </div>
                <form method="POST" action="{{ route('admin.logout') }}">@csrf<button class="icon-btn"
                        title="{{ __('Sign out') }}"
                        data-confirm="{{ __('Are you sure you want to sign out?') }}"><span class="ph ph-sign-out" aria-hidden="true"></span></button></form>
            </div>
        </header>
        <main class="content">
            @if (session('success'))
                <div class="alert alert-success"><span class="ph ph-check-circle"
                        aria-hidden="true"></span> {{ session('success') }}</div>
            @endif
            @if (session('error'))
                <div class="alert alert-danger">{{ session('error') }}</div>
            @endif
            @if ($errors->any())
                <div class="alert alert-danger">
                    <strong>{{ __('Please correct the highlighted information.') }}</strong>
                    <ul>
                        @foreach ($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif
            @yield('content')
        </main>
    </div>
    <nav class="mobile-bottom-nav" aria-label="{{ __('Mobile navigation') }}">
        <a class="{{ request()->routeIs('admin.dashboard') ? 'active' : '' }}" href="{{ route('admin.dashboard') }}">
            <span class="ph ph-squares-four" aria-hidden="true"></span>
            <small>{{ __('Home') }}</small>
        </a>
        @can('view-members')
            <a class="{{ request()->routeIs('admin.members.*') ? 'active' : '' }}" href="{{ route('admin.members.index') }}">
                <span class="ph ph-users" aria-hidden="true"></span>
                <small>{{ __('Members') }}</small>
            </a>
        @endcan
        @can('view-loan-applications')
            <a class="{{ request()->routeIs('admin.loan-applications.*') ? 'active' : '' }}" href="{{ route('admin.loan-applications.index') }}">
                <span class="ph ph-file-text" aria-hidden="true"></span>
                <small>{{ __('Apply') }}</small>
            </a>
        @endcan
        @can('view-loans')
            <a class="{{ request()->routeIs('admin.loans.*') ? 'active' : '' }}" href="{{ route('admin.loans.index') }}">
                <span class="ph ph-currency-circle-dollar" aria-hidden="true"></span>
                <small>{{ __('Loans') }}</small>
            </a>
        @endcan
        <button type="button" id="bottomNavMenu" aria-label="{{ __('Open menu') }}">
            <span class="ph ph-list" aria-hidden="true"></span>
            <small>{{ __('Menu') }}</small>
        </button>
    </nav>
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <script>
        document.querySelectorAll('[data-confirm]').forEach(el => el.addEventListener('click', e => {
            e.preventDefault();
            const danger = el.classList.contains('btn-danger');
            const forceText = el.dataset.forceText || '';
            Swal.fire({
                title: @json(__('Please confirm')),
                text: el.dataset.confirm,
                icon: danger ? 'warning' : 'question',
                showCancelButton: true,
                showDenyButton: Boolean(forceText),
                denyButtonText: forceText,
                confirmButtonText: forceText ? (el.dataset.trashText || @json(__('Move to trash'))) : @json(__('Yes, continue')),
                cancelButtonText: @json(__('Cancel')),
                confirmButtonColor: danger ? '#c62828' : '#005c2d',
                denyButtonColor: '#b71c1c',
                cancelButtonColor: '#68736b',
                reverseButtons: true,
            }).then(result => {
                if (!result.isConfirmed && !result.isDenied) return;
                const form = el.closest('form');
                if (!form) return;
                if (result.isDenied) {
                    form.insertAdjacentHTML('beforeend', '<input type="hidden" name="_force" value="1">');
                }
                form.requestSubmit();
            });
        }));
    </script>
    @stack('scripts')
    <script>
        function toggleSidebar() {
            const sidebar = document.getElementById('sidebar');
            const overlay = document.getElementById('sidebarOverlay');
            const toggle = document.getElementById('sidebarToggle');
            const isMobile = window.innerWidth <= 760;

            if (isMobile) {
                sidebar.classList.toggle('open');
                overlay.classList.toggle('active');
                return;
            }

            document.body.classList.toggle('sidebar-collapsed');
            sidebar.classList.toggle('collapsed');

            const collapsed = document.body.classList.contains('sidebar-collapsed');
            toggle.setAttribute('aria-expanded', String(!collapsed));
            toggle.setAttribute('title', collapsed ? @json(__('Expand sidebar')) : @json(__('Collapse sidebar')));
        }

        document.addEventListener('DOMContentLoaded', () => {
            const labelText = field => {
                const label = field.closest('label');
                if (!label) return '';
                return [...label.childNodes].find(node => node.nodeType === Node.TEXT_NODE && node.textContent
                    .trim())?.textContent.trim().replace(/[:*]+$/, '') || '';
            };

            const sidebar = document.getElementById('sidebar');
            const overlay = document.getElementById('sidebarOverlay');
            const toggle = document.getElementById('sidebarToggle');
            const syncSidebarState = () => {
                if (window.innerWidth <= 760) {
                    sidebar.classList.remove('collapsed');
                    document.body.classList.remove('sidebar-collapsed');
                    sidebar.classList.remove('open');
                    overlay.classList.remove('active');
                    toggle.setAttribute('aria-expanded', 'false');
                    toggle.setAttribute('title', @json(__('Toggle sidebar')));
                    return;
                }

                sidebar.classList.remove('open');
                overlay.classList.remove('active');
                const collapsed = document.body.classList.contains('sidebar-collapsed');
                toggle.setAttribute('aria-expanded', String(!collapsed));
                toggle.setAttribute('title', collapsed ? @json(__('Expand sidebar')) :
                    @json(__('Collapse sidebar')));
            };

            toggle.addEventListener('click', toggleSidebar);
            document.getElementById('bottomNavMenu')?.addEventListener('click', toggleSidebar);
            overlay.addEventListener('click', () => {
                if (window.innerWidth <= 760) {
                    sidebar.classList.remove('open');
                    overlay.classList.remove('active');
                }
            });
            window.addEventListener('resize', syncSidebarState);
            syncSidebarState();

            document.querySelectorAll(
                'input:not([type="hidden"]):not([type="checkbox"]):not([type="radio"]):not([type="file"]):not([type="date"]):not([type="time"]):not([type="datetime-local"]), textarea'
            ).forEach(field => {
                if (!field.placeholder) {
                    const label = labelText(field);
                    field.placeholder = label ? `Enter ${label.toLowerCase()}` : 'Enter value';
                }
            });

            if (window.jQuery?.fn?.select2) {
                window.jQuery('select:not([data-select2="false"])').each(function() {
                    const select = window.jQuery(this);
                    const first = this.options[0];
                    const placeholder = this.dataset.placeholder || (first?.value === '' ? first.text
                        .trim() : `Select ${labelText(this).toLowerCase() || 'an option'}`);
                    select.select2({
                        width: select.closest('.filters').length ? 'resolve' : '100%',
                        placeholder,
                        allowClear: !this.required && first?.value === '',
                        minimumResultsForSearch: 6,
                    });
                });
            }

            const pwdToggleIcon = (btn, willShow) => {
                const icon = btn.querySelector('.toggle-icon');
                icon?.classList.toggle('ph-eye-slash', willShow);
                icon?.classList.toggle('ph-eye', !willShow);
            };

            document.addEventListener('click', e => {
                const btn = e.target.closest('.js-toggle-password');
                if (!btn) return;
                const input = btn.closest('.pwd-field')?.querySelector('input');
                if (!input || input.type === 'hidden') return;
                const willShow = input.type === 'password';
                input.type = willShow ? 'text' : 'password';
                btn.setAttribute('aria-pressed', String(willShow));
                btn.setAttribute('aria-label', willShow ? @json(__('Hide password')) : @json(__('Show password')));
                pwdToggleIcon(btn, willShow);
                input.focus();
            });

            document.querySelectorAll('input[type="password"]').forEach(input => {
                if (input.dataset.pwdEnhanced || input.closest('.pwd-field')) return;
                const wrap = document.createElement('span');
                wrap.className = 'pwd-field';
                input.parentNode.insertBefore(wrap, input);
                wrap.appendChild(input);
                const btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'password-toggle js-toggle-password';
                btn.setAttribute('aria-label', @json(__('Show password')));
                btn.setAttribute('aria-pressed', 'false');
                btn.innerHTML = '<span class="ph ph-eye toggle-icon" aria-hidden="true"></span>';
                wrap.appendChild(btn);
                input.dataset.pwdEnhanced = '1';
            });

            document.querySelectorAll('[data-document-preview][data-bs-target]').forEach(button => {
                const modalSelector = button.dataset.bsTarget;
                const modal = modalSelector ? document.querySelector(modalSelector) : null;
                if (!modal || modal.dataset.documentPreviewBound) return;

                modal.dataset.documentPreviewBound = '1';

                const frame = modal.querySelector('.document-preview-frame');
                const image = modal.querySelector('.document-preview-image');
                const title = modal.querySelector('.modal-title');
                const download = modal.querySelector('.document-preview-download');

                modal.addEventListener('show.bs.modal', event => {
                    const trigger = event.relatedTarget;
                    if (!trigger?.matches('[data-document-preview]')) return;

                    const url = trigger.dataset.documentUrl;
                    const name = trigger.dataset.documentName || @json(__('Uploaded document'));
                    const downloadUrl = trigger.dataset.documentDownloadUrl || url;
                    const mime = trigger.dataset.documentMime || '';
                    const isImage = mime.startsWith('image/');

                    if (title) title.textContent = name;
                    if (download) download.href = downloadUrl;
                    if (image) {
                        image.hidden = !isImage;
                        image.src = isImage ? url : '';
                        image.alt = name;
                    }
                    if (frame) {
                        frame.hidden = isImage;
                        frame.src = isImage ? '' : url;
                    }
                });

                modal.addEventListener('hidden.bs.modal', () => {
                    if (frame) frame.removeAttribute('src');
                    if (image) image.removeAttribute('src');
                });
            });
        });
    </script>
</body>

</html>
