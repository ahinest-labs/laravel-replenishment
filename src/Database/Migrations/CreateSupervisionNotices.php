<?php

declare(strict_types=1);

namespace Asisnet\Replenishment\Database\Migrations;

use Asisnet\Replenishment\Services\PersistenceConnection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\{Blueprint,Builder};

/** Guarda la decisión de correo y las entregas individuales en la base propia. */
final class CreateSupervisionNotices extends Migration
{
    /** @return Builder Esquema del migrador autorizado. @throws \LogicException Ante una invocación externa. */
    private function schema(): Builder
    {
        $own = app(PersistenceConnection::class);
        if (!$own->isMigrating()) {
            throw new \LogicException('Use el migrador de Replenishment.');
        }
        return $own->connection()->getSchemaBuilder();
    }

    /** Crea la auditoría sin solicitar envíos retrospectivos. @return void */
    public function up(): void
    {
        $schema = $this->schema();
        $schema->table('replenishment_supervision_runs', fn (Blueprint $t) => $t->boolean('mail_requested')->default(false));
        $schema->create('replenishment_supervision_notices', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('run_id');
            $t->unsignedInteger('version');
            $t->string('recipient',254);
            $t->string('status',16);
            $t->unsignedInteger('attempts')->default(0);
            $t->unsignedBigInteger('requested_at');
            $t->unsignedBigInteger('available_at');
            $t->uuid('token')->nullable();
            $t->unsignedBigInteger('transport_at')->nullable();
            $t->unsignedBigInteger('accepted_at')->nullable();
            $t->string('last_error')->nullable();
            $t->timestamps(6);
            $t->unique(['run_id','recipient'],'rep_notice_recipient');
            $t->index(['status','available_at'],'rep_notice_due');
            $t->foreign('run_id','rep_notice_run')->references('id')->on('replenishment_supervision_runs')->onDelete('no action');
        });
    }

    /** Retira exclusivamente los datos de notificación. @return void */
    public function down(): void
    {
        $schema = $this->schema();
        $schema->drop('replenishment_supervision_notices');
        $schema->table('replenishment_supervision_runs', fn (Blueprint $t) => $t->dropColumn('mail_requested'));
    }
}
