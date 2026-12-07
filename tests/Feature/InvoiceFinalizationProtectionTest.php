<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Language;
use App\Models\NumberingSeries;
use App\Models\Service;
use App\Models\Status;
use App\Models\User;
use App\Services\NumberingSeriesService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class InvoiceFinalizationProtectionTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Company $company;

    private Customer $customer;

    private Service $service;

    private Status $draft;

    private Status $sent;

    protected function setUp(): void
    {
        parent::setUp();
        Language::query()->firstOrCreate(['code' => 'en'], ['name' => 'English']);
        $this->user = User::factory()->create(['email_verified_at' => now()]);
        $this->company = Company::create([
            'user_id' => $this->user->id,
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
        $this->company->ensureDefaults();
        $this->user->setActiveCompanyId($this->company->id);
        $this->customer = Customer::create([
            'company_id' => $this->company->id,
            'first_name' => 'Pat',
            'surname' => 'Client',
            'email' => 'client@example.test',
            'type' => 'individual',
            'status' => 1,
        ]);
        $this->service = Service::create([
            'company_id' => $this->company->id,
            'name' => 'Work',
            'price' => 100,
            'status' => 1,
        ]);
        $this->draft = Status::query()->firstOrCreate(['name' => 'Draft', 'for' => 'invoices']);
        $this->sent = Status::query()->firstOrCreate(['name' => 'Sent', 'for' => 'invoices']);
    }

    public function test_numbers_are_sequential_and_unique_per_company(): void
    {
        $service = app(NumberingSeriesService::class);
        $first = $service->nextForCompany($this->company->id, 'invoices');
        $second = $service->nextForCompany($this->company->id, 'invoices');
        $year = now()->format('Y');

        $this->assertSame('INV'.$year.'-0001', $first);
        $this->assertSame('INV'.$year.'-0002', $second);

        Invoice::create([
            'company_id' => $this->company->id,
            'customer_id' => $this->customer->id,
            'invoice_number' => $first,
            'invoice_date' => now(),
            'due_date' => now()->addDays(30),
            'status' => $this->sent->id,
            'payment_status' => Invoice::PAYMENT_UNPAID,
        ]);

        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);
        Invoice::create([
            'company_id' => $this->company->id,
            'customer_id' => $this->customer->id,
            'invoice_number' => $first,
            'invoice_date' => now(),
            'due_date' => now()->addDays(30),
            'status' => $this->sent->id,
            'payment_status' => Invoice::PAYMENT_UNPAID,
        ]);
    }

    public function test_allocation_skips_existing_issued_numbers_and_does_not_reuse_them(): void
    {
        $year = now()->format('Y');
        Invoice::create([
            'company_id' => $this->company->id,
            'customer_id' => $this->customer->id,
            'invoice_number' => 'INV'.$year.'-0001',
            'invoice_date' => now(),
            'due_date' => now()->addDays(30),
            'status' => $this->sent->id,
            'payment_status' => Invoice::PAYMENT_UNPAID,
        ]);

        $this->series()->update(['next_number' => '1']);
        $allocated = app(NumberingSeriesService::class)->nextForCompany($this->company->id, 'invoices');
        $this->assertSame('INV'.$year.'-0002', $allocated);
    }

    public function test_fiscal_year_transition_restarts_the_annual_counter(): void
    {
        $this->series()->update([
            'next_number' => '12',
            'last_period' => '2025',
            'restart_count' => 'annual',
            'year_month' => 'year',
        ]);

        Carbon::setTestNow(Carbon::parse('2026-01-05 10:00:00'));
        $allocated = app(NumberingSeriesService::class)->nextForCompany($this->company->id, 'invoices');
        Carbon::setTestNow();

        $this->assertSame('INV2026-0001', $allocated);
        $this->assertSame('2', (string) $this->series()->fresh()->next_number);
        $this->assertSame('2026', $this->series()->fresh()->last_period);
    }

    public function test_failed_transaction_does_not_consume_a_number(): void
    {
        $before = (string) $this->series()->next_number;

        try {
            DB::transaction(function () {
                app(NumberingSeriesService::class)->nextForCompany($this->company->id, 'invoices');
                throw new \RuntimeException('force rollback');
            });
        } catch (\RuntimeException) {
        }

        $this->assertSame($before, (string) $this->series()->fresh()->next_number);
    }

    public function test_concurrent_allocations_do_not_duplicate_numbers(): void
    {
        $service = app(NumberingSeriesService::class);
        $numbers = [
            $service->nextForCompany($this->company->id, 'invoices'),
            $service->nextForCompany($this->company->id, 'invoices'),
            $service->nextForCompany($this->company->id, 'invoices'),
        ];

        $this->assertSame($numbers, array_values(array_unique($numbers)));
        $this->assertCount(3, $numbers);
    }

    public function test_drafts_stay_editable_and_do_not_take_a_number(): void
    {
        $this->actingAs($this->user)
            ->post(route('invoices.store'), $this->payload())
            ->assertRedirect();

        $invoice = Invoice::query()->first();
        $this->assertNull($invoice->invoice_number);
        $this->assertTrue($invoice->isDraft());

        $this->actingAs($this->user)
            ->put(route('invoices.update', $invoice), array_merge($this->payload(), [
                'desc' => 'Updated scope',
            ]))
            ->assertRedirect();

        $this->assertSame('Updated scope', $invoice->fresh()->desc);
        $this->assertNull($invoice->fresh()->invoice_number);
    }

    public function test_creating_with_sent_status_still_stores_a_draft(): void
    {
        $this->actingAs($this->user)
            ->post(route('invoices.store'), array_merge($this->payload(), [
                'status' => $this->sent->id,
            ]))
            ->assertRedirect();

        $invoice = Invoice::query()->first();
        $this->assertTrue($invoice->isDraft());
        $this->assertNull($invoice->invoice_number);
    }

    public function test_finalized_invoices_cannot_be_edited_or_deleted(): void
    {
        Mail::fake();
        $invoice = $this->draftInvoice();

        $this->actingAs($this->user)
            ->post(route('invoices.send', $invoice), [
                'channels' => ['email'],
                'emails' => ['client@example.test'],
                'message' => 'Please find your invoice.',
            ])
            ->assertRedirect();

        $invoice->refresh();
        $this->assertNotNull($invoice->invoice_number);
        $this->assertTrue($invoice->isFinalized());
        $issuedNumber = $invoice->invoice_number;

        $this->actingAs($this->user)
            ->from(route('invoices.edit', $invoice))
            ->put(route('invoices.update', $invoice), array_merge($this->payload(), [
                'desc' => 'Tampered',
            ]))
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->actingAs($this->user)
            ->from(route('invoices.edit', $invoice))
            ->delete(route('invoices.destroy', $invoice))
            ->assertRedirect()
            ->assertSessionHas('error');

        $invoice->refresh();
        $this->assertSame($issuedNumber, $invoice->invoice_number);
        $this->assertNull($invoice->desc);
        $this->assertFalse($invoice->trashed());
    }

    public function test_issued_invoice_numbers_cannot_be_rewritten(): void
    {
        $invoice = $this->draftInvoice();
        $invoice->update([
            'status' => $this->sent->id,
            'invoice_number' => 'INV2026-0100',
        ]);

        $this->expectException(\RuntimeException::class);
        $invoice->update(['invoice_number' => 'INV2026-9999']);
    }

    public function test_finalized_invoices_can_still_be_viewed_and_downloaded(): void
    {
        $invoice = $this->draftInvoice();
        $invoice->update([
            'status' => $this->sent->id,
            'invoice_number' => 'INV2026-0100',
        ]);

        $this->actingAs($this->user)
            ->get(route('invoices.edit', $invoice))
            ->assertOk();

        $this->actingAs($this->user)
            ->get(route('invoices.preview', $invoice))
            ->assertOk();

        $this->actingAs($this->user)
            ->get(route('invoices.download', $invoice))
            ->assertOk();
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(): array
    {
        return [
            'customer_id' => $this->customer->id,
            'status' => $this->draft->id,
            'invoice_date' => now()->toDateString(),
            'due_date' => now()->addDays(30)->toDateString(),
            'items' => [[
                'service_id' => $this->service->id,
                'description' => 'Line',
                'quantity' => 1,
                'price' => 100,
            ]],
        ];
    }

    private function draftInvoice(): Invoice
    {
        $invoice = Invoice::create([
            'company_id' => $this->company->id,
            'customer_id' => $this->customer->id,
            'invoice_number' => null,
            'invoice_date' => now(),
            'due_date' => now()->addDays(30),
            'status' => $this->draft->id,
            'payment_status' => Invoice::PAYMENT_UNPAID,
        ]);
        InvoiceItem::create([
            'invoice_id' => $invoice->id,
            'service_id' => $this->service->id,
            'description' => 'Line',
            'quantity' => 1,
            'price' => 100,
            'total' => 100,
        ]);

        return $invoice;
    }

    private function series(): NumberingSeries
    {
        $id = $this->company->companySetting()->value('numbering_series');

        return NumberingSeries::query()->findOrFail($id);
    }
}
