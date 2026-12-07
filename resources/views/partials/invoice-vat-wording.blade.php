@php
    $vatNotice = $vatWording ?? \App\Support\BelgianVatTreatment::wording($invoice ?? null);
@endphp
@if(filled($vatNotice))
    <p class="vat-legal-wording" style="margin-top:10px;font-size:8.5pt;line-height:1.5;color:#334155;">{{ $vatNotice }}</p>
@endif
