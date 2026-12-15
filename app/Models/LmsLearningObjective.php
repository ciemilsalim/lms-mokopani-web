<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class LmsLearningObjective extends Model
{
    use HasFactory;

    protected $table = 'lms_learning_objectives';

    protected $fillable = [
        'subject_id',
        'school_class_id',
        'teacher_id',
        'academic_year_id',
        'semester_id',
        'code',
        'description',
        'order',
        'cp_id',
        'parent_id',
        'competence',
        'content',
        'formulation_method',
        'sequencing_method',
        'sequencing_notes',
        'time_allocation',
        'notes',
    ];

    public function schoolClass()
    {
        return $this->belongsTo(SchoolClass::class);
    }

    public function subject()
    {
        return $this->belongsTo(Subject::class);
    }

    public function teacher()
    {
        return $this->belongsTo(Teacher::class);
    }

    public function assignments()
    {
        return $this->hasMany(LmsAssignment::class, 'learning_objective_id');
    }

    public function capaianPembelajaran()
    {
        return $this->belongsTo(LmsCapaianPembelajaran::class, 'cp_id');
    }

    public function capaianPembelajarans()
    {
        return $this->belongsToMany(LmsCapaianPembelajaran::class, 'lms_tp_cp', 'tp_id', 'cp_id')->withTimestamps();
    }

    public function parent()
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function subObjectives()
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('order');
    }

    /**
     * Strip assessment-type prefixes (e.g. "Uji Kinerja:", "Tes Lisan Sumatif:")
     * to produce clean standard competency text for e-Rapor descriptions.
     */
    public static function cleanCompetencyText(?string $text): string
    {
        $cleaned = trim(preg_replace('/\s+/', ' ', strip_tags((string) $text)));
        $cleaned = preg_replace(
            '/^(uji\s+kinerja|tes\s+lisan(\s+sumatif)?|tes\s+tulis(\s+sumatif)?|tes\s+sumatif|penilaian\s+sumatif|penilaian\s+projek|penilaian\s+proyek|penilaian\s+praktik|asesmen\s+sumatif|sumatif(\s+tp[-\s]*[\d.]+)?|ulangan\s+harian|observasi|portofolio)\s*[:\-–]\s*/i',
            '',
            $cleaned
        );

        return rtrim(trim((string) $cleaned), '.');
    }

    public function getCleanCompetencyAttribute(): string
    {
        return self::cleanCompetencyText($this->description);
    }
}
