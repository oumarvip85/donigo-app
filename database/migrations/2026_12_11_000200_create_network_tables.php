<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plans', function (Blueprint $t) {
            $t->id();
            $t->uuid('public_id')->unique();
            $t->string('name');
            $t->text('description')->nullable();
            $t->unsignedInteger('current_version')->default(1);
            $t->timestamp('archived_at')->nullable();
            $t->timestamps();
        });

        Schema::create('plan_versions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('plan_id')->constrained()->restrictOnDelete();
            $t->unsignedInteger('version');
            $t->string('name');
            $t->text('description')->nullable();
            $t->unsignedBigInteger('price_xof');
            $t->string('period', 20); // monthly, quarterly, yearly
            $t->unsignedInteger('commission_bps'); // 100 = 1 %
            $t->json('limits')->nullable();
            $t->json('features')->nullable();
            $t->boolean('visible')->default(true);
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['plan_id', 'version']);
        });

        Schema::create('delivery_companies', function (Blueprint $t) {
            $t->id();
            $t->uuid('public_id')->unique();
            $t->string('legal_name');
            $t->string('trade_name');
            $t->string('registration_number', 80)->nullable()->unique();
            $t->string('tax_id', 80)->nullable()->unique();
            $t->string('city', 80);
            $t->json('zones')->nullable();
            $t->string('contact_name');
            $t->string('contact_email');
            $t->string('contact_phone', 20);
            $t->string('status', 20)->default('draft')->index();
            $t->string('billing_mode', 20)->default('subscription');
            $t->foreignId('plan_version_id')->nullable()->constrained()->nullOnDelete();
            $t->json('checklist')->nullable();
            $t->string('source', 20)->default('admin');
            $t->timestamp('submitted_at')->nullable();
            $t->timestamp('approved_at')->nullable();
            $t->timestamp('suspended_at')->nullable();
            $t->json('suspension')->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('company_documents', function (Blueprint $t) {
            $t->id();
            $t->uuid('public_id')->unique();
            $t->foreignId('company_id')->constrained('delivery_companies')->restrictOnDelete();
            $t->string('type', 40);
            $t->string('original_name');
            $t->string('path');
            $t->string('mime', 100);
            $t->unsignedBigInteger('size');
            $t->string('sha256', 64);
            $t->string('status', 20)->default('pending');
            $t->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('company_decisions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained('delivery_companies')->restrictOnDelete();
            $t->string('decision', 20); // submitted, approved, needs_info, rejected, suspended, reactivated, comment
            $t->text('reason')->nullable();
            $t->json('checklist')->nullable();
            $t->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('subscriptions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained('delivery_companies')->restrictOnDelete();
            $t->foreignId('plan_version_id')->constrained()->restrictOnDelete();
            $t->string('status', 20)->default('active');
            $t->timestamp('starts_at');
            $t->timestamp('ends_at')->nullable();
            $t->timestamps();
        });

        Schema::create('merchant_organizations', function (Blueprint $t) {
            $t->id();
            $t->uuid('public_id')->unique();
            $t->string('name');
            $t->string('activity')->nullable();
            $t->string('city', 80)->nullable();
            $t->string('contact_email')->nullable();
            $t->string('contact_phone', 20)->nullable();
            $t->string('status', 20)->default('pending')->index();
            $t->timestamp('suspended_at')->nullable();
            $t->text('suspension_reason')->nullable();
            $t->timestamps();
        });

        Schema::create('customer_profiles', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->unique()->constrained()->restrictOnDelete();
            $t->string('status', 20)->default('active')->index();
            $t->timestamp('suspended_at')->nullable();
            $t->text('suspension_reason')->nullable();
            $t->timestamps();
        });

        Schema::create('courier_profiles', function (Blueprint $t) {
            $t->id();
            $t->uuid('public_id')->unique();
            $t->foreignId('user_id')->unique()->constrained()->restrictOnDelete();
            $t->foreignId('company_id')->nullable()->constrained('delivery_companies')->restrictOnDelete();
            $t->string('status', 20)->default('pending')->index(); // pending, approved, rejected, suspended
            $t->string('vehicle', 20)->nullable();
            $t->string('zone', 80)->nullable();
            $t->boolean('available')->default(false);
            $t->unsignedSmallInteger('rating_x100')->nullable();
            $t->unsignedInteger('missions_count')->default(0);
            $t->string('documents_status', 20)->default('missing');
            $t->timestamp('restricted_at')->nullable();
            $t->text('restriction_reason')->nullable();
            $t->timestamps();
        });

        Schema::create('parcel_templates', function (Blueprint $t) {
            $t->id();
            $t->uuid('public_id')->unique();
            $t->string('code', 30)->unique();
            $t->string('name');
            $t->string('illustration', 20)->default('box');
            $t->unsignedInteger('max_length_cm');
            $t->unsignedInteger('max_width_cm');
            $t->unsignedInteger('max_height_cm');
            $t->unsignedInteger('max_weight_g');
            $t->unsignedBigInteger('surcharge_xof')->default(0);
            $t->boolean('active')->default(true);
            $t->unsignedInteger('version')->default(1);
            $t->unsignedSmallInteger('sort')->default(0);
            $t->timestamps();
        });

        Schema::create('shipments', function (Blueprint $t) {
            $t->id();
            $t->uuid('public_id')->unique();
            $t->string('reference', 20)->unique();
            $t->string('owner_type', 20); // customer, merchant
            $t->unsignedBigInteger('owner_id');
            $t->foreignId('company_id')->nullable()->constrained('delivery_companies')->restrictOnDelete();
            $t->foreignId('courier_id')->nullable()->constrained('courier_profiles')->nullOnDelete();
            $t->string('status', 30)->index();
            $t->string('service', 30)->nullable();
            $t->string('origin_label');
            $t->string('destination_label');
            $t->string('zone', 80)->nullable();
            $t->unsignedBigInteger('price_xof')->default(0);
            $t->string('payment_status', 20)->default('none');
            $t->foreignId('parcel_template_id')->nullable()->constrained()->nullOnDelete();
            $t->json('snapshot')->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->index(['company_id', 'status', 'created_at']);
            $t->index(['owner_type', 'owner_id', 'created_at']);
        });

        Schema::create('shipment_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('shipment_id')->constrained()->restrictOnDelete();
            $t->string('type', 40);
            $t->string('from_status', 30)->nullable();
            $t->string('to_status', 30)->nullable();
            $t->string('actor_type', 20)->nullable();
            $t->unsignedBigInteger('actor_id')->nullable();
            $t->text('note')->nullable();
            $t->timestamp('occurred_at');
            $t->index(['shipment_id', 'occurred_at']);
        });

        Schema::create('promotions', function (Blueprint $t) {
            $t->id();
            $t->uuid('public_id')->unique();
            $t->string('code', 40)->unique();
            $t->foreignId('company_id')->nullable()->constrained('delivery_companies')->restrictOnDelete();
            $t->string('type', 20); // percent, fixed
            $t->unsignedBigInteger('value'); // bps if percent, XOF if fixed
            $t->unsignedBigInteger('max_discount_xof')->nullable();
            $t->unsignedBigInteger('min_order_xof')->nullable();
            $t->timestamp('starts_at');
            $t->timestamp('ends_at')->nullable();
            $t->unsignedInteger('max_uses')->nullable();
            $t->unsignedInteger('per_user_limit')->nullable();
            $t->unsignedInteger('used_count')->default(0);
            $t->unsignedSmallInteger('priority')->default(100);
            $t->string('status', 20)->default('active');
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('promotion_redemptions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('promotion_id')->constrained()->restrictOnDelete();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('shipment_id')->nullable()->constrained()->nullOnDelete();
            $t->unsignedBigInteger('discount_xof');
            $t->timestamps();
            $t->unique(['promotion_id', 'shipment_id']);
        });
    }

    public function down(): void
    {
        foreach (['promotion_redemptions', 'promotions', 'shipment_events', 'shipments', 'parcel_templates', 'courier_profiles', 'customer_profiles', 'merchant_organizations', 'subscriptions', 'company_decisions', 'company_documents', 'delivery_companies', 'plan_versions', 'plans'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
