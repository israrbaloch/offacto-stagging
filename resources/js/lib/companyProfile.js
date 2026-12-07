function compact(value) {
    return String(value || '').replace(/[^a-z0-9]/gi, '').toUpperCase();
}

export function isPlaceholderEmail(email) {
    const value = String(email || '').trim().toLowerCase();
    if (!value) {
        return true;
    }
    return ['@example.com', '@example.org', '@example.test'].some((domain) => value.endsWith(domain));
}

export function isPlaceholderVat(vat) {
    const value = compact(vat);
    return value === '' || value === 'VAT123456789';
}

export function isPlaceholderAddress(from = {}) {
    const street = String(from.street || '').trim().toLowerCase();
    const city = String(from.city || '').trim().toLowerCase();
    const postal = String(from.postal_code || '').trim();
    return street.includes('123 business street') || (postal === '12345' && city === 'business city');
}

/** Drop seeded placeholder contact details so they are not printed on a document. */
const LEGAL_FORM_LABELS = {
    vzw: 'VZW/ASBL',
    bv: 'BV',
    nv: 'NV',
};

export function legalFormLabel(code) {
    const key = String(code || '').trim();
    if (!key || key === 'sole_trader') {
        return '';
    }
    return LEGAL_FORM_LABELS[key] || key;
}

export function companyLegalLines(company = {}) {
    const lines = [];
    const form = legalFormLabel(company.legal_form);
    if (form) {
        lines.push(form);
    }
    const enterprise = String(company.enterprise_number || '').trim();
    if (enterprise) {
        lines.push(`Enterprise number: ${enterprise}`);
    }
    const court = String(company.court_division || '').trim();
    if (court) {
        lines.push(court);
    }
    return lines;
}

export function publicCompanyProfile(from = {}, vat = '', options = {}) {
    const applyPlaceholders = options.applyPlaceholders !== false;
    const addressPlaceholder = isPlaceholderAddress(from);
    const vatPlaceholder = isPlaceholderVat(vat);
    const emailPlaceholder = isPlaceholderEmail(from.email);
    const hasAddress = String(from.street || '').trim() !== '' && String(from.city || '').trim() !== '';
    const hasVat = String(vat || '').trim() !== '';

    if (!applyPlaceholders) {
        return {
            from,
            vat,
            incomplete: !hasAddress || !hasVat,
            emailPlaceholder,
        };
    }

    return {
        from: {
            ...from,
            street: addressPlaceholder ? '' : from.street,
            house: addressPlaceholder ? '' : from.house,
            postal_code: addressPlaceholder ? '' : from.postal_code,
            city: addressPlaceholder ? '' : from.city,
            email: emailPlaceholder ? '' : from.email,
        },
        vat: vatPlaceholder ? '' : vat,
        incomplete: addressPlaceholder || vatPlaceholder,
        emailPlaceholder,
    };
}
