<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->boolean('stock_reserved')->default(false)->after('status');
            $table->string('gateway_transaction_id')->nullable()->after('stock_reserved');
            $table->string('gateway_status')->nullable()->after('gateway_transaction_id');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn(['stock_reserved', 'gateway_transaction_id', 'gateway_status']);
        });
    }
};