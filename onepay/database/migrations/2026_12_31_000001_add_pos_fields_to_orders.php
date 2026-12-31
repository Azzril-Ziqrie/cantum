<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->unsignedBigInteger('dining_table_id')->nullable()->change();
            $table->string('order_type', 15)->default('dine_in')->after('table_label');
            $table->string('source', 15)->default('qr')->after('order_type');
            $table->foreignId('created_by')->nullable()->after('source')->constrained('users')->nullOnDelete();
            $table->string('idempotency_key', 80)->nullable()->after('client_ip');
            $table->string('idempotency_hash', 64)->nullable()->after('idempotency_key');
            $table->unique(['branch_id', 'idempotency_key']);
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropUnique(['branch_id', 'idempotency_key']);
            $table->dropConstrainedForeignId('created_by');
            $table->dropColumn(['order_type', 'source', 'idempotency_key', 'idempotency_hash']);
            $table->unsignedBigInteger('dining_table_id')->nullable(false)->change();
        });
    }
};
