<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('lms_rapor_adjustments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('academic_year_id')->nullable();
            $table->unsignedBigInteger('semester_id')->nullable();
            $table->unsignedBigInteger('school_class_id');
            $table->unsignedBigInteger('subject_id');
            // Integer without cross-DB FK to db_absen students table
            $table->unsignedBigInteger('student_id');

            $table->decimal('original_score', 5, 2)->default(0);
            $table->decimal('adjusted_score', 5, 2)->default(0);
            $table->decimal('kktp', 5, 2)->default(70);
            $table->decimal('max_score_cap', 5, 2)->nullable();

            $table->string('adjustment_mode', 32)->default('kktp_attendance');
            $table->unsignedInteger('attendance_hadir')->default(0);
            $table->decimal('attendance_avg', 6, 2)->default(0);
            $table->decimal('attendance_pct', 5, 2)->default(0);
            $table->decimal('formative_progress_pct', 5, 2)->default(0);
            $table->boolean('has_remedial')->default(false);

            $table->boolean('is_excluded')->default(false);
            $table->string('reason', 500)->nullable();
            $table->unsignedBigInteger('adjusted_by')->nullable();
            $table->timestamp('adjusted_at')->nullable();
            $table->timestamps();

            $table->unique(
                ['academic_year_id', 'semester_id', 'school_class_id', 'subject_id', 'student_id'],
                'lms_rapor_adj_ctx_unique'
            );
            $table->index(['school_class_id', 'subject_id'], 'lms_rapor_adj_class_subj_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('lms_rapor_adjustments');
    }
};
