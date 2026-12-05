<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};
use Modules\Accounting\Support\PostgresIntegrity;

return new class extends Migration {
    public function up(): void
    {
        $schema = Schema::connection('tenant');
        $owned = function (Blueprint $t, string $tag) {
            $t->uuid('id')->primary(); $t->uuid('organization_id'); $t->uuid('company_id');
            $t->unique(['organization_id', 'company_id', 'id'], 'uq_sched_' . $tag . '_owner');
            $t->foreign(['organization_id', 'company_id'], 'fk_sched_' . $tag . '_company')->references(['organization_id', 'id'])->on('accounting_companies')->onDelete('restrict');
        };
        $schema->create('accounting_reconciliation_schedules', function (Blueprint $t) use ($owned) {
            $owned($t, 'head'); $t->unsignedInteger('version')->default(1); $t->string('state', 24)->default('unconfigured');
            $t->uuid('authorization_id')->nullable(); $t->string('authorization_hash', 64)->nullable();
            $t->uuid('last_day_id')->nullable(); $t->string('last_day_hash', 64)->nullable(); $t->timestamps();
            $t->unique('company_id', 'uq_sched_book');
        });
        $schema->create('accounting_reconciliation_schedule_authorizations', function (Blueprint $t) use ($owned) {
            $owned($t, 'grant'); $t->uuid('schedule_id'); $t->unsignedInteger('version_before'); $t->unsignedInteger('version_after');
            $t->string('action', 24); $t->uuid('previous_id')->nullable(); $t->string('previous_hash', 64)->nullable();
            $t->json('definition'); $t->text('reason'); $t->unsignedInteger('authorized_by'); $t->string('authorized_by_name');
            $t->json('request_payload'); $t->json('evidence'); $t->string('integrity_hash', 64); $t->timestamps();
            $t->unique(['company_id', 'schedule_id', 'version_after'], 'uq_sched_grant_version');
            $t->foreign(['organization_id', 'company_id', 'schedule_id'], 'fk_sched_grant_head')->references(['organization_id', 'company_id', 'id'])->on('accounting_reconciliation_schedules')->onDelete('restrict');
            $t->foreign(['organization_id', 'company_id', 'previous_id'], 'fk_sched_grant_prev')->references(['organization_id', 'company_id', 'id'])->on('accounting_reconciliation_schedule_authorizations')->onDelete('restrict');
            $t->foreign('authorized_by', 'fk_sched_grant_user')->references('id')->on('users')->onDelete('restrict');
        });
        $schema->create('accounting_reconciliation_schedule_days', function (Blueprint $t) use ($owned) {
            $owned($t, 'day'); $t->uuid('schedule_id'); $t->uuid('authorization_id'); $t->string('authorization_hash', 64);
            $t->unsignedInteger('sequence'); $t->date('slot_date'); $t->uuid('previous_id')->nullable(); $t->string('previous_hash', 64)->nullable();
            $t->json('definition'); $t->string('integrity_hash', 64); $t->timestamps();
            $t->unique(['company_id', 'authorization_id', 'sequence'], 'uq_sched_day_sequence');
            $t->unique(['company_id', 'authorization_id', 'slot_date'], 'uq_sched_day_date');
            $t->unique(['organization_id', 'company_id', 'authorization_id', 'id'], 'uq_sched_day_grant_owner');
            $t->foreign(['organization_id', 'company_id', 'schedule_id'], 'fk_sched_day_head')->references(['organization_id', 'company_id', 'id'])->on('accounting_reconciliation_schedules')->onDelete('restrict');
            $t->foreign(['organization_id', 'company_id', 'authorization_id'], 'fk_sched_day_grant')->references(['organization_id', 'company_id', 'id'])->on('accounting_reconciliation_schedule_authorizations')->onDelete('restrict');
            $t->foreign(['organization_id', 'company_id', 'previous_id'], 'fk_sched_day_prev')->references(['organization_id', 'company_id', 'id'])->on('accounting_reconciliation_schedule_days')->onDelete('restrict');
        });
        $schema->create('accounting_reconciliation_schedule_partitions', function (Blueprint $t) use ($owned) {
            $owned($t, 'part'); $t->uuid('day_id'); $t->uuid('authorization_id'); $t->string('scope_key', 24); $t->date('from_date'); $t->date('to_date');
            $t->string('operation_key', 100); $t->string('definition_hash', 64);
            $t->unsignedInteger('version')->default(1); $t->unsignedInteger('epoch')->default(0); $t->string('state', 24)->default('pending');
            $t->uuid('current_attempt_id')->nullable(); $t->uuid('head_event_id')->nullable(); $t->string('head_hash', 64)->nullable();
            $t->dateTime('lease_until')->nullable(); $t->dateTime('retry_at')->nullable(); $t->json('receipt')->nullable(); $t->timestamps();
            $t->unique(['company_id', 'day_id', 'scope_key'], 'uq_sched_part_scope');
            $t->unique(['company_id', 'operation_key'], 'uq_sched_part_key');
            $t->foreign(['organization_id', 'company_id', 'authorization_id', 'day_id'], 'fk_sched_part_day')->references(['organization_id', 'company_id', 'authorization_id', 'id'])->on('accounting_reconciliation_schedule_days')->onDelete('restrict');
        });
        $schema->create('accounting_reconciliation_schedule_attempt_events', function (Blueprint $t) use ($owned) {
            $owned($t, 'event'); $t->uuid('partition_id'); $t->unsignedInteger('version_before'); $t->unsignedInteger('version_after');
            $t->string('action', 24); $t->uuid('attempt_id')->nullable(); $t->uuid('previous_id')->nullable(); $t->string('previous_hash', 64)->nullable();
            $t->json('projection_before'); $t->json('projection_after'); $t->json('evidence'); $t->string('integrity_hash', 64); $t->timestamps();
            $t->unique(['company_id', 'partition_id', 'version_after'], 'uq_sched_event_version');
            $t->foreign(['organization_id', 'company_id', 'partition_id'], 'fk_sched_event_part')->references(['organization_id', 'company_id', 'id'])->on('accounting_reconciliation_schedule_partitions')->onDelete('restrict');
            foreach (['attempt_id' => 'attempt', 'previous_id' => 'prev'] as $field => $tag) {
                $t->foreign(['organization_id', 'company_id', $field], 'fk_sched_event_' . $tag)->references(['organization_id', 'company_id', 'id'])->on('accounting_reconciliation_schedule_attempt_events')->onDelete('restrict');
            }
        });
        $schema->table('accounting_reconciliation_schedules', function (Blueprint $t) {
            $t->foreign(['organization_id', 'company_id', 'authorization_id'], 'fk_sched_head_grant')->references(['organization_id', 'company_id', 'id'])->on('accounting_reconciliation_schedule_authorizations')->onDelete('restrict');
            $t->foreign(['organization_id', 'company_id', 'last_day_id'], 'fk_sched_head_day')->references(['organization_id', 'company_id', 'id'])->on('accounting_reconciliation_schedule_days')->onDelete('restrict');
        });
        $schema->table('accounting_reconciliation_schedule_partitions', function (Blueprint $t) {
            foreach (['current_attempt_id' => 'attempt', 'head_event_id' => 'event'] as $field => $tag) {
                $t->foreign(['organization_id', 'company_id', $field], 'fk_sched_part_' . $tag)->references(['organization_id', 'company_id', 'id'])->on('accounting_reconciliation_schedule_attempt_events')->onDelete('restrict');
            }
        });
        foreach (['authorizations' => 'grant', 'days' => 'day', 'attempt_events' => 'event'] as $table => $tag) {
            foreach (['UPDATE', 'DELETE'] as $event) {
                PostgresIntegrity::reject("accounting_reconciliation_schedule_$table", "accounting_sched_{$tag}_" . strtolower($event), $event, 'Evidencia de programacion inmutable');
            }
        }
        foreach (['schedules' => 'head', 'schedule_partitions' => 'part'] as $suffix => $tag) {
            $table = 'accounting_reconciliation_' . $suffix;
            PostgresIntegrity::reject($table, "accounting_sched_{$tag}_del", 'DELETE', 'Programacion conservada');
            $fixed = ['id', 'organization_id', 'company_id', 'created_at'];
            if ($tag === 'part') { $fixed = [...$fixed, 'day_id', 'authorization_id', 'scope_key', 'from_date', 'to_date', 'operation_key', 'definition_hash']; }
            $checks = implode(' OR ', array_map(fn($field) => "OLD.$field IS DISTINCT FROM NEW.$field", $fixed));
            PostgresIntegrity::reject($table, "accounting_sched_{$tag}_upd", 'UPDATE', 'Identidad de programacion inmutable', $checks);
        }
    }

    public function down(): void
    {
        foreach (['schedules', 'schedule_authorizations', 'schedule_days', 'schedule_partitions', 'schedule_attempt_events'] as $table) {
            if (DB::connection('tenant')->table('accounting_reconciliation_' . $table)->exists()) { throw new RuntimeException('No se elimina la historia de programacion conservada.'); }
        }
        foreach (['update', 'delete'] as $event) {
            PostgresIntegrity::drop('accounting_reconciliation_schedule_authorizations', "accounting_sched_grant_$event");
        }
        foreach (['update', 'delete'] as $event) {
            PostgresIntegrity::drop('accounting_reconciliation_schedule_days', "accounting_sched_day_$event");
        }
        foreach (['update', 'delete'] as $event) {
            PostgresIntegrity::drop('accounting_reconciliation_schedule_attempt_events', "accounting_sched_event_$event");
        }
        foreach (['del', 'upd'] as $event) {
            PostgresIntegrity::drop('accounting_reconciliation_schedules', "accounting_sched_head_$event");
        }
        foreach (['del', 'upd'] as $event) {
            PostgresIntegrity::drop('accounting_reconciliation_schedule_partitions', "accounting_sched_part_$event");
        }
        $schema = Schema::connection('tenant');
        $schema->table('accounting_reconciliation_schedules', function (Blueprint $t) { $t->dropForeign('fk_sched_head_grant'); $t->dropForeign('fk_sched_head_day'); });
        $schema->table('accounting_reconciliation_schedule_partitions', function (Blueprint $t) { $t->dropForeign('fk_sched_part_attempt'); $t->dropForeign('fk_sched_part_event'); });
        foreach (['schedule_attempt_events', 'schedule_partitions', 'schedule_days', 'schedule_authorizations', 'schedules'] as $suffix) { $schema->dropIfExists('accounting_reconciliation_' . $suffix); }
    }
};
