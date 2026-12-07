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
use App\Support\BelgianVatTreatment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class CreditNoteComplianceTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_full_credit_note_reverses_amounts_and_keeps_the_original_invoice(): void
    {
        [$user, $company, $customer, $draft, $sent] = $this->workspace();
        $source = $this->issuedInvoice($company, $customer, $sent, 2, 65, 21);

        $originalTotal = $source->total;
        $originalTax = $source->tax_amount;
        $originalNumber = $source->invoice_number;

        $this->actingAs($user)
            ->post(route('invoices.credit-note', $source))
            ->assertRedirect();

        $credit = Invoice::query()->where('parent_invoice_id', $source->id)->first();
        $this->assertNotNull($credit);
        $this->assertTrue($credit->isCreditNote());
        $this->assertNull($credit->invoice_number);
        $this->assertSame($source->id, $credit->parent_invoice_id);
        $this->assertSame('Credit note for INV2026-0008', $credit->desc);
        $this->assertSame(-2.0, (float) $credit->items()->value('quantity'));
        $this->assertSame(-130.0, $credit->subtotal);
        $this->assertSame(-27.3, $credit->tax_amount);
        $this->assertSame(-157.3, $credit->total);
        $this->assertSame(-157.3, $credit->amount_due);
        $this->assertFalse($credit->isPaid());
        $this->assertSame(Invoice::PAYMENT_UNPAID, $credit->payment_status);
        $this->assertSame('standard', $credit->vat_treatment);
        $this->assertEquals(21, (float) $credit->vat_rate);

        $source->refresh()->load('items');
        $this->assertSame($originalNumber, $source->invoice_number);
        $this->assertSame($originalTotal, $source->total);
        $this->assertSame($originalTax, $source->tax_amount);
        $this->assertSame($sent->id, $source->status);
        $this->assertFalse($source->trashed());
    }

    public function test_a_partial_credit_note_leaves_remaining_quantity_for_a_later_correction(): void
    {
        [$user, $company, $customer, $draft, $sent] = $this->workspace();
        $source = $this->issuedInvoice($company, $customer, $sent, 2, 100, 21);

        $this->actingAs($user)
            ->post(route('invoices.credit-note', $source))
            ->assertRedirect();

        $first = Invoice::query()->where('parent_invoice_id', $source->id)->first();
        $this->actingAs($user)
            ->put(route('invoices.update', $first), [
                'customer_id' => $customer->id,
                'invoice_date' => now()->toDateString(),
                'due_date' => now()->toDateString(),
                'status' => $draft->id,
                'vat_rate' => 21,
                'items' => [[
                    'description' => 'Copywriting',
                    'quantity' => -1,
                    'price' => 100,
                ]],
            ])
            ->assertRedirect();

        $first->refresh()->load('items');
        $this->assertSame(-1.0, (float) $first->items()->value('quantity'));
        $this->assertSame(-100.0, $first->subtotal);
        $this->assertSame(-21.0, $first->tax_amount);
        $this->assertSame(-121.0, $first->amount_due);
        $this->assertFalse($first->isPaid());

        $this->actingAs($user)
            ->post(route('invoices.credit-note', $source))
            ->assertRedirect();

        $second = Invoice::query()->where('parent_invoice_id', $source->id)->orderByDesc('id')->first();
        $this->assertNotSame($first->id, $second->id);
        $this->assertSame(-1.0, (float) $second->items()->value('quantity'));
        $this->assertSame(242.0, $source->fresh()->load('items')->total);
    }

    public function test_a_fully_credited_invoice_cannot_receive_another_credit_note(): void
    {
        [$user, $company, $customer, , $sent] = $this->workspace();
        $source = $this->issuedInvoice($company, $customer, $sent, 1, 50, 21);

        $this->actingAs($user)->post(route('invoices.credit-note', $source))->assertRedirect();
        $this->actingAs($user)
            ->from(route('invoices.edit', $source))
            ->post(route('invoices.credit-note', $source))
            ->assertRedirect()
            ->assertSessionHas('error', 'This invoice has already been fully credited.');
    }

    public function test_drafts_and_credit_notes_cannot_be_credited(): void
    {
        [$user, $company, $customer, $draft, $sent] = $this->workspace();
        $draftInvoice = $this->issuedInvoice($company, $customer, $draft, 1, 40, 21, number: null);
        $source = $this->issuedInvoice($company, $customer, $sent, 1, 40, 21, number: 'INV2026-0010');

        $this->actingAs($user)
            ->from(route('invoices.edit', $draftInvoice))
            ->post(route('invoices.credit-note', $draftInvoice))
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->actingAs($user)->post(route('invoices.credit-note', $source))->assertRedirect();
        $credit = Invoice::query()->where('parent_invoice_id', $source->id)->first();

        $this->actingAs($user)
            ->from(route('invoices.edit', $credit))
            ->post(route('invoices.credit-note', $credit))
            ->assertRedirect()
            ->assertSessionHas('error', 'Credit notes cannot be credited again.');
    }

    public function test_guests_cannot_create_credit_notes(): void
    {
        [, $company, $customer, , $sent] = $this->workspace();
        $source = $this->issuedInvoice($company, $customer, $sent, 1, 40, 21);

        $this->post(route('invoices.credit-note', $source))->assertRedirect();
        $this->assertSame(0, Invoice::query()->where('parent_invoice_id', $source->id)->count());
    }

    public function test_credit_note_pdf_and_ubl_reference_the_original_invoice(): void
    {
        [$user, $company, $customer, $draft, $sent] = $this->workspace();
        $source = $this->issuedInvoice($company, $customer, $sent, 1, 100, 21);

        $this->actingAs($user)->post(route('invoices.credit-note', $source))->assertRedirect();
        $credit = Invoice::query()->where('parent_invoice_id', $source->id)->first();

        Mail::fake();
        $this->actingAs($user)
            ->post(route('invoices.send', $credit), [
                'channels' => ['email'],
                'emails' => ['emma@example.test'],
                'message' => 'Credit note attached.',
            ])
            ->assertRedirect();

        $credit->refresh();
        $this->assertNotNull($credit->invoice_number);
        $this->assertStringStartsWith('CRN', $credit->invoice_number);

        $html = view('pdf.invoice', [
            'invoice' => $credit->fresh()->load(['customer', 'items.service', 'company.companySetting', 'parentInvoice']),
            'vatRate' => $credit->appliedVatRate(),
            'vatWording' => BelgianVatTreatment::wording($credit),
        ])->render();

        $this->assertStringContainsString('Credit note', $html);
        $this->assertStringContainsString('Original invoice: INV2026-0008', $html);
        $this->assertStringContainsString('VAT (21%)', $html);

        $xml = (new UblInvoiceService())->generate($credit->fresh()->load(['customer', 'items.service', 'company.companySetting', 'parentInvoice']));
        $this->assertStringContainsString('<CreditNote', $xml);
        $this->assertStringContainsString('<cbc:CreditNoteTypeCode>381</cbc:CreditNoteTypeCode>', $xml);
        $this->assertStringContainsString('<cbc:ID>INV2026-0008</cbc:ID>', $xml);
        $this->assertStringContainsString('<cac:BillingReference>', $xml);
        $this->assertStringContainsString('<cac:CreditNoteLine>', $xml);
        $this->assertStringContainsString('Credit note for invoice INV2026-0008', $xml);
        $this->assertStringContainsString('<cbc:TaxExclusiveAmount currencyID="EUR">100.00</cbc:TaxExclusiveAmount>', $xml);
    }

    public function test_a_credit_note_cannot_be_detached_from_its_original_invoice(): void
    {
        [$user, $company, $customer, , $sent] = $this->workspace();
        $source = $this->issuedInvoice($company, $customer, $sent, 1, 40, 21);
        $this->actingAs($user)->post(route('invoices.credit-note', $source))->assertRedirect();
        $credit = Invoice::query()->where('parent_invoice_id', $source->id)->first();

        $this->expectException(\RuntimeException::class);
        $credit->update(['parent_invoice_id' => null]);
    }

    public function test_sales_invoice_amount_due_stays_non_negative(): void
    {
        [, $company, $customer, , $sent] = $this->workspace();
        $invoice = $this->issuedInvoice($company, $customer, $sent, 1, 100, 21);
        $this->assertSame(121.0, $invoice->total);
        $this->assertSame(121.0, $invoice->amount_due);
        $this->assertFalse($invoice->isPaid());
        $this->assertFalse($invoice->isCreditNote());
    }

    public function test_credit_note_refunds_reduce_remaining_credit_without_changing_the_original(): void
    {
        [$user, $company, $customer, , $sent] = $this->workspace();
        $source = $this->issuedInvoice($company, $customer, $sent, 1, 100, 21);
        $this->actingAs($user)->post(route('invoices.credit-note', $source))->assertRedirect();
        $credit = Invoice::query()->where('parent_invoice_id', $source->id)->first();

        $this->actingAs($user)
            ->post(route('invoices.payment', $credit), [
                'amount' => 50,
                'payment_date' => now()->toDateString(),
                'payment_method' => 'bank_transfer',
                'reference' => 'QA-REFUND-1',
            ])
            ->assertRedirect();

        $credit->refresh()->load('payments');
        $this->assertSame(-121.0, $credit->total);
        $this->assertSame(50.0, $credit->amount_paid);
        $this->assertSame(-71.0, $credit->amount_due);
        $this->assertSame(Invoice::PAYMENT_PARTIAL, $credit->payment_status);
        $this->assertFalse($credit->isPaid());
        $this->assertFalse($credit->isOverdue());
        $this->assertSame(121.0, $source->fresh()->amount_due);

        $this->actingAs($user)
            ->post(route('invoices.payment', $credit), [
                'amount' => 71,
                'payment_date' => now()->toDateString(),
                'payment_method' => 'bank_transfer',
                'reference' => 'QA-REFUND-2',
            ])
            ->assertRedirect();

        $credit->refresh()->load('payments');
        $this->assertSame(0.0, $credit->amount_due);
        $this->assertTrue($credit->isPaid());
        $this->assertSame(Invoice::PAYMENT_PAID, $credit->payment_status);
        $this->assertSame(121.0, $source->fresh()->total);
        $this->assertSame(121.0, $source->fresh()->amount_due);
    }

    public function test_issued_credit_notes_reduce_customer_outstanding_and_drafts_do_not(): void
    {
        [$user, $company, $customer, $draft, $sent] = $this->workspace();
        $open = $this->issuedInvoice($company, $customer, $sent, 1, 100, 21, number: 'INV2026-0200');
        $this->actingAs($user)->post(route('invoices.credit-note', $open))->assertRedirect();
        $draftCredit = Invoice::query()->where('parent_invoice_id', $open->id)->first();
        $this->assertTrue($draftCredit->isDraft());
        $this->assertSame(121.0, $open->fresh()->amount_due);

        $draftCredit->update(['status' => $sent->id]);
        $draftCredit->refresh()->load('items');
        $this->assertFalse($draftCredit->isDraft());
        $this->assertSame(-121.0, $draftCredit->amount_due);

        $customer->unsetRelation('invoices');
        $invoices = $customer->invoices()->with(['items', 'statusRelation', 'payments'])->get();
        $outstanding = 0;
        foreach ($invoices as $invoice) {
            if ($invoice->isDraft() || $invoice->isPaid()) {
                continue;
            }
            $outstanding += $invoice->amount_due;
        }
        $this->assertSame(0.0, round($outstanding, 2));
        $this->assertSame(121.0, $open->fresh()->amount_due);
    }

    /**
     * @return array{0: User, 1: Company, 2: Customer, 3: Status, 4: Status}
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
            'vat_regime' => 'vat_registered',
        ]);
        $company->ensureDefaults();
        $user->setActiveCompanyId($company->id);
        $draft = Status::query()->firstOrCreate(['name' => 'Draft', 'for' => 'invoices']);
        $sent = Status::query()->firstOrCreate(['name' => 'Sent', 'for' => 'invoices']);
        $customer = Customer::create([
            'company_id' => $company->id,
            'first_name' => 'Emma',
            'surname' => 'Claes',
            'email' => 'emma@example.test',
            'type' => 'individual',
            'status' => 1,
        ]);

        return [$user, $company, $customer, $draft, $sent];
    }

    private function issuedInvoice(
        Company $company,
        Customer $customer,
        Status $status,
        float $qty,
        float $price,
        float $vatRate,
        ?string $number = 'INV2026-0008',
    ): Invoice {
        $invoice = Invoice::create([
            'company_id' => $company->id,
            'customer_id' => $customer->id,
            'invoice_number' => $number,
            'invoice_date' => '2026-11-01',
            'due_date' => '2026-12-01',
            'status' => $status->id,
            'payment_status' => Invoice::PAYMENT_UNPAID,
            'vat_rate' => $vatRate,
            'vat_treatment' => 'standard',
        ]);
        $item = new InvoiceItem([
            'description' => 'Copywriting',
            'quantity' => $qty,
            'price' => $price,
        ]);
        $item->calculateTotal();
        $invoice->items()->save($item);

        return $invoice->fresh()->load('items');
    }
}
