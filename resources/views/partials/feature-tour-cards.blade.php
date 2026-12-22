{{-- Shared by FeatureTourWidget and the Getting Started page. Inline styles, because the
     panel does not load the app's Tailwind build. --}}
<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:10px;">
    @foreach ([
        ['🧾', 'Billing till', 'Counter billing, KOT printing, GST invoices.', '/pos'],
        ['👨‍🍳', 'Kitchen display', 'Fired orders appear on the kitchen screen instantly.', '/kds'],
        ['📸', 'AI menu import', 'Photograph your paper menu — items fill themselves in.', '/admin/menu-items'],
        ['🛍️', 'Online ordering page', 'Your customers browse, order and pay by UPI.', '/menu'],
        ['📊', 'Reports & GST', 'Daily sales, tax collected, payment reconciliation.', '/admin/reports'],
        ['🔔', 'Owner alerts', 'Voids, big discounts, low stock — you get told.', '/admin/notification-settings'],
    ] as [$icon, $title, $blurb, $href])
        <a href="{{ $href }}"
           style="display:block;padding:12px 14px;border-radius:12px;text-decoration:none;background:#fffaf3;border:1px solid #f3e8d8;">
            <div style="font-size:20px;">{{ $icon }}</div>
            <div style="margin-top:4px;font-size:13.5px;font-weight:700;color:#1c1714;">{{ $title }}</div>
            <div style="margin-top:2px;font-size:12px;line-height:1.45;color:#78716c;">{{ $blurb }}</div>
        </a>
    @endforeach
</div>
