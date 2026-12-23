<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A keyed hash of each order webhook's normalized shipping address, so repeated-address detection can find the few
 * orders sharing an address in SQL instead of decrypting every order webhook of the last seven days on each event.
 * NULL means "not computed" (rows from before this column), and detection still reads those payloads.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('webhook_events', function (Blueprint $table): void {
            $table->string('shipping_address_hash', 64)->nullable()->after('payload');
            $table->index(['store_id', 'shipping_address_hash']);
        });
    }

    public function down(): void
    {
        Schema::table('webhook_events', function (Blueprint $table): void {
            $table->dropIndex(['store_id', 'shipping_address_hash']);
            $table->dropColumn('shipping_address_hash');
        });
    }
};
