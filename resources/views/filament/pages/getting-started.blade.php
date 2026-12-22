<x-filament-panels::page>
    <div style="max-width:900px;">
        <p style="margin:0 0 16px;font-size:14px;color:#78716c;">
            Everything your system can do, in one place. Tap any card to open that part of the app —
            this page is always here in the sidebar whenever you or a new staff member needs a refresher.
        </p>

        @include('partials.feature-tour-cards')

        <div style="margin-top:20px;padding:14px 16px;border-radius:12px;background:#fffaf3;border:1px solid #f3e8d8;font-size:13px;line-height:1.55;color:#57534e;">
            <strong style="color:#1c1714;">Need to finish setting up?</strong>
            The setup wizard lives at <a href="/welcome" style="color:#ef6c1a;font-weight:600;">/welcome</a> —
            it resumes exactly where you left off (menu, logo, business details, staff).
        </div>
    </div>
</x-filament-panels::page>
