<?php

namespace App\Support;

use App\Models\Invoice;
use App\Models\InvoiceItem;

/**
 * Remaining quantities that can still be credited against an issued invoice.
 *
 * Multiple credit notes are allowed for successive partial corrections.
 * A new credit note is refused only when nothing remains to credit.
 */
final class CreditNoteCorrection
{
    /**
     * @return list<array{service_id: mixed, description: mixed, quantity: float, price: float}>
     */
    public static function remainingLines(Invoice $source): array
    {
        $source->loadMissing(['items', 'creditNotes.items']);

        $credited = [];
        foreach ($source->creditNotes as $credit) {
            foreach ($credit->items as $item) {
                $key = self::lineKey($item);
                $credited[$key] = ($credited[$key] ?? 0.0) + abs((float) $item->quantity);
            }
        }

        $remaining = [];
        foreach ($source->items as $item) {
            $key = self::lineKey($item);
            $left = Money::round((float) $item->quantity - ($credited[$key] ?? 0.0));
            if ($left > 0.0001) {
                $remaining[] = [
                    'service_id' => $item->service_id,
                    'description' => $item->description,
                    'quantity' => $left,
                    'price' => (float) $item->price,
                ];
            }
        }

        return $remaining;
    }

    public static function originalReference(?Invoice $invoice): ?string
    {
        if (! $invoice?->isCreditNote()) {
            return null;
        }

        $invoice->loadMissing('parentInvoice');
        $parent = $invoice->parentInvoice;
        if (! $parent) {
            return null;
        }

        return $parent->invoice_number ?: ('#'.$parent->id);
    }

    private static function lineKey(InvoiceItem $item): string
    {
        return implode('|', [
            (string) ($item->service_id ?? ''),
            trim((string) ($item->description ?? '')),
            number_format((float) $item->price, 2, '.', ''),
        ]);
    }
}
