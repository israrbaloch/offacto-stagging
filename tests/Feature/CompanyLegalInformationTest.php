<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Language;
use App\Models\Status;
use App\Models\User;
use App\Services\UblInvoiceService;
use App\Support\CompanyLegalInformation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class CompanyLegalInformationTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_company_can_be_created_with_complete_legal_details(): void
    {
        Language::query()->firstOrCreate(['code' => 'en'], ['name' => 'English']);
        $user = User::factory()->create(['email_verified_at' => now()]);
        $language = Language::query()->value('id');

        $this->actingAs($user)
            ->post('/companies', [
                'company_name' => 'Studio North',
                'legal_name' => 'Studio North VZW',
                'legal_form' => 'vzw',
                'first_name' => 'Ann',
                'surname' => 'Peeters',
                'email' => 'studio@example.test',
                'phone' => '+32000000099',
                'vat_number' => 'BE0123456749',
                'enterprise_number' => '0123.456.749',
                'court_division' => 'RPR Antwerpen, afdeling Turnhout',
                'street' => 'Kerkstraat',
                'house' => '12',
                'postal_code' => '2300',
                'city' => 'Turnhout',
                'language' => $language,
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertDatabaseHas('companies', [
            'email' => 'studio@example.test',
            'legal_name' => 'Studio North VZW',
            'legal_form' => 'vzw',
            'enterprise_number' => '0123.456.749',
            'court_division' => 'RPR Antwerpen, afdeling Turnhout',
        ]);
    }

    public function test_existing_company_legal_details_can_be_updated(): void
    {
        [$user, $company] = $this->workspace();

        $this->actingAs($user)
            ->patch('/company/settings/company', [
                'company_name' => $company->company_name,
                'legal_name' => 'Seller BV',
                'legal_form' => 'bv',
                'first_name' => $company->first_name,
                'surname' => $company->surname,
                'email' => $company->email,
                'phone' => $company->phone,
                'vat_number' => $company->vat_number,
                'enterprise_number' => '0123.456.749',
                'court_division' => 'RPR Antwerpen, afdeling Turnhout',
                'street' => $company->street,
                'house' => $company->house,
                'postal_code' => $company->postal_code,
                'city' => $company->city,
                'language' => $company->language,
            ])
            ->assertRedirect();

        $company->refresh();
        $this->assertSame('Seller BV', $company->legal_name);
        $this->assertSame('bv', $company->legal_form);
        $this->assertSame('0123.456.749', $company->enterprise_number);
        $this->assertSame('RPR Antwerpen, afdeling Turnhout', $company->court_division);
    }

    public function test_existing_companies_without_optional_legal_fields_keep_working(): void
    {
        [$user, $company] = $this->workspace();

        $this->assertNull($company->legal_name);
        $this->assertNull($company->legal_form);
        $this->assertNull($company->enterprise_number);
        $this->assertNull($company->court_division);
        $this->assertSame([], CompanyLegalInformation::documentFacts($company));
        $this->assertSame('Seller BV', CompanyLegalInformation::legalName($company));

        $this->actingAs($user)
            ->get('/company/settings?section=company')
            ->assertOk();
    }

    public function test_invoice_pdf_includes_filled_legal_information_only(): void
    {
        [$user, $company] = $this->workspace();
        $invoice = $this->invoice($company);

        $emptyHtml = view('pdf.invoice', [
            'invoice' => $invoice->load(['customer', 'items.service', 'company.companySetting']),
            'vatRate' => 21,
        ])->render();

        $this->assertStringContainsString('Seller BV', $emptyHtml);
        $this->assertStringNotContainsString('Enterprise number:', $emptyHtml);
        $this->assertStringNotContainsString('Court of the enterprise:', $emptyHtml);
        $this->assertStringNotContainsString('Legal form:', $emptyHtml);

        $company->update([
            'legal_name' => 'Seller BV',
            'legal_form' => 'bv',
            'enterprise_number' => '0123.456.749',
            'court_division' => 'RPR Antwerpen, afdeling Turnhout',
        ]);

        $html = view('pdf.invoice', [
            'invoice' => $invoice->fresh()->load(['customer', 'items.service', 'company.companySetting']),
            'vatRate' => 21,
        ])->render();

        $this->assertStringContainsString('Legal form: BV', $html);
        $this->assertStringContainsString('Enterprise number: 0123.456.749', $html);
        $this->assertStringContainsString('Court of the enterprise: RPR Antwerpen, afdeling Turnhout', $html);
    }

    public function test_ubl_generation_includes_company_legal_information(): void
    {
        [, $company] = $this->workspace();
        $company->update([
            'legal_name' => 'Seller BV',
            'legal_form' => 'bv',
            'enterprise_number' => '0123.456.749',
            'court_division' => 'RPR Antwerpen, afdeling Turnhout',
        ]);
        $invoice = $this->invoice($company)->load(['customer', 'items.service', 'company.companySetting']);

        $xml = (new UblInvoiceService())->generate($invoice);

        $this->assertStringContainsString('<cbc:RegistrationName>Seller BV</cbc:RegistrationName>', $xml);
        $this->assertStringContainsString('<cbc:CompanyID schemeID="0208">0123456749</cbc:CompanyID>', $xml);
        $this->assertStringContainsString('<cbc:CompanyLegalForm>BV</cbc:CompanyLegalForm>', $xml);
        $this->assertStringContainsString('<cbc:Name>RPR Antwerpen, afdeling Turnhout</cbc:Name>', $xml);
        $this->assertStringContainsString('<cbc:IdentificationCode>BE</cbc:IdentificationCode>', $xml);
    }

    public function test_invalid_legal_form_is_rejected_and_guests_cannot_update_company(): void
    {
        [$user, $company] = $this->workspace();

        $this->actingAs($user)
            ->from('/company/settings?section=company')
            ->patch('/company/settings/company', [
                'company_name' => $company->company_name,
                'legal_form' => 'invalid',
                'first_name' => $company->first_name,
                'surname' => $company->surname,
                'email' => $company->email,
                'phone' => $company->phone,
                'vat_number' => $company->vat_number,
                'street' => $company->street,
                'house' => $company->house,
                'postal_code' => $company->postal_code,
                'city' => $company->city,
                'language' => $company->language,
            ])
            ->assertSessionHasErrors('legal_form');

        $this->post('/logout');

        $this->patch('/company/settings/company', [
            'company_name' => 'Hacked',
        ])->assertRedirect();

        $this->assertSame('Seller BV', $company->fresh()->company_name);
    }

    public function test_company_settings_page_exposes_legal_fields(): void
    {
        [$user, $company] = $this->workspace();
        $company->update([
            'legal_name' => 'Seller BV',
            'legal_form' => 'bv',
            'enterprise_number' => '0123.456.749',
            'court_division' => 'RPR Brussel',
        ]);

        $this->actingAs($user)
            ->get('/company/settings?section=company')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Company/Settings/Index')
                ->where('company.legal_name', 'Seller BV')
                ->where('company.legal_form', 'bv')
                ->where('company.enterprise_number', '0123.456.749')
                ->where('company.court_division', 'RPR Brussel')
                ->where('company.street', $company->street)
                ->where('company.city', $company->city)
            );
    }

    public function test_placeholder_vat_is_not_a_peppol_identifier(): void
    {
        $this->assertNull(CompanyLegalInformation::peppolVatIdentifier('VAT123456789'));
        $this->assertNull(CompanyLegalInformation::peppolVatIdentifier(''));
        $this->assertSame('BE0123456749', CompanyLegalInformation::peppolVatIdentifier('BE0123456749'));
        $this->assertSame('NL123456789B01', CompanyLegalInformation::peppolVatIdentifier('NL123456789B01'));
    }

    /**
     * @return array{0: User, 1: Company}
     */
    private function workspace(): array
    {
        Language::query()->firstOrCreate(['code' => 'en'], ['name' => 'English']);
        $user = User::factory()->create(['email_verified_at' => now()]);
        $company = Company::create([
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
        ]);
        $company->ensureDefaults();
        $user->setActiveCompanyId($company->id);

        return [$user, $company];
    }

    private function invoice(Company $company): Invoice
    {
        $customer = Customer::create([
            'company_id' => $company->id,
            'first_name' => 'Emma',
            'surname' => 'Claes',
            'email' => 'emma@example.test',
            'type' => 'individual',
            'status' => 1,
        ]);
        $status = Status::query()->firstOrCreate(['name' => 'Draft', 'for' => 'invoices']);
        $invoice = Invoice::create([
            'company_id' => $company->id,
            'customer_id' => $customer->id,
            'invoice_number' => 'INV2026-0100',
            'invoice_date' => '2026-12-07',
            'due_date' => '2027-01-07',
            'status' => $status->id,
            'payment_status' => Invoice::PAYMENT_UNPAID,
        ]);
        InvoiceItem::create([
            'invoice_id' => $invoice->id,
            'description' => 'Work',
            'quantity' => 1,
            'price' => 100,
            'total' => 100,
        ]);

        return $invoice;
    }
}
