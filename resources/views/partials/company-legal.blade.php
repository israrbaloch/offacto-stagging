@php
    $legalFacts = \App\Support\CompanyLegalInformation::documentFacts($company ?? null);
@endphp
@if($legalFacts !== [])
    <div class="company-legal" style="margin-top:8px;font-size:8.5pt;line-height:1.5;color:#64748b;">
        @foreach($legalFacts as $fact)
            {{ $fact['label'] }}: {{ $fact['value'] }}@if(! $loop->last)<br>@endif
        @endforeach
    </div>
@endif
