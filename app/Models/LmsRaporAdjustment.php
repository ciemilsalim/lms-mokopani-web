<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class LmsRaporAdjustment extends Model
{
    use HasFactory;

    protected $table = 'lms_rapor_adjustments';

    protected $fillable = [
        'academic_year_id',
        'semester_id',
        'school_class_id',
        'subject_id',
        'student_id',
        'original_score',
        'adjusted_score',
        'kktp',
        'max_score_cap',
        'adjustment_mode',
        'attendance_hadir',
        'attendance_avg',
        'attendance_pct',
        'formative_progress_pct',
        'has_remedial',
        'is_excluded',
        'reason',
        'adjusted_by',
        'adjusted_at',
    ];

    protected $casts = [
        'original_score'         => 'float',
        'adjusted_score'         => 'float',
        'kktp'                   => 'float',
        'max_score_cap'          => 'float',
        'attendance_hadir'       => 'integer',
        'attendance_avg'         => 'float',
        'attendance_pct'         => 'float',
        'formative_progress_pct' => 'float',
        'has_remedial'           => 'boolean',
        'is_excluded'            => 'boolean',
        'adjusted_at'            => 'datetime',
    ];

    public function student()
    {
        return $this->belongsTo(Student::class);
    }

    public function subject()
    {
        return $this->belongsTo(Subject::class);
    }

    public function schoolClass()
    {
        return $this->belongsTo(SchoolClass::class);
    }

    public function academicYear()
    {
        return $this->belongsTo(AcademicYear::class);
    }

    public function semester()
    {
        return $this->belongsTo(Semester::class);
    }

    public function adjustedBy()
    {
        return $this->belongsTo(User::class, 'adjusted_by');
    }
}
