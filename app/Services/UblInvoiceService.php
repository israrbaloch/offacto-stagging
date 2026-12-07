<?php

namespace App\Services;

use App\Models\Invoice;
use App\Support\BelgianVatTreatment;
use App\Support\CompanyLegalInformation;
use App\Support\CreditNoteCorrection;
use DOMDocument;

/**
 * UBL Invoice Service
 * 
 * Generates Peppol BIS 3.0 compliant UBL XML invoices.
 * Based on EN 16931 (European e-invoicing standard).
 */
class UblInvoiceService
{
    /**
     * UBL Namespaces
     */
    private const NS_UBL = 'urn:oasis:names:specification:ubl:schema:xsd:Invoice-2';

    private const NS_CREDIT_NOTE = 'urn:oasis:names:specification:ubl:schema:xsd:CreditNote-2';
    private const NS_CAC = 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2';
    private const NS_CBC = 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2';

    /**
     * Generate UBL XML for an invoice.
     */
    public function generate(Invoice $invoice): string
    {
        $invoice->loadMissing(['parentInvoice', 'items.service', 'company.companySetting', 'customer.country', 'offer']);
        $isCredit = $invoice->isCreditNote();

        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->formatOutput = true;

        $rootName = $isCredit ? 'CreditNote' : 'Invoice';
        $rootNs = $isCredit ? self::NS_CREDIT_NOTE : self::NS_UBL;
        $root = $dom->createElementNS($rootNs, $rootName);
        $root->setAttribute('xmlns:cac', self::NS_CAC);
        $root->setAttribute('xmlns:cbc', self::NS_CBC);
        $dom->appendChild($root);

        // Add customization and profile IDs for Peppol BIS 3.0
        $this->addElement($dom, $root, 'cbc:CustomizationID', 'urn:cen.eu:en16931:2017#compliant#urn:fdc:peppol.eu:2017:poacc:billing:3.0');
        $this->addElement($dom, $root, 'cbc:ProfileID', 'urn:fdc:peppol.eu:2017:poacc:billing:01:1.0');

        $documentId = $invoice->invoice_number ?? ($isCredit ? 'CRN-' : 'INV-').$invoice->id;
        $this->addElement($dom, $root, 'cbc:ID', $documentId);
        $this->addElement($dom, $root, 'cbc:IssueDate', $invoice->invoice_date ? $invoice->invoice_date->format('Y-m-d') : now()->format('Y-m-d'));
        
        if ($invoice->due_date && ! $isCredit) {
            $this->addElement($dom, $root, 'cbc:DueDate', $invoice->due_date->format('Y-m-d'));
        }

        $this->addElement($dom, $root, $isCredit ? 'cbc:CreditNoteTypeCode' : 'cbc:InvoiceTypeCode', $isCredit ? '381' : '380');

        $originalRef = CreditNoteCorrection::originalReference($invoice);
        if ($originalRef) {
            $this->addElement($dom, $root, 'cbc:Note', 'Credit note for invoice '.$originalRef);
        }

        $vatDecision = BelgianVatTreatment::forInvoice($invoice);
        if (filled($vatDecision['wording'])) {
            $this->addElement($dom, $root, 'cbc:Note', $vatDecision['wording']);
        }

        // Note with IP Transfer terms (if set)
        if ($invoice->hasIpTransfer()) {
            $this->addElement($dom, $root, 'cbc:Note', 'IP/Copyright Terms: ' . $invoice->ip_transfer_text);
        }

        $this->addElement($dom, $root, 'cbc:DocumentCurrencyCode', 'EUR');

        $issueDate = $invoice->invoice_date?->format('Y-m-d');
        $dueDate = $invoice->due_date?->format('Y-m-d');
        if ($issueDate && $dueDate && $dueDate >= $issueDate) {
            $invoicePeriod = $dom->createElement('cac:InvoicePeriod');
            $this->addElement($dom, $invoicePeriod, 'cbc:StartDate', $issueDate);
            $this->addElement($dom, $invoicePeriod, 'cbc:EndDate', $dueDate);
            $root->appendChild($invoicePeriod);
        }

        if ($invoice->offer) {
            $orderReference = $dom->createElement('cac:OrderReference');
            $this->addElement($dom, $orderReference, 'cbc:ID', $invoice->offer->offer_number ?? 'OFF-'.$invoice->offer_id);
            $root->appendChild($orderReference);
        }

        if ($isCredit) {
            $this->addBillingReference($dom, $root, $invoice);
        }

        // Accounting Supplier Party (Seller)
        $this->addSupplierParty($dom, $root, $invoice);

        // Accounting Customer Party (Buyer)
        $this->addCustomerParty($dom, $root, $invoice);

        // Payment Means
        $this->addPaymentMeans($dom, $root, $invoice);

        // Payment Terms
        if ($invoice->due_date) {
            $paymentTerms = $dom->createElement('cac:PaymentTerms');
            $daysUntilDue = $this->paymentTermDays($invoice);
            $this->addElement($dom, $paymentTerms, 'cbc:Note', 'Payment due within '.$daysUntilDue.' days');
            $root->appendChild($paymentTerms);
        }

        // Tax Total
        $this->addTaxTotal($dom, $root, $invoice);

        // Legal Monetary Total
        $this->addLegalMonetaryTotal($dom, $root, $invoice);

        // Invoice Lines
        $this->addInvoiceLines($dom, $root, $invoice);

        return $dom->saveXML();
    }

    /**
     * Add a simple element to the document.
     */
    private function addElement(DOMDocument $dom, \DOMNode $parent, string $name, string $value, array $attributes = []): \DOMElement
    {
        $element = $dom->createElement($name);
        $element->appendChild($dom->createTextNode($value));

        foreach ($attributes as $attrName => $attrValue) {
            $element->setAttribute($attrName, $attrValue);
        }

        $parent->appendChild($element);

        return $element;
    }

    /**
     * Add supplier party (seller) information.
     */
    private function addSupplierParty(DOMDocument $dom, \DOMNode $root, Invoice $invoice): void
    {
        $company = $invoice->company;
        $companySetting = $company->companySetting ?? null;
        $legalName = CompanyLegalInformation::legalName($company);
        $enterpriseNumber = CompanyLegalInformation::enterpriseNumber($company);
        $legalForm = CompanyLegalInformation::legalFormLabel($company?->legal_form);

        $supplierParty = $dom->createElement('cac:AccountingSupplierParty');
        $party = $dom->createElement('cac:Party');

        $enterpriseDigits = CompanyLegalInformation::enterpriseNumberDigits($company);
        $vatNumber = CompanyLegalInformation::vatNumber($company);
        if ($enterpriseDigits) {
            $endpointID = $this->addElement($dom, $party, 'cbc:EndpointID', $enterpriseDigits);
            $endpointID->setAttribute('schemeID', '0208');
        } elseif ($vatNumber) {
            $endpointID = $this->addElement($dom, $party, 'cbc:EndpointID', $vatNumber);
            $endpointID->setAttribute('schemeID', '9925');
        }

        if ($enterpriseDigits) {
            $partyIdentification = $dom->createElement('cac:PartyIdentification');
            $id = $this->addElement($dom, $partyIdentification, 'cbc:ID', $enterpriseDigits);
            $id->setAttribute('schemeID', '0208');
            $party->appendChild($partyIdentification);
        } elseif ($vatNumber) {
            $partyIdentification = $dom->createElement('cac:PartyIdentification');
            $this->addElement($dom, $partyIdentification, 'cbc:ID', $vatNumber);
            $party->appendChild($partyIdentification);
        }

        // Party Name
        $partyName = $dom->createElement('cac:PartyName');
        $this->addElement($dom, $partyName, 'cbc:Name', $legalName);
        $party->appendChild($partyName);

        // Postal Address
        $postalAddress = $dom->createElement('cac:PostalAddress');
        if ($company->street) {
            $this->addElement($dom, $postalAddress, 'cbc:StreetName', $company->street . ' ' . ($company->house ?? ''));
        }
        if ($company->city) {
            $this->addElement($dom, $postalAddress, 'cbc:CityName', $company->city);
        }
        if ($company->postal_code) {
            $this->addElement($dom, $postalAddress, 'cbc:PostalZone', $company->postal_code);
        }
        $country = $dom->createElement('cac:Country');
        $this->addElement($dom, $country, 'cbc:IdentificationCode', 'BE');
        $postalAddress->appendChild($country);
        $party->appendChild($postalAddress);

        // Party Tax Scheme
        if ($vatNumber) {
            $partyTaxScheme = $dom->createElement('cac:PartyTaxScheme');
            $this->addElement($dom, $partyTaxScheme, 'cbc:CompanyID', $vatNumber);
            $taxScheme = $dom->createElement('cac:TaxScheme');
            $this->addElement($dom, $taxScheme, 'cbc:ID', 'VAT');
            $partyTaxScheme->appendChild($taxScheme);
            $party->appendChild($partyTaxScheme);
        }

        // Party Legal Entity
        $partyLegalEntity = $dom->createElement('cac:PartyLegalEntity');
        $this->addElement($dom, $partyLegalEntity, 'cbc:RegistrationName', $legalName);
        if ($enterpriseDigits) {
            $legalId = $this->addElement($dom, $partyLegalEntity, 'cbc:CompanyID', $enterpriseDigits);
            $legalId->setAttribute('schemeID', '0208');
        } elseif (filled($enterpriseNumber)) {
            $this->addElement($dom, $partyLegalEntity, 'cbc:CompanyID', $enterpriseNumber);
        } elseif (filled($companySetting?->registration_number)) {
            $this->addElement($dom, $partyLegalEntity, 'cbc:CompanyID', (string) $companySetting->registration_number);
        }
        if ($legalForm) {
            $this->addElement($dom, $partyLegalEntity, 'cbc:CompanyLegalForm', $legalForm);
        }
        $courtDivision = CompanyLegalInformation::courtDivision($company);
        if ($courtDivision) {
            $scheme = $dom->createElement('cac:CorporateRegistrationScheme');
            $this->addElement($dom, $scheme, 'cbc:Name', $courtDivision);
            $partyLegalEntity->appendChild($scheme);
        }
        $party->appendChild($partyLegalEntity);

        if ($company->email || $company->phone) {
            $contact = $dom->createElement('cac:Contact');
            if ($company->email) {
                $this->addElement($dom, $contact, 'cbc:ElectronicMail', $company->email);
            }
            if ($company->phone) {
                $this->addElement($dom, $contact, 'cbc:Telephone', $company->phone);
            }
            $party->appendChild($contact);
        }

        $supplierParty->appendChild($party);
        $root->appendChild($supplierParty);
    }

    /**
     * Add customer party (buyer) information.
     */
    private function addCustomerParty(DOMDocument $dom, \DOMNode $root, Invoice $invoice): void
    {
        $customer = $invoice->customer;
        $customer->loadMissing('country');
        $customerCountry = strtoupper(trim((string) ($customer->country?->code ?? '')));
        $customerVat = (string) (CompanyLegalInformation::peppolVatIdentifier($customer->vat_number) ?? '');

        $customerParty = $dom->createElement('cac:AccountingCustomerParty');
        $party = $dom->createElement('cac:Party');

        $buyerScheme = $this->electronicAddressScheme($customerCountry, $customerVat);
        if ($customerVat !== '' && $buyerScheme) {
            $endpointID = $this->addElement($dom, $party, 'cbc:EndpointID', $customerVat);
            $endpointID->setAttribute('schemeID', $buyerScheme);
        }

        if ($customerVat !== '') {
            $partyIdentification = $dom->createElement('cac:PartyIdentification');
            $this->addElement($dom, $partyIdentification, 'cbc:ID', $customerVat);
            $party->appendChild($partyIdentification);
        }

        // Party Name
        $partyName = $dom->createElement('cac:PartyName');
        $customerName = $customer->org_name ?? ($customer->first_name . ' ' . $customer->surname);
        $this->addElement($dom, $partyName, 'cbc:Name', $customerName);
        $party->appendChild($partyName);

        // Postal Address
        $postalAddress = $dom->createElement('cac:PostalAddress');
        if ($customer->office_address) {
            $this->addElement($dom, $postalAddress, 'cbc:StreetName', $customer->office_address);
        }
        if ($customer->city) {
            $this->addElement($dom, $postalAddress, 'cbc:CityName', $customer->city);
        }
        if ($customer->postal_code) {
            $this->addElement($dom, $postalAddress, 'cbc:PostalZone', $customer->postal_code);
        }
        if ($customerCountry !== '') {
            $country = $dom->createElement('cac:Country');
            $this->addElement($dom, $country, 'cbc:IdentificationCode', $customerCountry);
            $postalAddress->appendChild($country);
        }
        $party->appendChild($postalAddress);

        // Party Tax Scheme
        if ($customer->vat_number) {
            $partyTaxScheme = $dom->createElement('cac:PartyTaxScheme');
            $this->addElement($dom, $partyTaxScheme, 'cbc:CompanyID', $customer->vat_number);
            $taxScheme = $dom->createElement('cac:TaxScheme');
            $this->addElement($dom, $taxScheme, 'cbc:ID', 'VAT');
            $partyTaxScheme->appendChild($taxScheme);
            $party->appendChild($partyTaxScheme);
        }

        // Party Legal Entity
        $partyLegalEntity = $dom->createElement('cac:PartyLegalEntity');
        $this->addElement($dom, $partyLegalEntity, 'cbc:RegistrationName', $customerName);
        $party->appendChild($partyLegalEntity);

        // Contact
        $contact = $dom->createElement('cac:Contact');
        $this->addElement($dom, $contact, 'cbc:Name', $customer->first_name . ' ' . $customer->surname);
        if ($customer->email) {
            $this->addElement($dom, $contact, 'cbc:ElectronicMail', $customer->email);
        }
        if ($customer->phone) {
            $this->addElement($dom, $contact, 'cbc:Telephone', $customer->phone);
        }
        $party->appendChild($contact);

        $customerParty->appendChild($party);
        $root->appendChild($customerParty);
    }

    /**
     * Add payment means information.
     */
    private function addPaymentMeans(DOMDocument $dom, \DOMNode $root, Invoice $invoice): void
    {
        $companySetting = $invoice->company->companySetting ?? null;

        $paymentMeans = $dom->createElement('cac:PaymentMeans');
        
        // Payment Means Code (30 = Credit transfer)
        $this->addElement($dom, $paymentMeans, 'cbc:PaymentMeansCode', '30');
        
        // Payment ID (invoice number)
        $this->addElement($dom, $paymentMeans, 'cbc:PaymentID', $invoice->invoice_number ?? 'INV-' . $invoice->id);

        // Payee Financial Account (bank details)
        if ($companySetting && $companySetting->iban) {
            $payeeAccount = $dom->createElement('cac:PayeeFinancialAccount');
            $this->addElement($dom, $payeeAccount, 'cbc:ID', $companySetting->iban);
            
            if ($companySetting->bank_name) {
                $this->addElement($dom, $payeeAccount, 'cbc:Name', $companySetting->bank_name);
            }

            if ($companySetting->bic) {
                $financialInstitutionBranch = $dom->createElement('cac:FinancialInstitutionBranch');
                $this->addElement($dom, $financialInstitutionBranch, 'cbc:ID', $companySetting->bic);
                $payeeAccount->appendChild($financialInstitutionBranch);
            }

            $paymentMeans->appendChild($payeeAccount);
        }

        $root->appendChild($paymentMeans);
    }

    /**
     * Add tax total information.
     */
    private function addTaxTotal(DOMDocument $dom, \DOMNode $root, Invoice $invoice): void
    {
        $taxTotal = $dom->createElement('cac:TaxTotal');
        
        // Total tax amount
        $taxAmount = $this->addElement($dom, $taxTotal, 'cbc:TaxAmount', $this->ublAmount($invoice, $invoice->tax_amount));
        $taxAmount->setAttribute('currencyID', 'EUR');

        // Tax subtotal (breakdown by tax category)
        $taxSubtotal = $dom->createElement('cac:TaxSubtotal');
        
        $taxableAmount = $this->addElement($dom, $taxSubtotal, 'cbc:TaxableAmount', $this->ublAmount($invoice, $invoice->subtotal));
        $taxableAmount->setAttribute('currencyID', 'EUR');
        
        $subtotalTaxAmount = $this->addElement($dom, $taxSubtotal, 'cbc:TaxAmount', $this->ublAmount($invoice, $invoice->tax_amount));
        $subtotalTaxAmount->setAttribute('currencyID', 'EUR');

        $vatDecision = BelgianVatTreatment::forInvoice($invoice);
        $taxCategory = $dom->createElement('cac:TaxCategory');
        $this->appendTaxCategory($dom, $taxCategory, $invoice, $vatDecision);

        $taxScheme = $dom->createElement('cac:TaxScheme');
        $this->addElement($dom, $taxScheme, 'cbc:ID', 'VAT');
        $taxCategory->appendChild($taxScheme);
        $taxSubtotal->appendChild($taxCategory);

        $taxTotal->appendChild($taxSubtotal);
        $root->appendChild($taxTotal);
    }

    /**
     * Add legal monetary total.
     */
    private function addLegalMonetaryTotal(DOMDocument $dom, \DOMNode $root, Invoice $invoice): void
    {
        $legalMonetaryTotal = $dom->createElement('cac:LegalMonetaryTotal');

        // Line Extension Amount (sum of line totals without tax)
        $lineExtension = $this->addElement($dom, $legalMonetaryTotal, 'cbc:LineExtensionAmount', $this->ublAmount($invoice, $invoice->subtotal));
        $lineExtension->setAttribute('currencyID', 'EUR');

        // Tax Exclusive Amount
        $taxExclusive = $this->addElement($dom, $legalMonetaryTotal, 'cbc:TaxExclusiveAmount', $this->ublAmount($invoice, $invoice->subtotal));
        $taxExclusive->setAttribute('currencyID', 'EUR');

        // Tax Inclusive Amount
        $taxInclusive = $this->addElement($dom, $legalMonetaryTotal, 'cbc:TaxInclusiveAmount', $this->ublAmount($invoice, $invoice->total));
        $taxInclusive->setAttribute('currencyID', 'EUR');

        // Prepaid Amount (already paid)
        $prepaid = $this->addElement($dom, $legalMonetaryTotal, 'cbc:PrepaidAmount', $this->ublAmount($invoice, $invoice->amount_paid));
        $prepaid->setAttribute('currencyID', 'EUR');

        $payableValue = $invoice->isCreditNote()
            ? abs((float) $invoice->total) - abs((float) $invoice->amount_paid)
            : (float) $invoice->amount_due;
        $payable = $this->addElement($dom, $legalMonetaryTotal, 'cbc:PayableAmount', number_format($payableValue, 2, '.', ''));
        $payable->setAttribute('currencyID', 'EUR');

        $root->appendChild($legalMonetaryTotal);
    }

    /**
     * Add invoice line items.
     */
    private function addInvoiceLines(DOMDocument $dom, \DOMNode $root, Invoice $invoice): void
    {
        $lineNumber = 1;
        $isCredit = $invoice->isCreditNote();

        foreach ($invoice->items as $item) {
            $invoiceLine = $dom->createElement($isCredit ? 'cac:CreditNoteLine' : 'cac:InvoiceLine');

            // Line ID
            $this->addElement($dom, $invoiceLine, 'cbc:ID', (string)$lineNumber);

            $qtyName = $isCredit ? 'cbc:CreditedQuantity' : 'cbc:InvoicedQuantity';
            $quantity = $this->addElement($dom, $invoiceLine, $qtyName, $this->ublQuantity($item->quantity, $isCredit));
            $quantity->setAttribute('unitCode', 'C62'); // Unit (piece)

            // Line Extension Amount (line total without tax)
            $lineTotal = $this->addElement($dom, $invoiceLine, 'cbc:LineExtensionAmount', $this->ublAmount($invoice, $item->total));
            $lineTotal->setAttribute('currencyID', 'EUR');

            // Item
            $itemElement = $dom->createElement('cac:Item');
            
            // Description
            $description = $item->service->name ?? 'Service';
            if ($item->description) {
                $description .= ' - ' . $item->description;
            }
            $this->addElement($dom, $itemElement, 'cbc:Description', $description);
            $this->addElement($dom, $itemElement, 'cbc:Name', $item->service->name ?? 'Service');

            // Classified Tax Category
            $vatDecision = BelgianVatTreatment::forInvoice($invoice);
            $classifiedTaxCategory = $dom->createElement('cac:ClassifiedTaxCategory');
            $this->appendTaxCategory($dom, $classifiedTaxCategory, $invoice, $vatDecision);
            $taxScheme = $dom->createElement('cac:TaxScheme');
            $this->addElement($dom, $taxScheme, 'cbc:ID', 'VAT');
            $classifiedTaxCategory->appendChild($taxScheme);
            $itemElement->appendChild($classifiedTaxCategory);

            $invoiceLine->appendChild($itemElement);

            // Price
            $price = $dom->createElement('cac:Price');
            $priceAmount = $this->addElement($dom, $price, 'cbc:PriceAmount', number_format($item->price, 2, '.', ''));
            $priceAmount->setAttribute('currencyID', 'EUR');
            $invoiceLine->appendChild($price);

            $root->appendChild($invoiceLine);
            $lineNumber++;
        }
    }

    private function addBillingReference(DOMDocument $dom, \DOMNode $root, Invoice $invoice): void
    {
        $parent = $invoice->parentInvoice;
        if (! $parent) {
            return;
        }

        $billingReference = $dom->createElement('cac:BillingReference');
        $invoiceReference = $dom->createElement('cac:InvoiceDocumentReference');
        $this->addElement($dom, $invoiceReference, 'cbc:ID', $parent->invoice_number ?: ('#'.$parent->id));
        if ($parent->invoice_date) {
            $this->addElement($dom, $invoiceReference, 'cbc:IssueDate', $parent->invoice_date->format('Y-m-d'));
        }
        $billingReference->appendChild($invoiceReference);
        $root->appendChild($billingReference);
    }

    private function ublAmount(Invoice $invoice, mixed $amount): string
    {
        $value = (float) $amount;
        if ($invoice->isCreditNote()) {
            $value = abs($value);
        }

        return number_format($value, 2, '.', '');
    }

    private function ublQuantity(mixed $quantity, bool $isCredit): string
    {
        $value = (float) $quantity;
        if ($isCredit) {
            $value = abs($value);
        }

        return (string) $value;
    }

    /**
     * @param  array{ubl_category: string, wording: ?string, ubl_exemption_code: ?string}  $vatDecision
     */
    private function appendTaxCategory(DOMDocument $dom, \DOMElement $taxCategory, Invoice $invoice, array $vatDecision): void
    {
        $this->addElement($dom, $taxCategory, 'cbc:ID', $vatDecision['ubl_category']);
        $this->addElement($dom, $taxCategory, 'cbc:Percent', number_format($invoice->appliedVatRate(), 2, '.', ''));
        if (filled($vatDecision['ubl_exemption_code'])) {
            $this->addElement($dom, $taxCategory, 'cbc:TaxExemptionReasonCode', (string) $vatDecision['ubl_exemption_code']);
        }
        if (filled($vatDecision['wording'])) {
            $this->addElement($dom, $taxCategory, 'cbc:TaxExemptionReason', (string) $vatDecision['wording']);
        }
    }

    /**
     * Whole calendar days of the document payment term (invoice date → due date).
     */
    private function paymentTermDays(Invoice $invoice): int
    {
        $term = strtolower(trim((string) ($invoice->payment_term ?? '')));
        if ($term === 'immediate') {
            return 0;
        }
        if (preg_match('/^days:(\d{1,3})$/', $term, $match) === 1) {
            return (int) $match[1];
        }
        if (preg_match('/^\d{1,3}$/', $term) === 1) {
            return (int) $term;
        }

        $start = ($invoice->invoice_date ?? now())->copy()->startOfDay();
        $due = $invoice->due_date->copy()->startOfDay();

        return max(0, (int) round((float) $start->diffInDays($due, false)));
    }

    /**
     * CEF Electronic Address Scheme codes for VAT numbers (EAS code list).
     * Unknown countries are left unmapped rather than guessed.
     */
    private function electronicAddressScheme(string $country, string $vatNumber): ?string
    {
        $country = strtoupper($country);
        if ($country === '' && preg_match('/^([A-Z]{2})/', strtoupper($vatNumber), $match)) {
            $country = $match[1];
        }

        return match ($country) {
            'BE' => '9925',
            'NL' => '9944',
            'FR' => '9930',
            'DE' => '9933',
            'LU' => '9938',
            default => null,
        };
    }
}
