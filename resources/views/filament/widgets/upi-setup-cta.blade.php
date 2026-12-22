<div style="border-radius:16px;padding:16px 20px;background:#fff7ed;border:1px solid #fed7aa;display:flex;align-items:center;justify-content:space-between;gap:16px;flex-wrap:wrap;">
    <div style="display:flex;align-items:center;gap:12px;">
        <x-filament::icon icon="heroicon-o-exclamation-triangle" style="width:22px;height:22px;color:#b45309;flex-shrink:0;" />
        <div>
            <p style="margin:0;font-weight:700;font-size:14px;color:#9a3412;">Set your UPI ID to accept payments</p>
            <p style="margin:2px 0 0;font-size:13px;color:#9a3412;opacity:.85;">Customers can't pay the bill QR or order online until this is set.</p>
        </div>
    </div>
    <a href="{{ \App\Filament\Pages\ManageUpi::getUrl() }}"
       style="flex-shrink:0;display:inline-flex;align-items:center;gap:6px;background:#ef6c1a;color:#fff;border-radius:10px;padding:8px 16px;font-weight:600;font-size:13px;text-decoration:none;">
        Set UPI ID
        <x-filament::icon icon="heroicon-o-arrow-right" style="width:14px;height:14px;" />
    </a>
</div>
