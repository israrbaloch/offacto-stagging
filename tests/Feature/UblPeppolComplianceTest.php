<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Country;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Language;
use App\Models\Status;
use App\Models\User;
use App\Services\PeppolSendService;
use App\Services\UblInvoiceService;
use App\Support\BelgianVatTreatment;
use App\Support\PeppolBisBillingValidator;
use App\Support\UblValidationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class UblPeppolComplianceTest extends TestCase
{
    use RefreshDatabase;

    private static int $seq = 10;

    public function test_standard_invoice_xml_is_well_formed_and_passes_bis_rules(): void
    {
        $invoice = $this->issuedInvoice();
        $xml = (new UblInvoiceService())->generate($invoice);

        $this->assertNotFalse(simplexml_load_string($xml));
        $this->assertSame([], (new PeppolBisBillingValidator())->validate($xml, $invoice));
        $this->assertStringContainsString('<cbc:InvoiceTypeCode>380</cbc:InvoiceTypeCode>', $xml);
        $this->assertStringContainsString('<cbc:ID>INV2026-0100</cbc:ID>', $xml);
        $this->assertStringContainsString('schemeID="0208">0123456749</cbc:EndpointID>', $xml);
        $this->assertStringContainsString('<cbc:CompanyID>BE0123456749</cbc:CompanyID>', $xml);
        $this->assertStringContainsString('<cbc:RegistrationName>Seller BV</cbc:RegistrationName>', $xml);
        $this->assertStringContainsString('<cbc:CompanyLegalForm>BV</cbc:CompanyLegalForm>', $xml);
        $this->assertStringContainsString('<cbc:ID>S</cbc:ID>', $xml);
        $this->assertStringContainsString('<cbc:TaxExclusiveAmount currencyID="EUR">100.00</cbc:TaxExclusiveAmount>', $xml);
        $this->assertStringContainsString('<cbc:TaxAmount currencyID="EUR">21.00</cbc:TaxAmount>', $xml);
        $this->assertStringContainsString('<cbc:PayableAmount currencyID="EUR">121.00</cbc:PayableAmount>', $xml);
        $this->assertStringNotContainsString(BelgianVatTreatment::WORDING_REVERSE_CHARGE, $xml);
        $this->assertStringNotContainsString('IdentificationCode>NL</cbc:IdentificationCode>', $xml);
    }

    public function test_reverse_charge_and_small_business_xml_use_official_categories(): void
    {
        $nl = Country::query()->firstOrCreate(['code' => 'NL'], ['name' => 'Netherlands']);
        $reverse = $this->issuedInvoice(vatTreatment: 'reverse_charge', vatRate: 0);
        $reverse->customer->update(['vat_number' => 'NL123456789B01', 'country_id' => $nl->id]);
        $reverse->unsetRelation('customer');

        $xml = (new UblInvoiceService())->generate($reverse->fresh()->load(['customer.country', 'items.service', 'company.companySetting']));
        $this->assertSame([], (new PeppolBisBillingValidator())->validate($xml, $reverse));
        $this->assertStringContainsString('<cbc:ID>AE</cbc:ID>', $xml);
        $this->assertStringContainsString('<cbc:TaxExemptionReasonCode>VATEX-EU-AE</cbc:TaxExemptionReasonCode>', $xml);
        $this->assertStringContainsString(BelgianVatTreatment::WORDING_REVERSE_CHARGE, $xml);
        $this->assertStringContainsString('schemeID="9944"', $xml);
        $this->assertStringContainsString('<cbc:Percent>0.00</cbc:Percent>', $xml);

        $exempt = $this->issuedInvoice(vatTreatment: 'small_business_exemption', vatRate: 0, number: 'INV2026-0101');
        $xmlE = (new UblInvoiceService())->generate($exempt);
        $this->assertSame([], (new PeppolBisBillingValidator())->validate($xmlE, $exempt));
        $this->assertStringContainsString('<cbc:ID>E</cbc:ID>', $xmlE);
        $this->assertStringContainsString(BelgianVatTreatment::WORDING_SMALL_BUSINESS, $xmlE);
        $this->assertStringNotContainsString('VATEX-EU-AE', $xmlE);
        $this->assertStringNotContainsString(BelgianVatTreatment::WORDING_REVERSE_CHARGE, $xmlE);
    }

    public function test_credit_note_xml_references_the_original_invoice(): void
    {
        $source = $this->issuedInvoice();
        $credit = $this->issuedInvoice(number: 'CRN2026-0001', parent: $source, quantity: -1);
        $xml = (new UblInvoiceService())->generate($credit);

        $this->assertSame([], (new PeppolBisBillingValidator())->validate($xml, $credit));
        $this->assertStringContainsString('<CreditNote', $xml);
        $this->assertStringContainsString('<cbc:CreditNoteTypeCode>381</cbc:CreditNoteTypeCode>', $xml);
        $this->assertStringContainsString('<cbc:ID>CRN2026-0001</cbc:ID>', $xml);
        $this->assertStringContainsString('<cac:BillingReference>', $xml);
        $this->assertStringContainsString('<cbc:ID>INV2026-0100</cbc:ID>', $xml);
        $this->assertStringContainsString('<cac:CreditNoteLine>', $xml);
        $this->assertStringContainsString('<cbc:TaxExclusiveAmount currencyID="EUR">100.00</cbc:TaxExclusiveAmount>', $xml);
    }

    public function test_peppol_send_does_not_transmit_invalid_xml(): void
    {
        $invoice = $this->issuedInvoice(number: null);
        $settings = $invoice->company->companySetting;
        $settings->update([
            'peppol_enabled' => true,
            'peppol_test_endpoint' => 'https://peppol.test/send',
            'peppol_test_token' => 'token',
        ]);

        Http::fake();

        try {
            app(PeppolSendService::class)->send($invoice->fresh()->load('company.companySetting'));
            $this->fail('Invalid XML was sent.');
        } catch (UblValidationException $e) {
            $this->assertNotEmpty($e->errors());
        }

        Http::assertNothingSent();
        $this->assertNull($invoice->fresh()->peppol_sent_at);
    }

    public function test_peppol_send_still_posts_valid_documents(): void
    {
        $invoice = $this->issuedInvoice();
        $invoice->company->companySetting->update([
            'peppol_enabled' => true,
            'peppol_test_endpoint' => 'https://peppol.test/send',
            'peppol_test_token' => 'token',
        ]);

        Http::fake([
            'https://peppol.test/send' => Http::response(['ok' => true], 200),
        ]);

        app(PeppolSendService::class)->send($invoice->fresh()->load(['company.companySetting', 'customer.country', 'items.service']));

        Http::assertSent(fn ($request) => $request->url() === 'https://peppol.test/send');
        $this->assertNotNull($invoice->fresh()->peppol_sent_at);
    }

    public function test_buyer_without_vat_has_no_endpoint_and_cannot_be_sent_over_peppol(): void
    {
        $invoice = $this->issuedInvoice();
        $invoice->customer->update(['vat_number' => null]);
        $loaded = $invoice->fresh()->load(['customer.country', 'items.service', 'company.companySetting']);
        $xml = (new UblInvoiceService())->generate($loaded);

        $this->assertDoesNotMatchRegularExpression('/AccountingCustomerParty[\s\S]*EndpointID/', $xml);
        $this->assertContains(
            'Buyer electronic address (EndpointID) is required.',
            (new PeppolBisBillingValidator())->validate($xml, $loaded)
        );

        $loaded->company->companySetting->update([
            'peppol_enabled' => true,
            'peppol_test_endpoint' => 'https://peppol.test/send',
            'peppol_test_token' => 'token',
        ]);
        Http::fake();
        try {
            app(PeppolSendService::class)->send($loaded->fresh()->load(['company.companySetting', 'customer.country', 'items.service']));
            $this->fail('Invoice without buyer EndpointID was sent.');
        } catch (UblValidationException $e) {
            $this->assertNotEmpty($e->errors());
        }
        Http::assertNothingSent();
        $this->assertNull($invoice->fresh()->peppol_sent_at);
    }

    public function test_placeholder_seller_vat_is_not_emitted_as_a_peppol_identifier(): void
    {
        $invoice = $this->issuedInvoice();
        $invoice->company->update([
            'vat_number' => 'VAT123456789',
            'enterprise_number' => null,
        ]);
        $loaded = $invoice->fresh()->load(['customer.country', 'items.service', 'company.companySetting']);
        $xml = (new UblInvoiceService())->generate($loaded);

        $this->assertStringNotContainsString('VAT123456789', $xml);
        $dom = new \DOMDocument();
        $dom->loadXML($xml);
        $xp = new \DOMXPath($dom);
        $xp->registerNamespace('cac', 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');
        $xp->registerNamespace('cbc', 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');
        $this->assertSame(0, $xp->query('//cac:AccountingSupplierParty//cbc:EndpointID')->length);
        $this->assertSame(0, $xp->query('//cac:AccountingSupplierParty//cbc:CompanyID[@schemeID="0208"]')->length);
        $this->assertContains(
            'Seller electronic address (EndpointID) is required.',
            (new PeppolBisBillingValidator())->validate($xml, $loaded)
        );
    }

    public function test_payment_terms_use_whole_calendar_days(): void
    {
        $invoice = $this->issuedInvoice();
        $invoice->update([
            'invoice_date' => '2026-12-01',
            'due_date' => '2026-12-31',
            'payment_term' => '30',
        ]);
        $xml = (new UblInvoiceService())->generate($invoice->fresh()->load(['customer.country', 'items.service', 'company.companySetting']));
        $this->assertStringContainsString('Payment due within 30 days', $xml);

        $invoice->update(['payment_term' => 'immediate']);
        $xml = (new UblInvoiceService())->generate($invoice->fresh()->load(['customer.country', 'items.service', 'company.companySetting']));
        $this->assertStringContainsString('Payment due within 0 days', $xml);

        $invoice->update(['payment_term' => 'days:21']);
        $xml = (new UblInvoiceService())->generate($invoice->fresh()->load(['customer.country', 'items.service', 'company.companySetting']));
        $this->assertStringContainsString('Payment due within 21 days', $xml);

        $invoice->update(['payment_term' => null]);
        $xml = (new UblInvoiceService())->generate($invoice->fresh()->load(['customer.country', 'items.service', 'company.companySetting']));
        $this->assertStringContainsString('Payment due within 30 days', $xml);
        $this->assertDoesNotMatchRegularExpression('/Payment due within \d+\.\d+ days/', $xml);
    }

    private function issuedInvoice(
        string $vatTreatment = 'standard',
        float $vatRate = 21,
        ?string $number = 'INV2026-0100',
        ?Invoice $parent = null,
        float $quantity = 1,
    ): Invoice {
        Language::query()->firstOrCreate(['code' => 'en'], ['name' => 'English']);
        $be = Country::query()->firstOrCreate(['code' => 'BE'], ['name' => 'Belgium']);
        $user = User::factory()->create(['email_verified_at' => now()]);
        $suffix = (string) (self::$seq++);
        $company = Company::create([
            'user_id' => $user->id,
            'first_name' => 'A',
            'surname' => 'B',
            'language' => Language::query()->value('id'),
            'email' => 'seller'.$suffix.'@example.test',
            'phone' => '+32000000'.$suffix,
            'vat_number' => 'BE0123456749',
            'enterprise_number' => '0123.456.749',
            'legal_name' => 'Seller BV',
            'legal_form' => 'bv',
            'court_division' => 'RPR Brussel',
            'company_name' => 'Seller BV',
            'street' => 'Wetstraat',
            'house' => '1',
            'postal_code' => '1000',
            'city' => 'Brussels',
            'is_active' => true,
            'vat_regime' => 'vat_registered',
        ]);
        $company->ensureDefaults();
        $status = Status::query()->firstOrCreate(['name' => 'Sent', 'for' => 'invoices']);
        $customer = Customer::create([
            'company_id' => $company->id,
            'first_name' => 'Ann',
            'surname' => 'Client',
            'org_name' => 'Buyer BV',
            'email' => 'buyer'.$suffix.'@example.test',
            'type' => 'company',
            'status' => 1,
            'vat_number' => 'BE0428759497',
            'country_id' => $be->id,
            'office_address' => 'Nieuwstraat 2',
        ]);
        $invoice = Invoice::create([
            'company_id' => $company->id,
            'customer_id' => $customer->id,
            'parent_invoice_id' => $parent?->id,
            'invoice_number' => $number,
            'invoice_date' => '2026-12-01',
            'due_date' => '2026-12-31',
            'status' => $status->id,
            'payment_status' => Invoice::PAYMENT_UNPAID,
            'vat_rate' => $vatRate,
            'vat_treatment' => $vatTreatment,
        ]);
        $item = new InvoiceItem([
            'description' => 'Advisory',
            'quantity' => $quantity,
            'price' => 100,
        ]);
        $item->calculateTotal();
        $invoice->items()->save($item);

        return $invoice->fresh()->load(['customer.country', 'items.service', 'company.companySetting', 'parentInvoice']);
    }
}
