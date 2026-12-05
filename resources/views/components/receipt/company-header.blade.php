@props(['company', 'settings', 'title', 'logoSrc' => null, 'addressFallback' => null])

@php
    $companyName = $company?->company_name ?: $settings?->company_name ?: config('app.name');
    $companyTagline = $company?->tagline ?: $settings?->company_tagline;
    $companyPhone = $company?->phone ?: $settings?->company_phone;
    $alternatePhone = $company?->alternate_phone ?: $settings?->alternate_phone ?: $company?->whatsapp_number ?: $settings?->whatsapp_number;
    $alternatePhone = $alternatePhone !== $companyPhone ? $alternatePhone : null;
    $companyEmail = $company?->email ?: $settings?->company_email;
    $companyAddress = $company?->address ?: $settings?->company_address ?: $addressFallback;
    $companyWebsite = $company?->website ?: $settings?->company_website;
    $showTaxIdentifiers = (bool) ($company?->show_tax_identifiers_on_receipt ?? $settings?->show_tax_identifiers_on_receipt);
    $tinNumber = $company?->tin_number ?: $settings?->tin_number;
    $vatNumber = $company?->vrn_number ?: $settings?->vrn_number;
    $logoPath = $company?->logo ?: $settings?->company_logo;
    $requestOrigin = request()->getSchemeAndHttpHost();
    $logoUrl = $logoSrc ?: ($logoPath
        ? (\Illuminate\Support\Str::startsWith($logoPath, ['http://', 'https://'])
            ? $logoPath
            : (\Illuminate\Support\Str::startsWith($logoPath, '//')
                ? request()->getScheme().':'.$logoPath
                : (\Illuminate\Support\Str::startsWith($logoPath, '/')
                    ? $requestOrigin.$logoPath
                    : (\Illuminate\Support\Str::startsWith($logoPath, ['storage/', 'images/', 'assets/'])
                        ? $requestOrigin.'/'.ltrim($logoPath, '/')
                        : $requestOrigin.'/storage/'.ltrim($logoPath, '/')))))
        : null);
@endphp

<div class="receipt-header text-center">
    @if ($logoUrl)
        <img src="{{ $logoUrl }}" alt="{{ $companyName }} logo" class="receipt-logo">
    @endif
    @if ($companyName)
        <p class="company-name uppercase leading-tight">{{ $companyName }}</p>
    @endif
    @if ($companyTagline)
        <p class="mt-0.5 font-semibold">{{ $companyTagline }}</p>
    @endif
    @if ($companyPhone)
        <p class="mt-1">{{ $companyPhone }}</p>
    @endif
    @if ($alternatePhone)
        <p>{{ $alternatePhone }}</p>
    @endif
    @if ($companyEmail)
        <p class="break-all">{{ $companyEmail }}</p>
    @endif
    @if ($companyAddress)
        <p>{{ $companyAddress }}</p>
    @endif
    @if ($companyWebsite)
        <p class="break-all">{{ $companyWebsite }}</p>
    @endif
    @if ($showTaxIdentifiers && $tinNumber)
        <p>TIN: {{ $tinNumber }}</p>
    @endif
    @if ($showTaxIdentifiers && $vatNumber)
        <p>VAT: {{ $vatNumber }}</p>
    @endif
    <p class="receipt-title mt-[2mm] border-y border-dashed py-1 tracking-wide">{{ $title }}</p>
</div>
