@extends('marketing.layout')

@section('title', 'Pharma SFA Software for Medical Representatives in India | Shatya Info')
@section('description', 'Plan doctor visits, track samples, and review daily call reports with Shatya Info pharma SFA software. Try all modules free for 30 days. ₹590/month for 10 users.')

@push('head')
    <link rel="canonical" href="https://shatyainfo.com{{ route('marketing.pharma-sfa', absolute: false) }}">
    <style>
        .sfa-hero { display: grid; grid-template-columns: 1fr 1fr; gap: clamp(24px, 5vw, 72px); align-items: center; padding: 32px 0; }
        .sfa-hero h1 { font-size: clamp(2.5rem, 5vw, 4.2rem); line-height: 1.05; }
        .sfa-preview { margin: 0; background: #eaf2ff; border: 1px solid var(--line); border-radius: 22px; padding: clamp(16px, 3vw, 36px); }
        .sfa-screens { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; }
        .sfa-screens img { display: block; width: 100%; height: auto; border: 1px solid var(--line); border-radius: 10px; }
        .sfa-preview figcaption { margin-top: 14px; font-size: .85rem; color: var(--muted); }
        @media (max-width: 800px) { .sfa-hero { grid-template-columns: 1fr; } .sfa-preview { max-width: 520px; } }
    </style>
@endpush

@section('content')
    <section class="sfa-hero" aria-labelledby="sfa-title">
        <div>
            <h1 id="sfa-title">Pharma SFA software for medical representatives in India</h1>
            <p class="lede">Shatya Info is sales force automation (SFA) software for pharma field teams. Medical representatives plan doctor visits and record the samples they distribute. Managers use daily call reports (DCRs) to review the day’s visits and follow-ups.</p>
            <div class="actions">
                <a class="btn btn-primary" href="{{ route('signup.create') }}">Start a free trial</a>
                <a class="btn btn-line" href="#pricing">See pricing</a>
            </div>
        </div>
        <figure class="sfa-preview">
            <div class="sfa-screens">
                <a href="{{ asset('pharma-sfa-visit.png') }}"><img src="{{ asset('pharma-sfa-visit.png') }}" width="390" height="844" alt="Enlarge the field app screenshot showing a visit outcome, remarks, and next follow-up date."></a>
                <a href="{{ asset('pharma-sfa-samples.png') }}"><img src="{{ asset('pharma-sfa-samples.png') }}" width="390" height="844" alt="Enlarge the samples tab for the same visit, showing where to add a distribution."></a>
            </div>
            <figcaption>One visit in the field app, shown with sample data. Select either screen to enlarge it.</figcaption>
        </figure>
    </section>

    <section class="section" aria-labelledby="sfa-workflow">
        <div class="section-heading"><h2 id="sfa-workflow">From a planned doctor visit to the manager’s daily review</h2></div>
        <div class="feature-grid">
            <article class="feature-card">
                <h3>Before the visit</h3>
                <p>A representative adds a doctor to the tour plan for their territory. Before the call, they can check the previous visit, samples issued, and any follow-up due.</p>
            </article>
            <article class="feature-card">
                <h3>At the clinic</h3>
                <p>The representative checks in, records the discussion and its outcome, and sets a follow-up date. If they leave samples, they record the items and quantities against that visit.</p>
            </article>
            <article class="feature-card">
                <h3>After the field day</h3>
                <p>The manager reviews the representative’s DCR for visits and travel expenses. To prepare for the next call, the team can look up the samples already issued to that doctor.</p>
            </article>
        </div>
    </section>

    <section id="pricing" class="final-cta" aria-labelledby="sfa-pricing">
        <div>
            <h2 id="sfa-pricing">₹590 per month for 10 users</h2>
            <p>All modules are included. The first 30 days are free from the day your workspace is ready. After the trial, each user license costs ₹59 per month, with a minimum of 10 licenses.</p>
        </div>
        <a class="btn" href="{{ route('help.index') }}#billing-help">Read the billing guide</a>
    </section>
@endsection
