<?php

namespace App\Support;

use App\Models\Company;

final class CompanyLegalInformation
{
    public static function legalName(?Company $company): string
    {
        if (! $company) {
            return '';
        }

        if (filled($company->legal_name)) {
            return trim((string) $company->legal_name);
        }

        $trading = trim((string) ($company->company_name ?? ''));
        if ($trading !== '') {
            return $trading;
        }

        return trim(trim((string) $company->first_name).' '.trim((string) $company->surname));
    }

    public static function legalFormLabel(?string $code): ?string
    {
        return match ($code) {
            'vzw' => 'VZW/ASBL',
            'bv' => 'BV',
            'nv' => 'NV',
            'sole_trader' => null,
            default => filled($code) ? trim((string) $code) : null,
        };
    }

    public static function enterpriseNumber(?Company $company): ?string
    {
        $value = trim((string) ($company?->enterprise_number ?? ''));

        return $value !== '' ? $value : null;
    }

    /**
     * Belgian CBE/KBO identifier as 10 digits, for ICD 0208.
     */
    public static function enterpriseNumberDigits(?Company $company): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) self::enterpriseNumber($company));

        return strlen((string) $digits) === 10 ? $digits : null;
    }

    public static function vatNumber(?Company $company): ?string
    {
        return self::peppolVatIdentifier($company?->vat_number);
    }

    /**
     * Electronic VAT identifier for UBL/Peppol. Placeholder and non-VAT strings are omitted.
     */
    public static function peppolVatIdentifier(?string $vat): ?string
    {
        $raw = trim((string) $vat);
        if ($raw === '') {
            return null;
        }

        $compact = strtoupper((string) preg_replace('/[\s.\-]+/', '', $raw));
        if ($compact === '' || $compact === 'VAT123456789') {
            return null;
        }

        if (preg_match('/^BE[0-9]{9,10}$/', $compact) === 1) {
            return $compact;
        }

        if (preg_match('/^[A-Z]{2}[A-Z0-9]{2,12}$/', $compact) === 1) {
            return $compact;
        }

        return null;
    }

    public static function courtDivision(?Company $company): ?string
    {
        $value = trim((string) ($company?->court_division ?? ''));

        return $value !== '' ? $value : null;
    }

    /**
     * Extra legal facts for invoices. VAT is omitted here because templates already print it.
     *
     * @return list<array{label: string, value: string}>
     */
    public static function documentFacts(?Company $company): array
    {
        $facts = [];

        $form = self::legalFormLabel($company?->legal_form);
        if ($form) {
            $facts[] = ['label' => 'Legal form', 'value' => $form];
        }

        $enterprise = self::enterpriseNumber($company);
        if ($enterprise) {
            $facts[] = ['label' => 'Enterprise number', 'value' => $enterprise];
        }

        $court = self::courtDivision($company);
        if ($court) {
            $facts[] = ['label' => 'Court of the enterprise', 'value' => $court];
        }

        return $facts;
    }
}
