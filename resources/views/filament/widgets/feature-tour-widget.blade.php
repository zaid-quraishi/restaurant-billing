<div style="border-radius:16px;padding:20px 24px;background:#fff;border:1px solid #efe7dc;box-shadow:0 1px 3px rgba(28,23,20,.05),0 6px 16px -4px rgba(28,23,20,.08);">
    <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;">
        <div>
            <h2 style="font-family:'Playfair Display',Georgia,serif;font-size:18px;font-weight:800;margin:0;color:#1c1714;">Your restaurant's toolkit</h2>
            <p style="margin:2px 0 0;font-size:13px;color:#78716c;">A quick tour of what you've got — tap any card to open it.</p>
        </div>
        <button type="button" wire:click="dismiss"
                style="background:none;border:none;color:#a8a29e;font-size:12px;font-weight:600;cursor:pointer;text-decoration:underline;">
            Got it, hide this
        </button>
    </div>

    <div style="margin-top:16px;">
        @include('partials.feature-tour-cards')
    </div>
</div>
