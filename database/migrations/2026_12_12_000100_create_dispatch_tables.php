<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase D — exploitation des entreprises de livraison (tenants).
 * Migration strictement additive : nouvelles tables et colonnes nullable/défaut ; aucune suppression de données.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('company_settings', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->unique()->constrained('delivery_companies')->restrictOnDelete();
            $t->json('value');
            $t->unsignedInteger('version')->default(1);
            $t->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('service_areas', function (Blueprint $t) {
            $t->id();
            $t->uuid('public_id')->unique();
            $t->foreignId('company_id')->constrained('delivery_companies')->restrictOnDelete();
            $t->string('name', 120);
            $t->string('city', 80);
            $t->string('commune', 80);
            $t->json('polygon')->nullable();
            $t->boolean('active')->default(true);
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->unique(['company_id', 'city', 'commune']);
        });

        Schema::create('service_levels', function (Blueprint $t) {
            $t->id();
            $t->uuid('public_id')->unique();
            $t->foreignId('company_id')->constrained('delivery_companies')->restrictOnDelete();
            $t->string('code', 20); // planned, standard, express
            $t->string('name', 80);
            $t->unsignedInteger('delay_minutes');
            $t->string('window_start', 5)->nullable();
            $t->string('window_end', 5)->nullable();
            $t->unsignedInteger('max_weight_g')->nullable();
            $t->unsignedInteger('daily_capacity')->nullable();
            $t->json('area_ids')->nullable();
            $t->boolean('active')->default(true);
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->unique(['company_id', 'code']);
        });

        Schema::create('tariffs', function (Blueprint $t) {
            $t->id();
            $t->uuid('public_id')->unique();
            $t->foreignId('company_id')->constrained('delivery_companies')->restrictOnDelete();
            $t->foreignId('area_id')->constrained('service_areas')->restrictOnDelete();
            $t->foreignId('service_level_id')->constrained('service_levels')->restrictOnDelete();
            $t->timestamps();
            $t->unique(['area_id', 'service_level_id']);
        });

        Schema::create('tariff_versions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tariff_id')->constrained()->restrictOnDelete();
            $t->unsignedInteger('version');
            $t->unsignedBigInteger('base_xof');
            $t->unsignedBigInteger('per_km_xof')->default(0);
            $t->unsignedInteger('included_km')->default(0);
            $t->unsignedInteger('weight_threshold_g')->default(0);
            $t->unsignedBigInteger('per_kg_xof')->default(0);
            $t->unsignedBigInteger('urgency_xof')->default(0);
            $t->unsignedBigInteger('minimum_xof')->default(0);
            $t->timestamp('effective_at');
            $t->text('note')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('created_at')->nullable();
            $t->unique(['tariff_id', 'version']);
            $t->index(['tariff_id', 'effective_at']);
        });

        Schema::create('quotes', function (Blueprint $t) {
            $t->id();
            $t->uuid('public_id')->unique();
            $t->foreignId('company_id')->constrained('delivery_companies')->restrictOnDelete();
            $t->foreignId('tariff_version_id')->constrained()->restrictOnDelete();
            $t->json('inputs');
            $t->json('breakdown');
            $t->unsignedBigInteger('total_xof');
            $t->string('status', 20)->default('open'); // open, confirmed, expired
            $t->timestamp('expires_at');
            $t->timestamps();
        });

        Schema::table('shipments', function (Blueprint $t) {
            $t->foreignId('service_level_id')->nullable()->constrained('service_levels')->nullOnDelete();
            $t->foreignId('area_id')->nullable()->constrained('service_areas')->nullOnDelete();
            $t->foreignId('quote_id')->nullable()->constrained('quotes')->nullOnDelete();
            $t->foreignId('tariff_version_id')->nullable()->constrained('tariff_versions')->nullOnDelete();
            $t->string('origin_commune', 80)->nullable();
            $t->string('destination_commune', 80)->nullable();
            $t->decimal('origin_lat', 9, 6)->nullable();
            $t->decimal('origin_lng', 9, 6)->nullable();
            $t->decimal('dest_lat', 9, 6)->nullable();
            $t->decimal('dest_lng', 9, 6)->nullable();
            $t->string('sender_name', 120)->nullable();
            $t->string('sender_phone', 20)->nullable();
            $t->string('recipient_name', 120)->nullable();
            $t->string('recipient_phone', 20)->nullable();
            $t->unsignedInteger('weight_g')->nullable();
            $t->unsignedBigInteger('declared_value_xof')->nullable();
            $t->unsignedBigInteger('paid_xof')->default(0);
            $t->unsignedBigInteger('cod_amount_xof')->default(0);
            $t->string('cod_status', 20)->default('none');
            $t->string('delivery_otp_hash', 100)->nullable();
            $t->timestamp('due_at')->nullable();
            $t->timestamp('collected_at')->nullable();
            $t->timestamp('delivered_at')->nullable();
            $t->unsignedSmallInteger('attempts')->default(0);
            $t->boolean('incident_open')->default(false);
            $t->text('cancel_reason')->nullable();
            $t->text('return_reason')->nullable();
            $t->string('return_address')->nullable();
        });

        Schema::table('courier_profiles', function (Blueprint $t) {
            $t->timestamp('suspended_at')->nullable();
            $t->text('suspension_reason')->nullable();
            $t->timestamp('approved_at')->nullable();
        });

        Schema::create('courier_positions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('courier_id')->constrained('courier_profiles')->cascadeOnDelete();
            $t->decimal('lat', 9, 6);
            $t->decimal('lng', 9, 6);
            $t->unsignedInteger('accuracy_m')->nullable();
            $t->timestamp('recorded_at');
            $t->index(['courier_id', 'recorded_at']);
        });

        Schema::create('courier_documents', function (Blueprint $t) {
            $t->id();
            $t->uuid('public_id')->unique();
            $t->foreignId('courier_id')->constrained('courier_profiles')->restrictOnDelete();
            $t->string('type', 30); // identity, license, insurance, vehicle
            $t->string('original_name');
            $t->string('path');
            $t->string('mime', 100);
            $t->unsignedBigInteger('size');
            $t->string('sha256', 64);
            $t->string('status', 20)->default('pending'); // pending, approved, correction
            $t->text('note')->nullable();
            $t->string('source', 20)->default('courier'); // courier, staff
            $t->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('reviewed_at')->nullable();
            $t->timestamps();
        });

        Schema::create('courier_decisions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('courier_id')->constrained('courier_profiles')->restrictOnDelete();
            $t->string('decision', 30);
            $t->text('reason')->nullable();
            $t->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('payout_accounts', function (Blueprint $t) {
            $t->id();
            $t->string('owner_type', 20); // courier, merchant
            $t->unsignedBigInteger('owner_id');
            $t->string('method', 30);
            $t->text('account_encrypted');
            $t->string('masked', 60);
            $t->timestamp('verified_at')->nullable();
            $t->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $t->boolean('active')->default(true);
            $t->timestamps();
            $t->index(['owner_type', 'owner_id', 'active']);
        });

        Schema::create('assignments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('shipment_id')->constrained()->restrictOnDelete();
            $t->foreignId('company_id')->constrained('delivery_companies')->restrictOnDelete();
            $t->foreignId('courier_id')->constrained('courier_profiles')->restrictOnDelete();
            $t->string('kind', 20)->default('delivery'); // delivery, return
            $t->string('status', 20)->default('active'); // active, released, declined, completed
            $t->unsignedBigInteger('active_shipment_id')->nullable()->unique(); // une seule attribution active par mission
            $t->text('reason')->nullable();
            $t->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('released_at')->nullable();
            $t->timestamps();
            $t->index(['courier_id', 'status']);
        });

        Schema::create('proofs', function (Blueprint $t) {
            $t->id();
            $t->uuid('public_id')->unique();
            $t->foreignId('shipment_id')->constrained()->restrictOnDelete();
            $t->string('stage', 20); // pickup, delivery, attempt, return
            $t->string('type', 20); // photo, otp, signature, receipt, code
            $t->string('path')->nullable();
            $t->string('sha256', 64)->nullable();
            $t->json('meta')->nullable();
            $t->string('actor_type', 20);
            $t->unsignedBigInteger('actor_id')->nullable();
            $t->timestamp('created_at');
        });

        Schema::create('incidents', function (Blueprint $t) {
            $t->id();
            $t->uuid('public_id')->unique();
            $t->string('reference', 20)->unique();
            $t->foreignId('company_id')->constrained('delivery_companies')->restrictOnDelete();
            $t->foreignId('shipment_id')->constrained()->restrictOnDelete();
            $t->string('type', 40);
            $t->string('priority', 10)->default('normal');
            $t->string('status', 20)->default('open'); // open, in_progress, resolved
            $t->text('description')->nullable();
            $t->foreignId('assignee_id')->nullable()->constrained('users')->nullOnDelete();
            $t->string('opened_by_type', 20);
            $t->unsignedBigInteger('opened_by_id')->nullable();
            $t->text('resolution')->nullable();
            $t->timestamp('resolved_at')->nullable();
            $t->timestamps();
            $t->index(['company_id', 'status']);
        });

        Schema::create('incident_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('incident_id')->constrained()->restrictOnDelete();
            $t->string('type', 30);
            $t->text('body')->nullable();
            $t->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('claims', function (Blueprint $t) {
            $t->id();
            $t->uuid('public_id')->unique();
            $t->string('reference', 20)->unique();
            $t->foreignId('company_id')->constrained('delivery_companies')->restrictOnDelete();
            $t->foreignId('shipment_id')->constrained()->restrictOnDelete();
            $t->string('owner_type', 20);
            $t->unsignedBigInteger('owner_id');
            $t->string('reason', 40);
            $t->text('description');
            $t->json('attachments')->nullable();
            $t->unsignedBigInteger('amount_requested_xof');
            $t->unsignedBigInteger('amount_approved_xof')->nullable();
            $t->string('status', 20)->default('open'); // open, awaiting_info, approved, rejected, escalated
            $t->foreignId('assignee_id')->nullable()->constrained('users')->nullOnDelete();
            $t->text('decision_reason')->nullable();
            $t->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('decided_at')->nullable();
            $t->timestamp('due_at')->nullable();
            $t->foreignId('dispute_id')->nullable()->constrained('disputes')->nullOnDelete();
            $t->timestamps();
            $t->index(['company_id', 'status']);
        });

        Schema::create('claim_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('claim_id')->constrained()->restrictOnDelete();
            $t->string('type', 30);
            $t->text('body')->nullable();
            $t->boolean('visible_to_owner')->default(true);
            $t->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('refunds', function (Blueprint $t) {
            $t->id();
            $t->uuid('public_id')->unique();
            $t->string('reference', 20)->unique();
            $t->foreignId('company_id')->constrained('delivery_companies')->restrictOnDelete();
            $t->foreignId('shipment_id')->constrained()->restrictOnDelete();
            $t->foreignId('claim_id')->nullable()->constrained()->nullOnDelete();
            $t->unsignedBigInteger('amount_xof');
            $t->string('reason', 60);
            $t->text('note')->nullable();
            $t->string('method', 30);
            $t->string('status', 20)->default('requested'); // requested, approved, rejected, paid
            $t->foreignId('prepared_by')->constrained('users')->restrictOnDelete();
            $t->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->foreignId('processed_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->string('provider_reference')->nullable()->unique();
            $t->string('proof_path')->nullable();
            $t->text('reject_reason')->nullable();
            $t->timestamp('approved_at')->nullable();
            $t->timestamp('paid_at')->nullable();
            $t->timestamps();
            $t->index(['company_id', 'status']);
        });

        Schema::create('merchant_relations', function (Blueprint $t) {
            $t->id();
            $t->uuid('public_id')->unique();
            $t->foreignId('company_id')->constrained('delivery_companies')->restrictOnDelete();
            $t->foreignId('merchant_id')->constrained('merchant_organizations')->restrictOnDelete();
            $t->string('status', 20)->default('draft'); // draft, pending, needs_info, approved, rejected, suspended
            $t->unsignedInteger('current_terms_version')->nullable();
            $t->text('decision_reason')->nullable();
            $t->string('source', 20)->default('tenant'); // tenant, merchant
            $t->timestamp('approved_at')->nullable();
            $t->timestamp('suspended_at')->nullable();
            $t->timestamps();
            $t->unique(['company_id', 'merchant_id']);
        });

        Schema::create('merchant_terms', function (Blueprint $t) {
            $t->id();
            $t->foreignId('relation_id')->constrained('merchant_relations')->restrictOnDelete();
            $t->unsignedInteger('version');
            $t->string('billing_mode', 20); // prepaid, invoice
            $t->unsignedBigInteger('credit_limit_xof')->default(0);
            $t->json('services')->nullable();
            $t->boolean('cod_enabled')->default(false);
            $t->unsignedBigInteger('cod_limit_xof')->default(0);
            $t->unsignedInteger('cod_fee_bps')->default(0);
            $t->string('payout_frequency', 20)->nullable(); // weekly, biweekly, monthly
            $t->json('required_documents')->nullable();
            $t->string('contract_path')->nullable();
            $t->string('contract_name')->nullable();
            $t->string('status', 20)->default('draft'); // draft, approved, superseded
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('approved_at')->nullable();
            $t->timestamps();
            $t->unique(['relation_id', 'version']);
        });

        Schema::create('relation_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('relation_id')->constrained('merchant_relations')->restrictOnDelete();
            $t->string('type', 30);
            $t->text('body')->nullable();
            $t->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('shipper_restrictions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained('delivery_companies')->restrictOnDelete();
            $t->string('owner_type', 20);
            $t->unsignedBigInteger('owner_id');
            $t->text('reason');
            $t->boolean('active')->default(true);
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('lifted_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('lifted_at')->nullable();
            $t->timestamps();
            $t->index(['company_id', 'owner_type', 'owner_id', 'active']);
        });

        Schema::create('tenant_payouts', function (Blueprint $t) {
            $t->id();
            $t->uuid('public_id')->unique();
            $t->string('reference', 30)->unique();
            $t->foreignId('company_id')->constrained('delivery_companies')->restrictOnDelete();
            $t->string('kind', 20); // courier, merchant
            $t->unsignedBigInteger('gross_xof');
            $t->unsignedBigInteger('fees_xof')->default(0);
            $t->unsignedBigInteger('net_xof');
            $t->string('status', 20)->default('prepared'); // prepared, approved, paid, rejected
            $t->foreignId('prepared_by')->constrained('users')->restrictOnDelete();
            $t->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->foreignId('confirmed_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->string('proof_reference')->nullable()->unique();
            $t->string('proof_path')->nullable();
            $t->text('reject_reason')->nullable();
            $t->timestamp('approved_at')->nullable();
            $t->timestamp('paid_at')->nullable();
            $t->timestamps();
            $t->index(['company_id', 'kind', 'status']);
        });

        Schema::create('tenant_payout_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('payout_id')->constrained('tenant_payouts')->restrictOnDelete();
            $t->string('beneficiary_type', 20);
            $t->unsignedBigInteger('beneficiary_id');
            $t->foreignId('payout_account_id')->nullable()->constrained()->nullOnDelete();
            $t->string('beneficiary_masked', 60)->nullable();
            $t->unsignedBigInteger('gross_xof');
            $t->unsignedBigInteger('fees_xof')->default(0);
            $t->unsignedBigInteger('net_xof');
            $t->unsignedInteger('items')->default(0);
        });

        Schema::create('cod_collections', function (Blueprint $t) {
            $t->id();
            $t->uuid('public_id')->unique();
            $t->foreignId('shipment_id')->unique()->constrained()->restrictOnDelete();
            $t->foreignId('company_id')->constrained('delivery_companies')->restrictOnDelete();
            $t->foreignId('merchant_id')->constrained('merchant_organizations')->restrictOnDelete();
            $t->foreignId('courier_id')->nullable()->constrained('courier_profiles')->nullOnDelete();
            $t->unsignedBigInteger('expected_xof');
            $t->unsignedBigInteger('collected_xof')->nullable();
            $t->string('method', 20)->nullable(); // cash, mobile_money
            $t->timestamp('collected_at')->nullable();
            $t->unsignedBigInteger('remitted_xof')->nullable();
            $t->string('remit_reference')->nullable();
            $t->string('receipt_path')->nullable();
            $t->timestamp('remitted_at')->nullable();
            $t->string('status', 20)->default('expected'); // expected, collected, remitted, reconciled, discrepancy, settled
            $t->text('discrepancy_note')->nullable();
            $t->foreignId('reconciled_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('reconciled_at')->nullable();
            $t->foreignId('payout_id')->nullable()->constrained('tenant_payouts')->nullOnDelete();
            $t->timestamps();
            $t->index(['company_id', 'status']);
        });

        Schema::create('tours', function (Blueprint $t) {
            $t->id();
            $t->uuid('public_id')->unique();
            $t->string('reference', 20)->unique();
            $t->foreignId('company_id')->constrained('delivery_companies')->restrictOnDelete();
            $t->foreignId('courier_id')->nullable()->constrained('courier_profiles')->nullOnDelete();
            $t->date('day');
            $t->string('zone', 80)->nullable();
            $t->string('status', 20)->default('draft'); // draft, assigned, in_progress, done
            $t->unsignedInteger('version')->default(1);
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('tour_stops', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tour_id')->constrained()->cascadeOnDelete();
            $t->foreignId('shipment_id')->constrained()->restrictOnDelete();
            $t->string('kind', 10); // pickup, dropoff
            $t->unsignedSmallInteger('position');
            $t->string('status', 20)->default('pending'); // pending, done
            $t->unique(['tour_id', 'shipment_id', 'kind']);
        });

        Schema::create('reviews', function (Blueprint $t) {
            $t->id();
            $t->uuid('public_id')->unique();
            $t->foreignId('company_id')->constrained('delivery_companies')->restrictOnDelete();
            $t->foreignId('shipment_id')->unique()->constrained()->restrictOnDelete();
            $t->foreignId('courier_id')->nullable()->constrained('courier_profiles')->nullOnDelete();
            $t->unsignedTinyInteger('rating');
            $t->text('comment')->nullable();
            $t->string('status', 20)->default('visible'); // visible, hidden
            $t->text('hidden_reason')->nullable();
            $t->foreignId('moderated_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('moderated_at')->nullable();
            $t->timestamps();
        });

        Schema::create('message_templates', function (Blueprint $t) {
            $t->id();
            $t->uuid('public_id')->unique();
            $t->foreignId('company_id')->constrained('delivery_companies')->restrictOnDelete();
            $t->string('name', 120);
            $t->string('channel', 20); // in_app, sms, email, push
            $t->string('locale', 10)->default('fr-CI');
            $t->string('trigger', 40);
            $t->string('subject')->nullable();
            $t->text('body');
            $t->boolean('active')->default(false);
            $t->unsignedInteger('version')->default(1);
            $t->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        Schema::table('tickets', function (Blueprint $t) {
            $t->timestamp('escalated_at')->nullable();
        });

        Schema::table('merchant_organizations', function (Blueprint $t) {
            $t->string('contact_name', 120)->nullable();
            $t->string('address')->nullable();
            $t->string('registration_number', 80)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('merchant_organizations', fn (Blueprint $t) => $t->dropColumn(['contact_name', 'address', 'registration_number']));
        Schema::table('tickets', fn (Blueprint $t) => $t->dropColumn('escalated_at'));
        foreach (['message_templates', 'reviews', 'tour_stops', 'tours', 'cod_collections', 'tenant_payout_lines', 'tenant_payouts', 'shipper_restrictions', 'relation_events', 'merchant_terms', 'merchant_relations', 'refunds', 'claim_events', 'claims', 'incident_events', 'incidents', 'proofs', 'assignments', 'payout_accounts', 'courier_decisions', 'courier_documents', 'courier_positions'] as $t) {
            Schema::dropIfExists($t);
        }
        Schema::table('courier_profiles', fn (Blueprint $t) => $t->dropColumn(['suspended_at', 'suspension_reason', 'approved_at']));
        Schema::table('shipments', function (Blueprint $t) {
            foreach (['service_level_id', 'area_id', 'quote_id', 'tariff_version_id'] as $fk) {
                $t->dropConstrainedForeignId($fk);
            }
            $t->dropColumn(['origin_commune', 'destination_commune', 'origin_lat', 'origin_lng', 'dest_lat', 'dest_lng', 'sender_name', 'sender_phone', 'recipient_name', 'recipient_phone', 'weight_g', 'declared_value_xof', 'paid_xof', 'cod_amount_xof', 'cod_status', 'delivery_otp_hash', 'due_at', 'collected_at', 'delivered_at', 'attempts', 'incident_open', 'cancel_reason', 'return_reason', 'return_address']);
        });
        foreach (['quotes', 'tariff_versions', 'tariffs', 'service_levels', 'service_areas', 'company_settings'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
