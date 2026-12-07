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
use App\Services\UblInvoiceService;
use App\Support\BelgianVatTreatment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class BelgianVatWordingTest extends TestCase
{
    use RefreshDatabase;

    public function test_standard_vat_invoice_keeps_rate_and_has_no_conditional_wording(): void
    {
        [$user, $company] = $this->workspace(['vat_regime' => 'vat_registered']);
        $customer = $this->belgianCustomer($company);

        $this->actingAs($user)
            ->post(route('invoices.store'), $this->storePayload($customer, 21, [
                ['description' => 'Design', 'quantity' => 1, 'price' => 100],
                ['description' => 'Copy', 'quantity' => 1, 'price' => 50],
            ]))
            ->assertRedirect();

        $invoice = Invoice::query()->first();
        $this->assertSame('standard', $invoice->vat_treatment);
        $this->assertEquals(21, (float) $invoice->vat_rate);
        $this->assertSame(150.0, $invoice->subtotal);
        $this->assertSame(31.5, $invoice->tax_amount);
        $this->assertSame(181.5, $invoice->total);
        $this->assertNull(BelgianVatTreatment::wording($invoice));

        $html = $this->pdfHtml($invoice);
        $this->assertStringContainsString('VAT (21%)', $html);
        $this->assertStringNotContainsString(BelgianVatTreatment::WORDING_REVERSE_CHARGE, $html);
        $this->assertStringNotContainsString(BelgianVatTreatment::WORDING_SMALL_BUSINESS, $html);

        $xml = (new UblInvoiceService())->generate($invoice->load(['customer', 'items.service', 'company.companySetting']));
        $this->assertStringContainsString('<cbc:ID>S</cbc:ID>', $xml);
        $this->assertStringNotContainsString(BelgianVatTreatment::WORDING_REVERSE_CHARGE, $xml);
        $this->assertStringNotContainsString(BelgianVatTreatment::WORDING_SMALL_BUSINESS, $xml);
    }

    public function test_reverse_charge_invoice_zeroes_vat_and_shows_required_wording(): void
    {
        [$user, $company] = $this->workspace(['vat_regime' => 'vat_registered']);
        $customer = $this->foreignVatCustomer($company);

        $this->actingAs($user)
            ->post(route('invoices.store'), $this->storePayload($customer, 21, [
                ['description' => 'Work', 'quantity' => 1, 'price' => 100],
            ]))
            ->assertRedirect();

        $invoice = Invoice::query()->first();
        $this->assertSame('reverse_charge', $invoice->vat_treatment);
        $this->assertEquals(0, (float) $invoice->vat_rate);
        $this->assertSame(100.0, $invoice->subtotal);
        $this->assertSame(0.0, $invoice->tax_amount);
        $this->assertSame(100.0, $invoice->total);
        $this->assertSame(BelgianVatTreatment::WORDING_REVERSE_CHARGE, BelgianVatTreatment::wording($invoice));

        $html = $this->pdfHtml($invoice);
        $this->assertStringContainsString(BelgianVatTreatment::WORDING_REVERSE_CHARGE, $html);
        $this->assertStringNotContainsString(BelgianVatTreatment::WORDING_SMALL_BUSINESS, $html);

        $xml = (new UblInvoiceService())->generate($invoice->load(['customer', 'items.service', 'company.companySetting']));
        $this->assertStringContainsString('<cbc:Note>'.BelgianVatTreatment::WORDING_REVERSE_CHARGE.'</cbc:Note>', $xml);
        $this->assertStringContainsString('<cbc:ID>AE</cbc:ID>', $xml);
        $this->assertStringContainsString('<cbc:TaxExemptionReason>'.BelgianVatTreatment::WORDING_REVERSE_CHARGE.'</cbc:TaxExemptionReason>', $xml);
        $this->assertStringContainsString('<cbc:Percent>0.00</cbc:Percent>', $xml);
    }

    public function test_small_business_exemption_takes_precedence_over_reverse_charge(): void
    {
        [$user, $company] = $this->workspace(['vat_regime' => 'small_business_exemption']);
        $customer = $this->foreignVatCustomer($company);

        $this->actingAs($user)
            ->post(route('invoices.store'), $this->storePayload($customer, 21, [
                ['description' => 'Work', 'quantity' => 1, 'price' => 80],
            ]))
            ->assertRedirect();

        $invoice = Invoice::query()->first();
        $this->assertSame('small_business_exemption', $invoice->vat_treatment);
        $this->assertEquals(0, (float) $invoice->vat_rate);
        $this->assertSame(0.0, $invoice->tax_amount);
        $this->assertSame(80.0, $invoice->total);
        $this->assertSame(BelgianVatTreatment::WORDING_SMALL_BUSINESS, BelgianVatTreatment::wording($invoice));

        $html = $this->pdfHtml($invoice);
        $this->assertStringContainsString(BelgianVatTreatment::WORDING_SMALL_BUSINESS, $html);
        $this->assertStringNotContainsString(BelgianVatTreatment::WORDING_REVERSE_CHARGE, $html);

        $xml = (new UblInvoiceService())->generate($invoice->load(['customer', 'items.service', 'company.companySetting']));
        $this->assertStringContainsString('<cbc:ID>E</cbc:ID>', $xml);
        $this->assertStringContainsString(BelgianVatTreatment::WORDING_SMALL_BUSINESS, $xml);
    }

    public function test_missing_vat_regime_does_not_invent_exemption_or_reverse_charge(): void
    {
        [$user, $company] = $this->workspace(['vat_regime' => null]);
        $customer = $this->foreignVatCustomer($company);

        $this->actingAs($user)
            ->post(route('invoices.store'), $this->storePayload($customer, 21, [
                ['description' => 'Work', 'quantity' => 1, 'price' => 100],
            ]))
            ->assertRedirect();

        $invoice = Invoice::query()->first();
        $this->assertSame('standard', $invoice->vat_treatment);
        $this->assertEquals(21, (float) $invoice->vat_rate);
        $this->assertSame(21.0, $invoice->tax_amount);
        $this->assertNull(BelgianVatTreatment::wording($invoice));

        $html = $this->pdfHtml($invoice);
        $this->assertStringNotContainsString(BelgianVatTreatment::WORDING_REVERSE_CHARGE, $html);
        $this->assertStringNotContainsString(BelgianVatTreatment::WORDING_SMALL_BUSINESS, $html);
    }

    public function test_unset_vat_regime_is_exposed_as_null_on_settings(): void
    {
        [$user, $company] = $this->workspace(['vat_regime' => null]);
        $this->assertNull($company->fresh()->vat_regime);

        $this->actingAs($user)
            ->get('/company/settings?section=vat')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Company/Settings/Index')
                ->where('company.vat_regime', null)
            );
    }

    public function test_article_44_regime_does_not_receive_unverified_wording(): void
    {
        $company = $this->workspace(['vat_regime' => 'exempt_art44'])[1];
        $customer = $this->foreignVatCustomer($company);

        $decision = BelgianVatTreatment::resolve($company, $customer->load('country'));
        $this->assertSame('standard', $decision['code']);
        $this->assertNull($decision['wording']);
    }

    public function test_belgian_customer_with_vat_is_not_reverse_charged(): void
    {
        $company = $this->workspace(['vat_regime' => 'vat_registered'])[1];
        $customer = $this->belgianCustomer($company, 'BE0123456749');

        $decision = BelgianVatTreatment::resolve($company, $customer->load('country'));
        $this->assertSame('standard', $decision['code']);
        $this->assertNull($decision['wording']);
    }

    public function test_mixed_regime_uses_invoice_level_reverse_charge_when_conditions_match(): void
    {
        $company = $this->workspace(['vat_regime' => 'mixed'])[1];
        $customer = $this->foreignVatCustomer($company);

        $decision = BelgianVatTreatment::resolve($company, $customer->load('country'));
        $this->assertSame('reverse_charge', $decision['code']);
    }

    public function test_zero_rate_standard_invoice_has_no_exemption_wording(): void
    {
        [$user, $company] = $this->workspace(['vat_regime' => 'vat_registered']);
        $customer = $this->belgianCustomer($company);

        $this->actingAs($user)
            ->post(route('invoices.store'), $this->storePayload($customer, 0, [
                ['description' => 'Exempt line', 'quantity' => 1, 'price' => 40],
            ]))
            ->assertRedirect();

        $invoice = Invoice::query()->first();
        $this->assertSame('standard', $invoice->vat_treatment);
        $this->assertEquals(0, (float) $invoice->vat_rate);
        $this->assertSame(0.0, $invoice->tax_amount);
        $this->assertNull(BelgianVatTreatment::wording($invoice));

        $xml = (new UblInvoiceService())->generate($invoice->load(['customer', 'items.service', 'company.companySetting']));
        $this->assertStringContainsString('<cbc:ID>Z</cbc:ID>', $xml);
        $this->assertStringNotContainsString(BelgianVatTreatment::WORDING_REVERSE_CHARGE, $xml);
    }

    public function test_legacy_invoices_without_treatment_keep_existing_totals(): void
    {
        [, $company] = $this->workspace(['vat_regime' => 'small_business_exemption']);
        $customer = $this->belgianCustomer($company);
        $status = Status::query()->firstOrCreate(['name' => 'Draft', 'for' => 'invoices']);
        $invoice = Invoice::create([
            'company_id' => $company->id,
            'customer_id' => $customer->id,
            'invoice_date' => '2026-12-07',
            'due_date' => '2027-01-07',
            'status' => $status->id,
            'payment_status' => Invoice::PAYMENT_UNPAID,
            'vat_rate' => 21,
            'vat_treatment' => null,
        ]);
        InvoiceItem::create([
            'invoice_id' => $invoice->id,
            'description' => 'Legacy',
            'quantity' => 1,
            'price' => 100,
            'total' => 100,
        ]);

        $invoice->load('items');
        $this->assertSame(21.0, $invoice->tax_amount);
        $this->assertSame(121.0, $invoice->total);
        $this->assertNull(BelgianVatTreatment::wording($invoice));
    }

    public function test_hourly_rounding_is_unchanged_for_standard_vat(): void
    {
        [, $company] = $this->workspace(['vat_regime' => 'vat_registered']);
        $customer = $this->belgianCustomer($company);
        $status = Status::query()->firstOrCreate(['name' => 'Draft', 'for' => 'invoices']);
        $invoice = Invoice::create([
            'company_id' => $company->id,
            'customer_id' => $customer->id,
            'invoice_date' => '2026-11-08',
            'due_date' => '2026-12-08',
            'status' => $status->id,
            'payment_status' => Invoice::PAYMENT_UNPAID,
            'vat_rate' => 21,
            'vat_treatment' => 'standard',
        ]);
        $item = new InvoiceItem([
            'description' => 'Copywriting',
            'quantity' => 1.5,
            'price' => 65,
        ]);
        $item->calculateTotal();
        $invoice->items()->save($item);
        $invoice->load('items');

        $this->assertSame(97.5, $invoice->subtotal);
        $this->assertSame(20.48, $invoice->tax_amount);
        $this->assertSame(117.98, $invoice->total);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array{0: User, 1: Company}
     */
    private function workspace(array $overrides = []): array
    {
        Language::query()->firstOrCreate(['code' => 'en'], ['name' => 'English']);
        $user = User::factory()->create(['email_verified_at' => now()]);
        $company = Company::create(array_merge([
            'user_id' => $user->id,
            'first_name' => 'A',
            'surname' => 'B',
            'language' => Language::query()->value('id'),
            'email' => 'co@example.test',
            'phone' => '+32000000001',
            'vat_number' => 'BE0123456749',
            'company_name' => 'Seller BV',
            'street' => 'S',
            'house' => '1',
            'postal_code' => '1000',
            'city' => 'Brussels',
            'is_active' => true,
            'vat_regime' => 'vat_registered',
        ], $overrides));
        $company->ensureDefaults();
        $user->setActiveCompanyId($company->id);

        Status::query()->firstOrCreate(['name' => 'Draft', 'for' => 'invoices']);

        return [$user, $company];
    }

    private function belgianCustomer(Company $company, ?string $vat = null): Customer
    {
        $be = Country::query()->firstOrCreate(['code' => 'BE'], ['name' => 'Belgium']);

        return Customer::create([
            'company_id' => $company->id,
            'first_name' => 'Emma',
            'surname' => 'Claes',
            'email' => 'emma@example.test',
            'type' => 'company',
            'status' => 1,
            'country_id' => $be->id,
            'vat_number' => $vat,
        ]);
    }

    private function foreignVatCustomer(Company $company): Customer
    {
        $nl = Country::query()->firstOrCreate(['code' => 'NL'], ['name' => 'Netherlands']);

        return Customer::create([
            'company_id' => $company->id,
            'first_name' => 'Jan',
            'surname' => 'Bakker',
            'email' => 'jan@example.test',
            'org_name' => 'Bakker BV',
            'type' => 'company',
            'status' => 1,
            'country_id' => $nl->id,
            'vat_number' => 'NL123456789B01',
        ]);
    }

    /**
     * @param  list<array{description: string, quantity: float|int, price: float|int}>  $items
     * @return array<string, mixed>
     */
    private function storePayload(Customer $customer, float|int $vatRate, array $items): array
    {
        $status = Status::query()->where('name', 'Draft')->where('for', 'invoices')->first();

        return [
            'customer_id' => $customer->id,
            'status' => $status->id,
            'invoice_date' => now()->toDateString(),
            'due_date' => now()->addDays(30)->toDateString(),
            'vat_rate' => $vatRate,
            'items' => $items,
        ];
    }

    private function pdfHtml(Invoice $invoice): string
    {
        return view('pdf.invoice', [
            'invoice' => $invoice->fresh()->load(['customer', 'items.service', 'company.companySetting']),
            'vatRate' => $invoice->fresh()->appliedVatRate(),
            'vatWording' => BelgianVatTreatment::wording($invoice->fresh()),
        ])->render();
    }
}
