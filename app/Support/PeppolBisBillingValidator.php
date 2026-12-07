<?php

namespace App\Support;

use App\Models\Invoice;
use DOMDocument;
use DOMXPath;

/**
 * Peppol BIS Billing 3.0 / EN 16931 checks for Offacto documents.
 *
 * Official OASIS UBL 2.1 XSD and OpenPeppol Schematron are not vendored:
 * they are large multi-file packages with their own licenses and would be a
 * new runtime dependency. This validator covers well-formedness and the
 * business rules required by this Belgian invoice profile.
 */
final class PeppolBisBillingValidator
{
    private const NS_CBC = 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2';

    private const NS_CAC = 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2';

    private const NS_INVOICE = 'urn:oasis:names:specification:ubl:schema:xsd:Invoice-2';

    private const NS_CREDIT = 'urn:oasis:names:specification:ubl:schema:xsd:CreditNote-2';

    private const CUSTOMIZATION = 'urn:cen.eu:en16931:2017#compliant#urn:fdc:peppol.eu:2017:poacc:billing:3.0';

    private const PROFILE = 'urn:fdc:peppol.eu:2017:poacc:billing:01:1.0';

    /**
     * @return list<string>
     */
    public function validate(string $xml, ?Invoice $invoice = null): array
    {
        $errors = [];

        $previous = libxml_use_internal_errors(true);
        $dom = new DOMDocument();
        $loaded = $dom->loadXML($xml);
        $libxml = libxml_get_errors();
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (! $loaded) {
            foreach ($libxml as $error) {
                $errors[] = 'XML is not well-formed: '.trim($error->message);
            }

            return $errors !== [] ? $errors : ['XML is not well-formed.'];
        }

        $xp = new DOMXPath($dom);
        $xp->registerNamespace('cbc', self::NS_CBC);
        $xp->registerNamespace('cac', self::NS_CAC);
        $xp->registerNamespace('inv', self::NS_INVOICE);
        $xp->registerNamespace('cn', self::NS_CREDIT);

        $isCredit = $dom->documentElement?->localName === 'CreditNote';

        if ($this->value($xp, '//cbc:CustomizationID') !== self::CUSTOMIZATION) {
            $errors[] = 'CustomizationID must identify Peppol BIS Billing 3.0.';
        }
        if ($this->value($xp, '//cbc:ProfileID') !== self::PROFILE) {
            $errors[] = 'ProfileID must be the Peppol billing profile.';
        }

        $type = $this->value($xp, $isCredit ? '//cbc:CreditNoteTypeCode' : '//cbc:InvoiceTypeCode');
        if ($isCredit && $type !== '381') {
            $errors[] = 'Credit notes must use type code 381.';
        }
        if (! $isCredit && $type !== '380') {
            $errors[] = 'Invoices must use type code 380.';
        }

        if ($this->value($xp, '//cbc:DocumentCurrencyCode') !== 'EUR') {
            $errors[] = 'Document currency must be EUR.';
        }

        $documentId = $this->value($xp, '/*/cbc:ID');
        if ($documentId === '') {
            $errors[] = 'Document number (cbc:ID) is required.';
        }
        if ($invoice && ! filled($invoice->invoice_number)) {
            $errors[] = 'Issued documents must have an allocated invoice number before Peppol delivery.';
        }

        if ($this->value($xp, '//cac:AccountingSupplierParty//cbc:EndpointID') === '') {
            $errors[] = 'Seller electronic address (EndpointID) is required.';
        }
        if ($this->value($xp, '//cac:AccountingCustomerParty//cbc:EndpointID') === '') {
            $errors[] = 'Buyer electronic address (EndpointID) is required.';
        }
        if ($this->value($xp, '//cac:AccountingSupplierParty//cac:Country/cbc:IdentificationCode') !== 'BE') {
            $errors[] = 'Seller country must be BE for this Belgian profile.';
        }
        if ($this->value($xp, '//cac:AccountingCustomerParty//cac:Country/cbc:IdentificationCode') === '') {
            $errors[] = 'Buyer country code is required.';
        }

        $category = $this->value($xp, '//cac:TaxTotal//cac:TaxCategory/cbc:ID');
        $reason = $this->value($xp, '//cac:TaxTotal//cac:TaxCategory/cbc:TaxExemptionReason');
        $reasonCode = $this->value($xp, '//cac:TaxTotal//cac:TaxCategory/cbc:TaxExemptionReasonCode');
        $percent = (float) $this->value($xp, '//cac:TaxTotal//cac:TaxCategory/cbc:Percent');

        if (in_array($category, ['AE', 'E', 'Z'], true) && $percent != 0.0) {
            $errors[] = 'Exempt, reverse-charge, and zero-rate categories must use 0% VAT.';
        }
        if ($category === 'AE') {
            if ($reason === '') {
                $errors[] = 'Reverse-charge invoices must include the tax exemption reason.';
            }
            if ($reasonCode !== 'VATEX-EU-AE') {
                $errors[] = 'Reverse-charge invoices must use exemption code VATEX-EU-AE.';
            }
        }
        if ($category === 'E' && $reason === '') {
            $errors[] = 'Exempt invoices must include the tax exemption reason.';
        }

        if ($isCredit) {
            if ($this->value($xp, '//cac:BillingReference//cac:InvoiceDocumentReference/cbc:ID') === '') {
                $errors[] = 'Credit notes must reference the original invoice number.';
            }
        }

        $lineSum = 0.0;
        foreach ($xp->query('//cac:InvoiceLine/cbc:LineExtensionAmount | //cac:CreditNoteLine/cbc:LineExtensionAmount') as $node) {
            $lineSum += (float) $node->textContent;
        }
        $taxExclusive = (float) $this->value($xp, '//cac:LegalMonetaryTotal/cbc:TaxExclusiveAmount');
        $taxInclusive = (float) $this->value($xp, '//cac:LegalMonetaryTotal/cbc:TaxInclusiveAmount');
        $taxAmount = (float) $this->value($xp, '//cac:TaxTotal/cbc:TaxAmount');
        $prepaid = (float) $this->value($xp, '//cac:LegalMonetaryTotal/cbc:PrepaidAmount');
        $payable = (float) $this->value($xp, '//cac:LegalMonetaryTotal/cbc:PayableAmount');

        if (abs($lineSum - $taxExclusive) > 0.009) {
            $errors[] = 'Line extension amounts must equal the tax-exclusive total.';
        }
        if (abs(($taxExclusive + $taxAmount) - $taxInclusive) > 0.009) {
            $errors[] = 'Tax-exclusive amount plus VAT must equal the tax-inclusive total.';
        }
        if (abs(($taxInclusive - $prepaid) - $payable) > 0.009) {
            $errors[] = 'Payable amount must equal the tax-inclusive total minus prepaid.';
        }

        return $errors;
    }

    public function assertValid(string $xml, ?Invoice $invoice = null): void
    {
        $errors = $this->validate($xml, $invoice);
        if ($errors !== []) {
            throw new UblValidationException($errors);
        }
    }

    private function value(DOMXPath $xp, string $query): string
    {
        $node = $xp->query($query)->item(0);

        return $node ? trim($node->textContent) : '';
    }
}
