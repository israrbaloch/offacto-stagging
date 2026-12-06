<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            if (! Schema::hasColumn('companies', 'enterprise_number')) {
                $table->string('enterprise_number', 32)->nullable()->after('vat_number');
            }
            if (! Schema::hasColumn('companies', 'court_division')) {
                $table->string('court_division', 120)->nullable()->after('legal_form');
            }
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            if (Schema::hasColumn('companies', 'enterprise_number')) {
                $table->dropColumn('enterprise_number');
            }
            if (Schema::hasColumn('companies', 'court_division')) {
                $table->dropColumn('court_division');
            }
        });
    }
};
