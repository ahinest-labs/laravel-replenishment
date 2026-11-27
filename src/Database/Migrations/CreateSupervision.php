<?php

declare(strict_types=1);

namespace Asisnet\Replenishment\Database\Migrations;

use Asisnet\Replenishment\Services\PersistenceConnection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\{Blueprint,Builder};

/** Almacena configuración versionada y ejecuciones en la base del paquete. */
final class CreateSupervision extends Migration
{
    /**
     * Resuelve el esquema propio.
     * @return Builder Esquema autorizado.
     * @throws \LogicException Fuera del migrador.
     */
    private function schema(): Builder
    {
        $own = app(PersistenceConnection::class);
        if (!$own->isMigrating()) {
            throw new \LogicException('Use el migrador de Replenishment.');
        }
        return $own->connection()->getSchemaBuilder();
    }

    /**
     * Crea índices de vencimientos, reservas y claves de idempotencia.
     * @return void
     */
    public function up(): void
    {
        $schema = $this->schema();
        $schema->create('replenishment_schedules', function (Blueprint $t) {
            $t->id();
            $t->string('name', 160);
            $t->string('event_type', 40);
            $t->string('status', 16)->default('paused');
            $t->unsignedInteger('version');
            $t->string('created_by', 100);
            $t->bigInteger('next_due')->nullable();
            $t->boolean('missing_recorded')->default(false);
            $t->timestamps(6);
            $t->index(['status','next_due'], 'rep_schedule_due');
        });
        $schema->create('replenishment_schedule_versions', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('schedule_id');
            $t->unsignedInteger('version');
            $t->longText('configuration');
            $t->string('actor_id', 100);
            $t->timestamps(6);
            $t->unique(['schedule_id','version'], 'rep_schedule_version');
            $t->foreign('schedule_id', 'rep_version_schedule')->references('id')->on('replenishment_schedules')->onDelete('no action');
        });
        $schema->create('replenishment_supervision_runs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('schedule_id');
            $t->unsignedInteger('version');
            $t->string('origin', 12);
            $t->string('occurrence', 64);
            $t->string('requested_by', 100)->nullable();
            $t->string('status', 24);
            $t->bigInteger('planned_at');
            $t->bigInteger('started_at')->nullable();
            $t->bigInteger('finished_at')->nullable();
            $t->unsignedBigInteger('duration_ms')->nullable();
            $t->unsignedInteger('deliveries')->default(0);
            $t->unsignedInteger('attempts')->default(0);
            $t->uuid('token')->nullable();
            $t->bigInteger('lease_until')->nullable();
            $t->text('error')->nullable();
            $t->longText('errors')->nullable();
            $t->longText('results')->nullable();
            $t->longText('counts')->nullable();
            $t->timestamps(6);
            $t->unique(['schedule_id','occurrence'], 'rep_run_occurrence');
            $t->index(['status','lease_until'], 'rep_run_recovery');
            $t->index(['schedule_id','status'], 'rep_run_active');
            $t->foreign(['schedule_id','version'], 'rep_run_version')->references(['schedule_id','version'])->on('replenishment_schedule_versions')->onDelete('no action');
        });
    }

    /**
     * Revierte las tres tablas en orden de dependencias.
     * @return void
     */
    public function down(): void
    {
        $schema = $this->schema();
        foreach (['replenishment_supervision_runs','replenishment_schedule_versions','replenishment_schedules'] as $table) {
            $schema->drop($table);
        }
    }
}
