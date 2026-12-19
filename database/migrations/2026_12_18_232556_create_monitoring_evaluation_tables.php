<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('monitoring_evaluation_states', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->unsignedBigInteger('generation');
            $table->unsignedBigInteger('completed_generation');
            $table->boolean('job_queued')->default(false);
        });

        DB::table('monitoring_evaluation_states')->insert([
            'id' => 1,
            'generation' => 1,
            'completed_generation' => 0,
            'job_queued' => false,
        ]);

        Schema::create('monitoring_evaluations', function (Blueprint $table): void {
            $table->foreignId('monitoring_record_id')->primary()->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('generation');
            $table->unsignedTinyInteger('score');
            $table->index(['generation', 'score']);
        });

        Schema::create('monitoring_evaluation_matches', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('monitoring_record_id')->constrained()->cascadeOnDelete();
            $table->foreignId('awardee_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('generation');
            $table->string('decree_display');
            $table->string('award')->nullable();
            $table->unsignedTinyInteger('score');
            $table->boolean('rank_matched');
            $table->boolean('award_matched');
            $table->boolean('date_matched');
            $table->unique(['generation', 'monitoring_record_id', 'awardee_id']);
            $table->index(['generation', 'decree_display']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('monitoring_evaluation_matches');
        Schema::dropIfExists('monitoring_evaluations');
        Schema::dropIfExists('monitoring_evaluation_states');
    }
};
