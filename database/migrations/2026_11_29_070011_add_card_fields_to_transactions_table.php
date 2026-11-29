<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->date('posting_date')->nullable()->after('date');
            $table->bigInteger('original_amount')->nullable()->after('amount');
            $table->string('original_currency', 3)->nullable()->after('original_amount');
        });
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropColumn(['posting_date', 'original_amount', 'original_currency']);
        });
    }
};
