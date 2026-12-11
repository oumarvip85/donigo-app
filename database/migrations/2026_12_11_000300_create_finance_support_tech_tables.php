<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // ---------- Finance ----------
        Schema::create('ledger_accounts', function (Blueprint $t) {
            $t->id();
            $t->string('code', 120)->unique(); // ex: platform:commission, company:12:payable
            $t->string('kind', 30); // revenue, payable, receivable, cash, clearing
            $t->string('owner_type', 20)->nullable();
            $t->unsignedBigInteger('owner_id')->nullable();
            $t->string('currency', 3)->default('XOF');
            $t->timestamps();
            $t->index(['owner_type', 'owner_id']);
        });

        Schema::create('ledger_entries', function (Blueprint $t) {
            $t->id();
            $t->uuid('public_id')->unique();
            $t->string('type', 40);
            $t->string('reference', 80)->index();
            $t->string('idempotency_key', 120)->unique();
            $t->string('memo')->nullable();
            $t->foreignId('company_id')->nullable()->constrained('delivery_companies')->restrictOnDelete();
            $t->foreignId('reverses_entry_id')->nullable()->constrained('ledger_entries')->restrictOnDelete();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('occurred_at');
            $t->timestamp('created_at')->nullable();
        });

        Schema::create('ledger_postings', function (Blueprint $t) {
            $t->id();
            $t->foreignId('entry_id')->constrained('ledger_entries')->restrictOnDelete();
            $t->foreignId('account_id')->constrained('ledger_accounts')->restrictOnDelete();
            $t->bigInteger('amount'); // débit > 0, crédit < 0 ; somme d'une écriture = 0
            $t->index(['account_id', 'entry_id']);
        });

        Schema::create('invoices', function (Blueprint $t) {
            $t->id();
            $t->uuid('public_id')->unique();
            $t->string('number', 40)->unique();
            $t->foreignId('company_id')->constrained('delivery_companies')->restrictOnDelete();
            $t->foreignId('plan_version_id')->nullable()->constrained()->restrictOnDelete();
            $t->date('period_start');
            $t->date('period_end');
            $t->unsignedBigInteger('amount_xof');
            $t->string('status', 20)->default('issued'); // issued, paid, overdue, cancelled
            $t->date('due_on');
            $t->json('lines');
            $t->timestamps();
        });

        Schema::create('payout_batches', function (Blueprint $t) {
            $t->id();
            $t->uuid('public_id')->unique();
            $t->string('reference', 30)->unique();
            $t->foreignId('company_id')->constrained('delivery_companies')->restrictOnDelete();
            $t->date('period_start');
            $t->date('period_end');
            $t->unsignedBigInteger('gross_xof');
            $t->unsignedBigInteger('commission_xof');
            $t->unsignedBigInteger('net_xof');
            $t->unsignedInteger('tx_count');
            $t->string('status', 20)->index(); // prepared, approved, processing, paid, cancelled
            $t->string('beneficiary_masked')->nullable();
            $t->foreignId('prepared_by')->constrained('users')->restrictOnDelete();
            $t->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->foreignId('confirmed_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->string('proof_reference')->nullable()->unique();
            $t->timestamp('approved_at')->nullable();
            $t->timestamp('paid_at')->nullable();
            $t->text('cancel_reason')->nullable();
            $t->timestamps();
        });

        Schema::create('reconciliation_records', function (Blueprint $t) {
            $t->id();
            $t->uuid('public_id')->unique();
            $t->string('kind', 30); // transport_fee, commission, cod, payout
            $t->string('reference', 80)->index();
            $t->foreignId('company_id')->nullable()->constrained('delivery_companies')->restrictOnDelete();
            $t->string('beneficiary_masked')->nullable();
            $t->bigInteger('gross_xof');
            $t->bigInteger('fee_xof')->default(0);
            $t->bigInteger('net_xof');
            $t->bigInteger('received_xof')->nullable();
            $t->string('provider_reference')->nullable();
            $t->string('status', 20)->default('pending'); // pending, reconciled, discrepancy
            $t->text('note')->nullable();
            $t->foreignId('entry_id')->nullable()->constrained('ledger_entries')->restrictOnDelete();
            $t->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('resolved_at')->nullable();
            $t->timestamps();
            $t->unique(['kind', 'reference']);
        });

        // ---------- Support ----------
        Schema::create('tickets', function (Blueprint $t) {
            $t->id();
            $t->uuid('public_id')->unique();
            $t->string('reference', 20)->unique();
            $t->string('subject');
            $t->string('requester_role', 20);
            $t->string('requester_label');
            $t->foreignId('requester_user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('company_id')->nullable()->constrained('delivery_companies')->nullOnDelete();
            $t->foreignId('shipment_id')->nullable()->constrained()->nullOnDelete();
            $t->string('priority', 10)->default('normal');
            $t->string('status', 20)->default('open'); // open, pending, resolved
            $t->foreignId('assignee_id')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('last_reply_at')->nullable();
            $t->timestamp('agent_read_at')->nullable();
            $t->timestamp('resolved_at')->nullable();
            $t->timestamps();
        });

        Schema::create('ticket_messages', function (Blueprint $t) {
            $t->id();
            $t->foreignId('ticket_id')->constrained()->restrictOnDelete();
            $t->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();
            $t->string('author_side', 20); // agent, requester, system
            $t->boolean('internal')->default(false);
            $t->text('body');
            $t->json('attachments')->nullable();
            $t->string('idempotency_key', 80)->nullable()->unique();
            $t->timestamps();
        });

        Schema::create('disputes', function (Blueprint $t) {
            $t->id();
            $t->uuid('public_id')->unique();
            $t->string('reference', 20)->unique();
            $t->foreignId('company_id')->nullable()->constrained('delivery_companies')->restrictOnDelete();
            $t->foreignId('shipment_id')->nullable()->constrained()->restrictOnDelete();
            $t->string('parties');
            $t->string('opened_by_role', 20);
            $t->string('reason', 60);
            $t->unsignedBigInteger('amount_xof')->default(0);
            $t->string('priority', 10)->default('normal');
            $t->string('status', 20)->default('open'); // open, awaiting_info, resolved, rejected
            $t->foreignId('assignee_id')->nullable()->constrained('users')->nullOnDelete();
            $t->text('decision_reason')->nullable();
            $t->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('decided_at')->nullable();
            $t->timestamps();
        });

        Schema::create('dispute_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('dispute_id')->constrained()->restrictOnDelete();
            $t->string('type', 30); // note, info_requested, assigned, approved, rejected, evidence
            $t->text('body')->nullable();
            $t->boolean('internal')->default(true);
            $t->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('broadcasts', function (Blueprint $t) {
            $t->id();
            $t->uuid('public_id')->unique();
            $t->string('title');
            $t->text('body');
            $t->json('audiences');
            $t->string('zone', 80)->nullable();
            $t->string('channel', 20); // in_app, push, sms, email
            $t->string('status', 20)->default('draft'); // draft, scheduled, sending, sent, failed, cancelled
            $t->timestamp('scheduled_at')->nullable();
            $t->unsignedInteger('estimated_count')->default(0);
            $t->unsignedInteger('sent_count')->default(0);
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('sent_at')->nullable();
            $t->timestamps();
        });

        // ---------- Technique ----------
        Schema::create('audit_logs', function (Blueprint $t) {
            $t->id();
            $t->uuid('public_id')->unique();
            $t->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $t->string('actor_label')->nullable();
            $t->string('actor_role', 60)->nullable();
            $t->foreignId('company_id')->nullable()->constrained('delivery_companies')->nullOnDelete();
            $t->string('action', 80)->index();
            $t->string('object_type', 40)->nullable();
            $t->string('object_id', 64)->nullable();
            $t->string('outcome', 20)->default('success');
            $t->json('before')->nullable();
            $t->json('after')->nullable();
            $t->text('reason')->nullable();
            $t->string('ip', 45)->nullable();
            $t->string('correlation_id', 64)->nullable();
            $t->timestamp('created_at')->index();
            $t->index(['object_type', 'object_id']);
        });

        Schema::create('outbox_events', function (Blueprint $t) {
            $t->id();
            $t->uuid('event_id')->unique();
            $t->string('type', 60)->index();
            $t->unsignedInteger('schema_version')->default(1);
            $t->string('resource_type', 40);
            $t->string('resource_id', 64);
            $t->unsignedBigInteger('tenant_id')->nullable();
            $t->json('payload')->nullable();
            $t->timestamp('occurred_at');
            $t->timestamp('dispatched_at')->nullable()->index();
            $t->unsignedSmallInteger('attempts')->default(0);
            $t->text('last_error')->nullable();
        });

        Schema::create('idempotency_records', function (Blueprint $t) {
            $t->id();
            $t->string('key', 120);
            $t->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
            $t->string('route', 160);
            $t->string('request_hash', 64);
            $t->unsignedSmallInteger('status_code');
            $t->longText('response');
            $t->timestamp('created_at');
            $t->unique(['key', 'user_id', 'route']);
        });

        Schema::create('platform_settings', function (Blueprint $t) {
            $t->id();
            $t->string('section', 30)->unique();
            $t->json('value');
            $t->unsignedInteger('version')->default(1);
            $t->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('integration_configs', function (Blueprint $t) {
            $t->id();
            $t->string('key', 40)->unique(); // payments.wave, maps, sms, push, mail
            $t->string('label');
            $t->string('provider')->nullable();
            $t->text('secret')->nullable(); // chiffré, jamais renvoyé
            $t->string('secret_hint', 12)->nullable();
            $t->string('status', 20)->default('not_configured');
            $t->timestamp('last_test_at')->nullable();
            $t->string('last_test_result')->nullable();
            $t->timestamps();
        });

        Schema::create('system_health_checks', function (Blueprint $t) {
            $t->id();
            $t->string('service', 30);
            $t->string('status', 20); // ok, degraded, down, unknown
            $t->unsignedInteger('latency_ms')->nullable();
            $t->string('detail')->nullable();
            $t->timestamp('checked_at')->index();
            $t->index(['service', 'checked_at']);
        });

        Schema::create('system_incidents', function (Blueprint $t) {
            $t->id();
            $t->string('service', 30);
            $t->string('severity', 20);
            $t->string('title');
            $t->text('detail')->nullable();
            $t->timestamp('started_at');
            $t->timestamp('resolved_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['system_incidents', 'system_health_checks', 'integration_configs', 'platform_settings', 'idempotency_records', 'outbox_events', 'audit_logs', 'broadcasts', 'dispute_events', 'disputes', 'ticket_messages', 'tickets', 'reconciliation_records', 'payout_batches', 'invoices', 'ledger_postings', 'ledger_entries', 'ledger_accounts'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
