<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $this->dropIndexIfPresent($table, 'invoices_invoice_number_unique');
        });

        Schema::table('invoices', function (Blueprint $table) {
            if (! $this->indexExists('invoices', 'invoices_company_invoice_number_unique')) {
                $table->unique(['company_id', 'invoice_number'], 'invoices_company_invoice_number_unique');
            }
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $this->dropIndexIfPresent($table, 'invoices_company_invoice_number_unique');
        });

        Schema::table('invoices', function (Blueprint $table) {
            if (! $this->indexExists('invoices', 'invoices_invoice_number_unique')) {
                $table->unique('invoice_number');
            }
        });
    }

    private function dropIndexIfPresent(Blueprint $table, string $name): void
    {
        if ($this->indexExists($table->getTable(), $name)) {
            $table->dropUnique($name);
        }
    }

    private function indexExists(string $table, string $name): bool
    {
        foreach (Schema::getIndexes($table) as $index) {
            if (($index['name'] ?? '') === $name) {
                return true;
            }
        }

        return false;
    }
};
