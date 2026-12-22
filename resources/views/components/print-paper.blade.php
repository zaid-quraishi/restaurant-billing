{{--
    Print sizing for every paper document (KOT, receipt, transaction export).

    Width comes from App\Support\PaperSize via CSS custom properties.

    Expects:
      $paper    App\Support\PaperSize
      $selector CSS selector for the document body (e.g. '.receipt', '.kot')
--}}
@props(['paper', 'selector'])
<style>
    :root {
        --paper-width: {{ $paper->width() }};
        --paper-padding: {{ $paper->padding() }};
        --paper-font-size: {{ $paper->fontSize() }};
    }

    @media print {
        {{-- Thermal rolls are continuous: any page margin wastes paper and can
             push content past the printable width. A4 is a real sheet and needs one. --}}
        @page { margin: {{ $paper === \App\Support\PaperSize::A4 ? '12mm' : '0' }}; }

        html, body { background: #fff !important; }
        .no-print { display: none !important; }

        {{ $selector }} {
            box-shadow: none !important;
            border: 0 !important;
            border-radius: 0 !important;
            margin: 0 !important;
            width: var(--paper-width) !important;
            max-width: var(--paper-width) !important;
            padding: var(--paper-padding) !important;
            font-size: var(--paper-font-size) !important;
            color: #000 !important;
        }

        {{ $selector }} * { color: #000 !important; }
    }
</style>
