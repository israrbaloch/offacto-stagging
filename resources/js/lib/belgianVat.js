export const VAT_WORDING_REVERSE_CHARGE = 'Btw verlegd / Autoliquidation';
export const VAT_WORDING_SMALL_BUSINESS =
    'Kleine onderneming, vrijgesteld van btw / Petite entreprise soumise au régime particulier de franchise';

export function wordingFromTreatment(treatment) {
    if (treatment === 'reverse_charge') {
        return VAT_WORDING_REVERSE_CHARGE;
    }
    if (treatment === 'small_business_exemption') {
        return VAT_WORDING_SMALL_BUSINESS;
    }
    return '';
}

export function invoiceVatNotice({ vatRegime = '', customerVat = '', countryCode = '' } = {}) {
    if (vatRegime === 'small_business_exemption') {
        return {
            treatment: 'small_business_exemption',
            forcesZero: true,
            wording: VAT_WORDING_SMALL_BUSINESS,
        };
    }

    const country = String(countryCode || '').trim().toUpperCase();
    const reverseCharge =
        (vatRegime === 'vat_registered' || vatRegime === 'mixed') &&
        Boolean(String(customerVat || '').trim()) &&
        country !== '' &&
        country !== 'BE';

    if (reverseCharge) {
        return {
            treatment: 'reverse_charge',
            forcesZero: true,
            wording: VAT_WORDING_REVERSE_CHARGE,
        };
    }

    return {
        treatment: 'standard',
        forcesZero: false,
        wording: '',
    };
}
