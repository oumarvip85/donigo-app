<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Phase B — application des commerçants. Migration additive uniquement. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->json('preferences')->nullable();
            $t->timestamp('phone_verified_at')->nullable();
        });

        Schema::table('merchant_organizations', function (Blueprint $t) {
            $t->string('billing_name')->nullable();
            $t->string('billing_address')->nullable();
            $t->string('tax_id', 60)->nullable();
            $t->string('billing_email')->nullable();
            $t->string('billing_contact')->nullable();
            $t->string('billing_phone', 20)->nullable();
            $t->unsignedInteger('billing_version')->default(1);
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('submitted_at')->nullable();
        });

        Schema::create('merchant_documents', function (Blueprint $t) {
            $t->id();
            $t->uuid('public_id')->unique();
            $t->foreignId('merchant_id')->constrained('merchant_organizations')->restrictOnDelete();
            $t->string('type', 30);
            $t->string('path');
            $t->string('original_name');
            $t->string('mime', 80);
            $t->unsignedInteger('size');
            $t->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('verification_codes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->restrictOnDelete();
            $t->string('purpose', 30); // register, payout_account
            $t->string('channel', 10); // email
            $t->string('code_hash');
            $t->unsignedTinyInteger('attempts')->default(0);
            $t->timestamp('expires_at');
            $t->timestamp('consumed_at')->nullable();
            $t->timestamps();
            $t->index(['user_id', 'purpose']);
        });

        Schema::create('shipment_batches', function (Blueprint $t) {
            $t->id();
            $t->uuid('public_id')->unique();
            $t->string('reference', 20)->unique();
            $t->foreignId('merchant_id')->constrained('merchant_organizations')->restrictOnDelete();
            $t->foreignId('company_id')->constrained('delivery_companies')->restrictOnDelete();
            $t->string('name');
            $t->string('pickup_label');
            $t->string('pickup_commune', 80);
            $t->text('pickup_instructions')->nullable();
            $t->string('status', 20)->default('draft'); // draft, quoted, confirmed, cancelled
            $t->foreignId('service_level_id')->nullable()->constrained('service_levels')->nullOnDelete();
            $t->string('billing_mode', 20)->nullable(); // prepaid, invoice
            $t->json('quote')->nullable();
            $t->unsignedBigInteger('quote_total_xof')->nullable();
            $t->timestamp('quote_expires_at')->nullable();
            $t->unsignedInteger('quote_version')->default(0);
            $t->date('slot_date')->nullable();
            $t->string('slot_start', 5)->nullable();
            $t->string('slot_end', 5)->nullable();
            $t->timestamp('confirmed_at')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->index(['merchant_id', 'status', 'created_at']);
        });

        Schema::create('batch_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('batch_id')->constrained('shipment_batches')->restrictOnDelete();
            $t->unsignedInteger('line_no');
            $t->json('data');
            $t->json('errors')->nullable();
            $t->string('status', 20)->default('invalid'); // ready, invalid
            $t->unsignedBigInteger('price_xof')->nullable();
            $t->foreignId('shipment_id')->nullable()->constrained()->nullOnDelete();
            $t->timestamps();
            $t->unique(['batch_id', 'line_no']);
        });

        Schema::create('pickup_bookings', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained('delivery_companies')->restrictOnDelete();
            $t->date('slot_date');
            $t->string('slot_start', 5);
            $t->string('slot_end', 5);
            $t->string('owner_kind', 10); // batch, shipment
            $t->unsignedBigInteger('owner_id');
            $t->string('status', 20)->default('booked'); // booked, cancelled
            $t->timestamps();
            $t->index(['company_id', 'slot_date', 'slot_start', 'status']);
            $t->unique(['owner_kind', 'owner_id']);
        });

        Schema::create('merchant_invoices', function (Blueprint $t) {
            $t->id();
            $t->uuid('public_id')->unique();
            $t->string('number', 40)->unique();
            $t->foreignId('company_id')->constrained('delivery_companies')->restrictOnDelete();
            $t->foreignId('merchant_id')->constrained('merchant_organizations')->restrictOnDelete();
            $t->date('period_start');
            $t->date('period_end');
            $t->json('lines');
            $t->unsignedBigInteger('amount_xof');
            $t->string('status', 20)->default('issued'); // issued, paid, cancelled
            $t->date('due_on');
            $t->json('issuer');
            $t->json('billing'); // coordonnées figées à l'émission
            $t->timestamp('paid_at')->nullable();
            $t->string('payment_reference')->nullable()->unique();
            $t->string('receipt_path')->nullable();
            $t->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->index(['merchant_id', 'status']);
            $t->unique(['company_id', 'merchant_id', 'period_start']);
        });

        Schema::create('shipment_drafts', function (Blueprint $t) {
            $t->id();
            $t->uuid('public_id')->unique();
            $t->foreignId('merchant_id')->constrained('merchant_organizations')->restrictOnDelete();
            $t->foreignId('user_id')->constrained()->restrictOnDelete();
            $t->json('data');
            $t->timestamps();
        });

        Schema::table('shipments', function (Blueprint $t) {
            $t->foreignId('batch_id')->nullable()->constrained('shipment_batches')->nullOnDelete();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->string('label_code', 24)->nullable()->unique();
            $t->string('content_label')->nullable();
            $t->string('billing_mode', 20)->nullable();
            $t->foreignId('invoice_id')->nullable()->constrained('merchant_invoices')->nullOnDelete();
        });

        Schema::table('tickets', function (Blueprint $t) {
            $t->foreignId('merchant_id')->nullable()->constrained('merchant_organizations')->nullOnDelete();
            $t->string('category', 30)->nullable();
            $t->timestamp('requester_read_at')->nullable();
        });
    }

    /** Retire clés étrangères puis colonnes (MySQL). */
    private function dropCols(string $table, array $fks, array $cols): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            Schema::table($table, function (Blueprint $t) use ($table, $fks) {
                foreach ($fks as $c) {
                    $t->dropForeign([$c]);
                }
            });
        }
        // SQLite (tests uniquement) ne sait pas retirer une colonne portant une FK : elle reste, inerte.
        $drop = DB::getDriverName() === 'sqlite' ? $cols : array_merge($fks, $cols);
        if ($drop) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn($drop));
        }
    }

    public function down(): void
    {
        $this->dropCols('tickets', ['merchant_id'], ['category', 'requester_read_at']);
        $this->dropCols('shipments', ['batch_id', 'created_by', 'invoice_id'], ['label_code', 'content_label', 'billing_mode']);
        foreach (['shipment_drafts', 'merchant_invoices', 'pickup_bookings', 'batch_lines', 'shipment_batches', 'verification_codes', 'merchant_documents'] as $tb) {
            Schema::dropIfExists($tb);
        }
        $this->dropCols('merchant_organizations', ['created_by'], ['billing_name', 'billing_address', 'tax_id', 'billing_email', 'billing_contact', 'billing_phone', 'billing_version', 'submitted_at']);
        $this->dropCols('users', [], ['preferences', 'phone_verified_at']);
    }
};
