<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->unsignedBigInteger('subtotal')->default(0)->after('status');
            $table->decimal('discount_percent', 5, 2)->default(0)->after('subtotal');
            $table->unsignedBigInteger('discount_amount')->default(0)->after('discount_percent');
            $table->unsignedBigInteger('tax')->default(0)->after('discount_amount');
            $table->unsignedBigInteger('other_fee')->default(0)->after('tax');
            $table->string('payment_method')->default('Tunai')->after('payment_amount');
            $table->string('customer_type')->default('Umum')->after('payment_method');
            $table->string('customer_contact', 30)->nullable()->after('customer_type');
        });

        Schema::table('products', function (Blueprint $table) {
            $table->string('barcode')->nullable()->unique()->after('sku');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropUnique(['barcode']);
            $table->dropColumn('barcode');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn([
                'subtotal',
                'discount_percent',
                'discount_amount',
                'tax',
                'other_fee',
                'payment_method',
                'customer_type',
                'customer_contact',
            ]);
        });
    }
};