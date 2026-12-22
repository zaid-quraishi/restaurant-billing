{{-- Warm, restaurant-branded skin for the Filament admin panel (light mode). --}}
@fonts
<style>
    /* Cream canvas instead of stark white / OS-dark */
    .fi-body,
    .fi-simple-layout { background-color: #fdf8f2; }

    /* Sidebar + topbar: warm off-white with soft saffron hairline */
    .fi-sidebar,
    .fi-topbar {
        background-color: #fffaf4 !important;
        border-color: #efe7dc !important;
    }

    /* Cards stay clean white so they lift off the cream */
    .fi-section,
    .fi-wi-stats-overview-stat,
    .fi-ta-ctn,
    .fi-fo-field-wrp .fi-input-wrp {
        border-color: #efe7dc !important;
    }

    /* Playfair Display on the big headings + brand, matching the POS screens */
    .fi-logo,
    .fi-header-heading,
    .fi-modal-heading,
    .fi-simple-header-heading {
        font-family: 'Playfair Display', ui-serif, Georgia, serif !important;
        letter-spacing: -0.01em;
    }
    .fi-logo {
        color: #b64410 !important;
        font-weight: 800;
        font-size: 1.3rem;
    }

    /* Active nav item glows saffron */
    .fi-sidebar-item-active > .fi-sidebar-item-button {
        background-color: #fff1e6 !important;
    }

    /* Tap feedback — every tappable element presses in on touch/click, like the POS. */
    .fi-body button:not(:disabled), .fi-body a[href], .fi-body label,
    .fi-body [role="button"], .fi-body [wire\:click] { touch-action: manipulation; }
    .fi-body button:not(:disabled):active,
    .fi-body a[href]:active,
    .fi-body label:active,
    .fi-body [role="button"]:active,
    .fi-body [wire\:click]:active {
        transform: scale(.98);
        filter: brightness(.96);
    }
</style>
