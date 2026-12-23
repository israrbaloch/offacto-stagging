<?php

namespace App\Support;

use App\Models\CompanySetting;

class CompanySettingsPresentation
{
    /**
     * Return only company settings required by the browser-facing settings UI.
     * Encrypted integration credentials must never be included here.
     *
     * @return array<string, mixed>
     */
    public static function forFrontend(CompanySetting $settings): array
    {
        return [
            'invoice_logo' => $settings->invoice_logo,
            'iban' => $settings->iban,
            'theme' => $settings->theme,
            'logo_in_emails' => (bool) $settings->logo_in_emails,
            'invoice_template' => $settings->invoice_template,
            'document_font' => $settings->document_font,
            'numbering_series' => $settings->numbering_series,
        ];
    }
}
