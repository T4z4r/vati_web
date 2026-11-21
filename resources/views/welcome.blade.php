<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#211412">
    <meta name="description" content="A digital microfinance operations platform for member onboarding, group lending, loan servicing, collections and portfolio oversight.">
    <title>Shared Microfinance Services | {{ config('app.name') }}</title>
    <link rel="icon" type="image/svg+xml" href="{{ asset('images/krismo-mark.svg') }}">
    <link rel="stylesheet" href="{{ asset('css/krismo.css') }}">
</head>

<body class="landing landing-page">
    <header class="landing-nav">
        <a class="landing-brand" href="{{ route('home') }}" aria-label="{{ config('app.name') }} home">
            <img src="{{ asset('images/krismo-mark.svg') }}" alt="">
            <span><strong>{{ config('app.name') }}</strong><small>MICROFINANCE PLATFORM</small></span>
        </a>
        <nav class="landing-nav-links" aria-label="Main navigation">
            <a href="#capabilities">Platform</a>
            <a href="#capabilities">Capabilities</a>
            <a href="#shared-rollout">Shared services</a>
        </nav>
        <a class="btn btn-primary landing-nav-cta" href="{{ route('login') }}">Staff sign in <span aria-hidden="true">↗</span></a>
    </header>

    <main class="landing-main">
        <section class="landing-hero">
            <div class="landing-copy">
                <div class="landing-callout"><span aria-hidden="true">✦</span> TIER 2 · NON-DEPOSIT TAKING</div>
                <p class="landing-kicker"><span></span> SHARED MICROFINANCE SERVICES SYSTEM</p>
                <h1>One connected way to manage <em>microfinance operations.</em></h1>
                <p class="lead">A practical digital platform for Tier 2 non-deposit-taking microfinance operations, from member onboarding through lending, collections and portfolio oversight.</p>
                <div class="landing-actions">
                    <a class="btn btn-primary btn-lg" href="{{ route('login') }}">Open staff portal <span aria-hidden="true">→</span></a>
                    <span class="landing-secure"><span aria-hidden="true">●</span> Role-based, auditable workflows</span>
                </div>
                <div class="landing-proof" aria-label="Platform capabilities">
                    <div><strong>01</strong><span>Member &amp; group<br>onboarding</span></div>
                    <div><strong>02</strong><span>End-to-end loan<br>servicing</span></div>
                    <div><strong>03</strong><span>Portfolio &amp; branch<br>oversight</span></div>
                </div>
            </div>

            <div class="landing-visual" aria-label="Connected microfinance workflow illustration">
                <div class="visual-orbit orbit-one"></div>
                <div class="visual-orbit orbit-two"></div>
                <div class="visual-center"><span class="visual-mark">K</span><strong>Shared services</strong><small>Connected operations</small></div>
                <div class="visual-node node-members"><span>01</span><strong>Members</strong><small>Onboard &amp; verify</small></div>
                <div class="visual-node node-loans"><span>02</span><strong>Loans</strong><small>Assess &amp; service</small></div>
                <div class="visual-node node-insights"><span>03</span><strong>Insights</strong><small>Monitor portfolio</small></div>
                <div class="visual-line line-a"></div><div class="visual-line line-b"></div><div class="visual-line line-c"></div>
                <div class="visual-caption">A clear view from the field to management</div>
            </div>
        </section>

        <section class="landing-capabilities" id="capabilities" aria-labelledby="capabilities-title">
            <div class="section-heading">
                <div><p class="landing-kicker">BUILT AROUND THE LENDING JOURNEY</p><h2 id="capabilities-title">The work, connected from start to finish.</h2></div>
                <p>Core operational workflows with branch-level access controls, evidence capture and a versioned API for connected channels.</p>
            </div>
            <div class="capability-grid">
                <article class="capability-card"><span class="capability-icon">01</span><h3>Know every member</h3><p>Register members, manage groups, capture KYC and documents, and keep membership history in one record.</p></article>
                <article class="capability-card"><span class="capability-icon">02</span><h3>Control the loan lifecycle</h3><p>Configure products, assess applications, record approvals and compliance evidence, then manage disbursements and repayments.</p></article>
                <article class="capability-card"><span class="capability-icon">03</span><h3>See portfolio performance</h3><p>Track collections, overdue loans and portfolio indicators with branch-aware dashboards and exports.</p></article>
                <article class="capability-card"><span class="capability-icon">04</span><h3>Connect field channels</h3><p>Use documented API workflows for onboarding and operations, with English and Swahili support in the administration portal.</p></article>
            </div>
        </section>

        <section class="landing-rollout" id="shared-rollout">
            <div class="rollout-symbol" aria-hidden="true">↗</div>
            <div><p class="landing-kicker">READY FOR A SHARED-SERVICES CONVERSATION</p><h2>Start with the workflows. Agree the operating model together.</h2><p>Institution onboarding, cross-institution data boundaries, integrations and regulatory reporting should be validated with participating providers as part of a shared-system rollout.</p></div>
            <a href="{{ route('login') }}" class="rollout-link">Explore the platform <span aria-hidden="true">→</span></a>
        </section>
    </main>

    <footer class="landing-footer"><span> {{ config('app.name') }} Microfinance Platform</span><span>Secure access for authorized staff</span></footer>
</body>
</html>
