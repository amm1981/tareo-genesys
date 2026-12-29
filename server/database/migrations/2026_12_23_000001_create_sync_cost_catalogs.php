<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sync_cost_catalogs', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->foreignId('sync_run_id')->constrained('sync_runs');
            $table->primary('sync_run_id');
            $table->char('checksum', 64);
            $table->longText('payload');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Rollback bloqueado para conservar las homologaciones publicadas.');
    }
};
