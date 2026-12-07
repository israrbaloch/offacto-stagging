<?php

namespace App\Support;

use App\Models\Company;
use App\Models\Customer;
use App\Models\Invoice;

/**
 * Document-level Belgian VAT treatment for invoices.
 *
 * Per-line mixed VAT is not supported (invoice-level treatment only).
 *
 * CONFIRM: Article 44 exempt-activity wording is not applied because this
 * milestone does not supply that text. Mixed-regime companies currently use
 * reverse-charge only when the existing customer VAT + non-BE country
 * condition is met; no per-line split is inferred.
 *
 * Reverse charge reuses the existing product condition: the customer has a VAT
 * number and a non-Belgian country code. No extra country list is introduced.
 */
final class BelgianVatTreatment
{
    public const STANDARD = 'standard';

    public const REVERSE_CHARGE = 'reverse_charge';

    public const SMALL_BUSINESS_EXEMPTION = 'small_business_exemption';

    public const WORDING_REVERSE_CHARGE = 'Btw verlegd / Autoliquidation';

    public const WORDING_SMALL_BUSINESS = 'Kleine onderneming, vrijgesteld van btw / Petite entreprise soumise au régime particulier de franchise';

    /**
     * @return array{
     *     code: string,
     *     forces_zero_rate: bool,
     *     wording: ?string,
     *     ubl_category: string,
     *     ubl_percent: float,
     *     ubl_exemption_code: ?string
     * }
     */
    public static function resolve(?Company $company, ?Customer $customer): array
    {
        $regime = (string) ($company?->vat_regime ?? '');

        if ($regime === self::SMALL_BUSINESS_EXEMPTION) {
            return self::decision(self::SMALL_BUSINESS_EXEMPTION, true, self::WORDING_SMALL_BUSINESS, 'E', 0.0, null);
        }

        if (self::isReverseChargeCandidate($regime, $customer)) {
            return self::decision(self::REVERSE_CHARGE, true, self::WORDING_REVERSE_CHARGE, 'AE', 0.0, 'VATEX-EU-AE');
        }

        return self::decision(self::STANDARD, false, null, 'S', 21.0, null);
    }

    /**
     * @return array{
     *     code: string,
     *     forces_zero_rate: bool,
     *     wording: ?string,
     *     ubl_category: string,
     *     ubl_percent: float,
     *     ubl_exemption_code: ?string
     * }
     */
    public static function forInvoice(Invoice $invoice): array
    {
        $stored = (string) ($invoice->vat_treatment ?? '');
        if (in_array($stored, [self::REVERSE_CHARGE, self::SMALL_BUSINESS_EXEMPTION, self::STANDARD], true)) {
            return self::hydrateStored($invoice, $stored);
        }

        $percent = $invoice->vat_rate !== null ? (float) $invoice->vat_rate : 21.0;

        return self::decision(
            self::STANDARD,
            false,
            null,
            $percent == 0.0 ? 'Z' : 'S',
            $percent,
            null,
        );
    }

    public static function wording(?Invoice $invoice): ?string
    {
        if (! $invoice) {
            return null;
        }

        $wording = self::forInvoice($invoice)['wording'] ?? null;

        return filled($wording) ? (string) $wording : null;
    }

    /**
     * @return array<string, mixed>
     */
    public static function persistAttributes(?Company $company, ?Customer $customer, mixed $requestedRate): array
    {
        $decision = self::resolve($company, $customer);

        if ($decision['forces_zero_rate']) {
            return [
                'vat_treatment' => $decision['code'],
                'vat_rate' => 0,
            ];
        }

        $rate = $requestedRate;
        if ($rate === null || $rate === '') {
            return [
                'vat_treatment' => self::STANDARD,
                'vat_rate' => $rate,
            ];
        }

        return [
            'vat_treatment' => self::STANDARD,
            'vat_rate' => $rate,
        ];
    }

    private static function isReverseChargeCandidate(string $regime, ?Customer $customer): bool
    {
        if (! in_array($regime, ['vat_registered', 'mixed'], true)) {
            return false;
        }

        if (! filled($customer?->vat_number)) {
            return false;
        }

        $customer->loadMissing('country');
        $country = strtoupper(trim((string) ($customer->country?->code ?? '')));

        return $country !== '' && $country !== 'BE';
    }

    /**
     * @return array{
     *     code: string,
     *     forces_zero_rate: bool,
     *     wording: ?string,
     *     ubl_category: string,
     *     ubl_percent: float,
     *     ubl_exemption_code: ?string
     * }
     */
    private static function hydrateStored(Invoice $invoice, string $stored): array
    {
        if ($stored === self::SMALL_BUSINESS_EXEMPTION) {
            return self::decision($stored, true, self::WORDING_SMALL_BUSINESS, 'E', 0.0, null);
        }

        if ($stored === self::REVERSE_CHARGE) {
            return self::decision($stored, true, self::WORDING_REVERSE_CHARGE, 'AE', 0.0, 'VATEX-EU-AE');
        }

        $percent = $invoice->vat_rate !== null ? (float) $invoice->vat_rate : 21.0;
        $category = $percent == 0.0 ? 'Z' : 'S';

        return self::decision(self::STANDARD, false, null, $category, $percent, null);
    }

    /**
     * @return array{
     *     code: string,
     *     forces_zero_rate: bool,
     *     wording: ?string,
     *     ubl_category: string,
     *     ubl_percent: float,
     *     ubl_exemption_code: ?string
     * }
     */
    private static function decision(string $code, bool $zero, ?string $wording, string $category, float $percent, ?string $exemptionCode): array
    {
        return [
            'code' => $code,
            'forces_zero_rate' => $zero,
            'wording' => $wording,
            'ubl_category' => $category,
            'ubl_percent' => $percent,
            'ubl_exemption_code' => $exemptionCode,
        ];
    }
}
