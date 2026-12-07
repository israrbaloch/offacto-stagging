<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Models\SiteSetting;
use App\Support\Money;
use Illuminate\Support\Str;

class Invoice extends Model
{
    use HasFactory, SoftDeletes;

    protected $appends = ['total', 'subtotal', 'tax_amount', 'amount_paid', 'amount_due'];

    /** @var list<string> */
    protected $hidden = ['signature_data'];

    /**
     * IP Transfer Types
     */
    public const IP_FULL_TRANSFER = 'full_transfer';
    public const IP_LICENSE_TO_USE = 'license_to_use';

    /**
     * Payment Status Constants
     */
    public const PAYMENT_PAID = 'paid';
    public const PAYMENT_UNPAID = 'unpaid';
    public const PAYMENT_PARTIAL = 'partial';

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'company_id',
        'customer_id',
        'offer_id',
        'invoice_number',
        'invoice_date',
        'due_date',
        'payment_term',
        'vat_rate',
        'vat_treatment',
        'intro',
        'desc',
        'attachment',
        'notes',
        'customer_reference',
        'email_message',
        'reminder_enabled',
        'reminder_days_before_due',
        'reminder_send_on',
        'reminder_sent_at',
        'reminder_auto_stage',
        'needs_resend',
        'status',
        'payment_status',
        'ip_transfer_type',
        'is_recurring',
        'recurring_interval',
        'next_run_at',
        'parent_invoice_id',
        'peppol_sent_at',
        'postbode_sent_at',
        'postbode_postal_uuid',
        'postbode_status',
        'postbode_customer_reference',
        'mollie_payment_id',
        'mollie_checkout_url',
        'share_token',
        'customer_acknowledged_at',
        'signature_data',
        'voice_note_path',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'invoice_date' => 'date',
            'due_date' => 'date',
            'vat_rate' => 'float',
            'next_run_at' => 'date',
            'reminder_send_on' => 'date',
            'reminder_sent_at' => 'datetime',
            'reminder_enabled' => 'boolean',
            'peppol_sent_at' => 'datetime',
            'postbode_sent_at' => 'datetime',
            'customer_acknowledged_at' => 'datetime',
            'is_recurring' => 'boolean',
            'needs_resend' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Invoice $invoice) {
            if (! $invoice->share_token) {
                $invoice->share_token = Str::random(40);
            }
        });

        static::updating(function (Invoice $invoice) {
            $originalNumber = $invoice->getOriginal('invoice_number');
            if (filled($originalNumber) && $invoice->isDirty('invoice_number')) {
                throw new \RuntimeException('Issued invoice numbers cannot be changed.');
            }

            $originalParent = $invoice->getOriginal('parent_invoice_id');
            if (filled($originalParent) && $invoice->isDirty('parent_invoice_id')) {
                throw new \RuntimeException('A credit note cannot be detached from its original invoice.');
            }
        });

        static::deleting(function (Invoice $invoice) {
            $invoice->loadMissing('statusRelation');
            if (! $invoice->isDraft()) {
                throw new \RuntimeException('Only draft invoices can be deleted. Issued invoices must be corrected with a credit note.');
            }
        });
    }

    public function isFinalized(): bool
    {
        return ! $this->isDraft();
    }

    public function publicUrl(): string
    {
        if (! $this->share_token) {
            $this->update(['share_token' => Str::random(40)]);
            $this->refresh();
        }

        return url('/i/'.$this->share_token);
    }

    public function attachments()
    {
        return $this->hasMany(InvoiceAttachment::class);
    }

    public function blocks()
    {
        return $this->hasMany(InvoiceBlock::class)->orderBy('sort_order');
    }

    public function parentInvoice()
    {
        return $this->belongsTo(self::class, 'parent_invoice_id');
    }

    public function creditNotes()
    {
        return $this->hasMany(self::class, 'parent_invoice_id');
    }

    /**
     * Get the company that owns the invoice.
     */
    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * Get the customer for the invoice.
     */
    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * Get the offer this invoice was created from (if any).
     */
    public function offer()
    {
        return $this->belongsTo(Offer::class);
    }

    /**
     * Get the status for the invoice.
     */
    public function statusRelation()
    {
        return $this->belongsTo(Status::class, 'status');
    }

    /**
     * Get the items for the invoice.
     */
    public function items()
    {
        return $this->hasMany(InvoiceItem::class);
    }

    /**
     * Get the payments for the invoice.
     */
    public function payments()
    {
        return $this->hasMany(InvoicePayment::class);
    }

    /**
     * Calculate the subtotal of all items.
     */
    public function getSubtotalAttribute(): float
    {
        return Money::round((float) $this->items->sum('total'));
    }

    /**
     * Calculate the tax amount based on site settings.
     */
    public function appliedVatRate(): float
    {
        $treatment = (string) ($this->vat_treatment ?? '');
        if (in_array($treatment, ['reverse_charge', 'small_business_exemption'], true)) {
            return 0.0;
        }

        if ($this->vat_rate !== null) {
            return (float) $this->vat_rate;
        }

        return (float) SiteSetting::getInteger('default_vat_rate', 21);
    }

    public function getTaxAmountAttribute(): float
    {
        return Money::vat($this->subtotal, $this->appliedVatRate());
    }

    /**
     * Calculate the total including tax.
     */
    public function getTotalAttribute(): float
    {
        return Money::total($this->subtotal, $this->tax_amount);
    }

    /**
     * Get the total amount paid.
     */
    public function getAmountPaidAttribute(): float
    {
        return $this->payments->sum('amount');
    }

    /**
     * Get the remaining amount due.
     *
     * Sales invoices never go below zero (Mollie, reminders, overdue).
     * Credit notes keep a negative remaining credit until settled.
     */
    public function getAmountDueAttribute(): float
    {
        if ($this->isCreditNote()) {
            return round((float) $this->total + (float) $this->amount_paid, 2);
        }

        return max(0, $this->total - $this->amount_paid);
    }

    /**
     * Get the IP transfer type display text.
     */
    public function getIpTransferTextAttribute(): ?string
    {
        if (!$this->ip_transfer_type) {
            return null;
        }

        $companyName = $this->company->company_name ?? $this->company->first_name . ' ' . $this->company->surname;

        if ($this->ip_transfer_type === self::IP_FULL_TRANSFER) {
            return "All intellectual property rights, including but not limited to copyrights, patents, and trademarks, for the deliverables described in this invoice are hereby irrevocably transferred to the customer upon receipt of full payment. The customer shall have exclusive ownership and may use, modify, reproduce, and distribute the deliverables without restriction.";
        }

        if ($this->ip_transfer_type === self::IP_LICENSE_TO_USE) {
            return "The customer is granted a non-exclusive, non-transferable license to use the deliverables described in this invoice for their intended purpose. All intellectual property rights, including copyrights, remain the exclusive property of {$companyName}. The customer may not sublicense, sell, or transfer these rights without prior written consent.";
        }

        return null;
    }

    /**
     * Get the IP transfer type label for display.
     */
    public function getIpTransferLabelAttribute(): ?string
    {
        return match($this->ip_transfer_type) {
            self::IP_FULL_TRANSFER => 'Full Ownership Transfer',
            self::IP_LICENSE_TO_USE => 'License to Use',
            default => null,
        };
    }

    /**
     * Check if the invoice has IP transfer terms.
     */
    public function hasIpTransfer(): bool
    {
        return !empty($this->ip_transfer_type);
    }

    /**
     * Check if the invoice is fully paid.
     */
    public function isPaid(): bool
    {
        if ($this->payment_status === self::PAYMENT_PAID) {
            return true;
        }

        if ($this->isCreditNote()) {
            return abs((float) $this->amount_due) < 0.009;
        }

        return $this->amount_due <= 0;
    }

    /**
     * Check if the invoice is a draft.
     */
    public function isDraft(): bool
    {
        return $this->statusRelation && strtolower($this->statusRelation->name) === 'draft';
    }

    /**
     * Credit notes share a parent invoice and use negative line quantities.
     * Recurring generations also point at a parent, but that parent is the schedule.
     */
    public function isCreditNote(): bool
    {
        if (! $this->parent_invoice_id) {
            return false;
        }

        $hasNegativeLine = $this->relationLoaded('items')
            ? $this->items->contains(fn ($item) => (float) $item->quantity < 0)
            : $this->items()->where('quantity', '<', 0)->exists();

        if ($hasNegativeLine) {
            return true;
        }

        $parent = $this->relationLoaded('parentInvoice')
            ? $this->parentInvoice
            : $this->parentInvoice()->first(['id', 'is_recurring']);

        return ! $parent?->is_recurring;
    }

    /**
     * Check if the invoice is overdue.
     */
    public function isOverdue(): bool
    {
        if ($this->isCreditNote()) {
            return false;
        }

        return $this->due_date && $this->due_date->isPast() && ! $this->isPaid() && ! $this->isDraft();
    }

    /**
     * Mark the invoice as paid.
     */
    public function markAsPaid(): void
    {
        $this->update(['payment_status' => self::PAYMENT_PAID]);
    }

    /**
     * Update the payment status based on payments.
     */
    public function updatePaymentStatus(): void
    {
        $amountDue = $this->amount_due;

        if ($this->isCreditNote()) {
            if (abs((float) $amountDue) < 0.009) {
                $this->payment_status = self::PAYMENT_PAID;
            } elseif ($this->amount_paid > 0) {
                $this->payment_status = self::PAYMENT_PARTIAL;
            } else {
                $this->payment_status = self::PAYMENT_UNPAID;
            }
        } elseif ($amountDue <= 0) {
            $this->payment_status = self::PAYMENT_PAID;
        } elseif ($this->amount_paid > 0) {
            $this->payment_status = self::PAYMENT_PARTIAL;
        } else {
            $this->payment_status = self::PAYMENT_UNPAID;
        }

        $this->save();
    }

    /**
     * Get available IP transfer types.
     */
    public static function getIpTransferTypes(): array
    {
        return [
            self::IP_FULL_TRANSFER => 'Full Ownership Transfer',
            self::IP_LICENSE_TO_USE => 'License to Use',
        ];
    }

    /**
     * Get available payment methods.
     */
    public static function getPaymentMethods(): array
    {
        return [
            'bank_transfer' => 'Bank Transfer',
            'cash' => 'Cash',
            'credit_card' => 'Credit Card',
            'paypal' => 'PayPal',
            'other' => 'Other',
        ];
    }
}
