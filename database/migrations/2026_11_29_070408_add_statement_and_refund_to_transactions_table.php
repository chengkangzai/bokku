<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->foreignId('statement_id')->nullable()->after('is_reconciled')->constrained()->nullOnDelete();
            $table->foreignId('refund_of_id')->nullable()->after('statement_id')->constrained('transactions')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('refund_of_id');
            $table->dropConstrainedForeignId('statement_id');
        });
    }
};
