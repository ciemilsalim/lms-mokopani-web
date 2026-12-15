<?php

namespace App\Services;

use App\Models\AcademicYear;
use App\Models\GradebookFinalScore;
use App\Models\LmsAssignment;
use App\Models\LmsMaterial;
use App\Models\LmsRaporAdjustment;
use App\Models\LmsReflection;
use App\Models\LmsRemedialRecord;
use App\Models\LmsStudentMaterial;
use App\Models\LmsSubmission;
use App\Models\Semester;
use App\Models\Student;
use App\Models\SubjectAttendance;
use App\Models\TeachingAssignment;
use Illuminate\Support\Facades\DB;

class RaporAdjustmentService
{
    public function __construct(
        protected RaporCalculationService $calculationService
    ) {}

    /**
     * Normalize NIS/NISN by stripping trailing "/0" or whitespace.
     */
    public static function cleanNis(?string $nis): string
    {
        $value = trim((string) $nis);
        if ($value === '' || $value === '-') {
            return '';
        }

        return preg_replace('/\/0+$/', '', $value);
    }

    /**
     * Gather cross-database LMS + Attendance evidence for a class & subject,
     * and run the selected Katrol Nilai simulation without persisting to DB.
     */
    public function preview(int $classId, int $subjectId, array $config = []): array
    {
        $activeYear = isset($config['academic_year_id'])
            ? AcademicYear::find($config['academic_year_id'])
            : AcademicYear::getActive();
        $activeSemester = isset($config['semester_id'])
            ? Semester::find($config['semester_id'])
            : Semester::getActive();

        $mode = $config['mode'] ?? 'kktp_attendance';
        $kktp = (float) ($config['kktp'] ?? get_kktp($subjectId));
        $maxScoreCap = isset($config['max_score_cap']) && $config['max_score_cap'] !== '' && (float) $config['max_score_cap'] > 0
            ? (float) $config['max_score_cap']
            : null;
        $excludeZero = array_key_exists('exclude_zero', $config) ? (bool) $config['exclude_zero'] : true;
        $attendanceRule = $config['attendance_rule'] ?? 'avg'; // 'avg' | 'pct'
        $minAttendancePct = (float) ($config['min_attendance_pct'] ?? 75);
        $minFormativePct = (float) ($config['min_formative_pct'] ?? 0);

        $weightSummative = (float) ($config['weight_summative'] ?? 0.60);
        $weightFormative = (float) ($config['weight_formative'] ?? 0.25);
        $weightAttendance = (float) ($config['weight_attendance'] ?? 0.15);

        $targetMin = (float) ($config['target_min'] ?? $kktp);
        $targetMax = (float) ($config['target_max'] ?? ($maxScoreCap ?? 95));

        // 1. Enrolled students
        $teachingAssignment = TeachingAssignment::where('subject_id', $subjectId)
            ->where('school_class_id', $classId)
            ->first();

        $students = $teachingAssignment
            ? $teachingAssignment->getEnrolledStudents()
            : Student::where('school_class_id', $classId)->orderBy('name', 'asc')->get();

        $studentIds = $students->pluck('id');

        // 2. LMS Assignments (summative + formative)
        $allAssignments = LmsAssignment::whereHas('schoolClasses', fn ($q) => $q->where('school_classes.id', $classId))
            ->where('subject_id', $subjectId)
            ->where('academic_year_id', $activeYear?->id)
            ->where('semester_id', $activeSemester?->id)
            ->get();

        $summativeAssignments = $allAssignments->where('assessment_type', 'summative')->values();
        $formativeAssignments = $allAssignments->where('assessment_type', 'formative')->values();

        $submissions = $allAssignments->isNotEmpty() && $studentIds->isNotEmpty()
            ? LmsSubmission::whereIn('assignment_id', $allAssignments->pluck('id'))
                ->whereIn('student_id', $studentIds)
                ->get()
            : collect();

        // 3. SAS / Final Scores
        $finalScores = GradebookFinalScore::where('subject_id', $subjectId)
            ->where('school_class_id', $classId)
            ->where('academic_year_id', $activeYear?->id)
            ->where('semester_id', $activeSemester?->id)
            ->get()
            ->keyBy('student_id');

        // 4. Materials & Reflections for formative progress
        $materialIds = LmsMaterial::where('subject_id', $subjectId)
            ->whereHas('schoolClasses', fn ($q) => $q->where('school_classes.id', $classId))
            ->where('academic_year_id', $activeYear?->id)
            ->where('semester_id', $activeSemester?->id)
            ->pluck('id');

        $completedMaterialsByStudent = $materialIds->isNotEmpty() && $studentIds->isNotEmpty()
            ? LmsStudentMaterial::whereIn('material_id', $materialIds)
                ->whereIn('student_id', $studentIds)
                ->whereNotNull('completed_at')
                ->get()
                ->groupBy('student_id')
            : collect();

        $reflectionsByStudent = $materialIds->isNotEmpty() && $studentIds->isNotEmpty()
            ? LmsReflection::whereIn('material_id', $materialIds)
                ->whereIn('student_id', $studentIds)
                ->get()
                ->groupBy('student_id')
            : collect();

        // 5. Remedial records
        $remedialsByStudent = $studentIds->isNotEmpty()
            ? LmsRemedialRecord::whereIn('student_id', $studentIds)
                ->where('subject_id', $subjectId)
                ->get()
                ->groupBy('student_id')
            : collect();

        // 6. Cross-DB Safe Subject Attendance (In-Memory Mapping)
        $attendancesQuery = SubjectAttendance::with(['schedule.teachingAssignment'])
            ->whereIn('student_id', $studentIds);

        if ($activeYear && $activeSemester) {
            $attendancesQuery->where(function ($q) use ($activeYear, $activeSemester) {
                $q->where(function ($sub) use ($activeYear, $activeSemester) {
                    $sub->where('academic_year_id', $activeYear->id)
                        ->where('semester_id', $activeSemester->id);
                })->orWhere(function ($sub) {
                    $sub->whereNull('academic_year_id')
                        ->whereNull('semester_id');
                });
            });
        } elseif ($activeYear) {
            $attendancesQuery->where(function ($q) use ($activeYear) {
                $q->where('academic_year_id', $activeYear->id)
                    ->orWhereNull('academic_year_id');
            });
        }

        $attendancesByStudent = $studentIds->isNotEmpty()
            ? $attendancesQuery->get()->groupBy('student_id')
            : collect();

        // 7. Existing saved adjustments
        $existingAdjustments = LmsRaporAdjustment::where('school_class_id', $classId)
            ->where('subject_id', $subjectId)
            ->where('academic_year_id', $activeYear?->id)
            ->where('semester_id', $activeSemester?->id)
            ->get()
            ->keyBy('student_id');

        $tps = $this->calculationService->getEvaluatedTpsForClass($subjectId, $classId, $activeYear, $activeSemester);
        $formativeIds = $formativeAssignments->pluck('id');
        $totalProcessItems = $formativeIds->count() + $materialIds->count();

        // First pass: collect raw metrics per student
        $rawStudents = $students->map(function ($student) use (
            $subjectId,
            $classId,
            $tps,
            $summativeAssignments,
            $formativeIds,
            $materialIds,
            $totalProcessItems,
            $submissions,
            $finalScores,
            $completedMaterialsByStudent,
            $reflectionsByStudent,
            $remedialsByStudent,
            $attendancesByStudent,
            $kktp
        ) {
            $calc = $this->calculationService->calculateStudentSubjectReport(
                $student->id,
                $subjectId,
                $tps,
                $summativeAssignments,
                $submissions,
                $finalScores->get($student->id)?->score,
                $kktp
            );

            $studentAttendances = $attendancesByStudent->get($student->id, collect())
                ->filter(function ($a) use ($subjectId, $classId) {
                    $ta = $a->schedule?->teachingAssignment;
                    return $ta && (int) $ta->subject_id === $subjectId && (int) $ta->school_class_id === $classId;
                });

            $hadir = $studentAttendances->filter(fn ($a) => in_array(strtolower(trim($a->status ?? '')), ['hadir', 'present', 'h']))->count();
            $sakit = $studentAttendances->filter(fn ($a) => in_array(strtolower(trim($a->status ?? '')), ['sakit', 'sick', 's']))->count();
            $izin = $studentAttendances->filter(fn ($a) => in_array(strtolower(trim($a->status ?? '')), ['izin', 'permit', 'dispensasi', 'i']))->count();
            $alpa = $studentAttendances->filter(fn ($a) => in_array(strtolower(trim($a->status ?? '')), ['alpa', 'alpha', 'absen', 'bolos', 'a']))->count();
            $totalMeetings = $studentAttendances->count();
            $attendancePct = $totalMeetings > 0 ? round(($hadir / $totalMeetings) * 100, 1) : 100.0;

            $formativeSubmittedCount = $formativeIds->isNotEmpty()
                ? $submissions->where('student_id', $student->id)
                    ->whereIn('assignment_id', $formativeIds)
                    ->filter(fn ($s) => $s->score !== null || $s->content || $s->file_path)
                    ->count()
                : 0;
            $completedMaterialsCount = $completedMaterialsByStudent->get($student->id, collect())->count();
            $reflectionCount = $reflectionsByStudent->get($student->id, collect())->count();

            $formativeProgressPct = $totalProcessItems > 0
                ? round((($formativeSubmittedCount + $completedMaterialsCount) / $totalProcessItems) * 100, 1)
                : ($reflectionCount > 0 ? 100.0 : 0.0);

            $hasRemedial = $remedialsByStudent->get($student->id, collect())->isNotEmpty();

            return [
                'student'                => $student,
                'calc'                   => $calc,
                'original_score'         => (float) $calc['final_score'],
                'hadir'                  => $hadir,
                'sakit'                  => $sakit,
                'izin'                   => $izin,
                'alpa'                   => $alpa,
                'total_meetings'         => $totalMeetings,
                'attendance_pct'         => $attendancePct,
                'formative_progress_pct' => min(100.0, $formativeProgressPct),
                'has_remedial'           => $hasRemedial,
            ];
        });

        $avgHadir = $rawStudents->isNotEmpty() ? round((float) $rawStudents->avg('hadir'), 2) : 0.0;
        $maxHadir = $rawStudents->isNotEmpty() ? (int) $rawStudents->max('hadir') : 0;

        // For Mode 3 (Min-Max Rescaling)
        $rescalingPool = $excludeZero
            ? $rawStudents->filter(fn ($r) => $r['original_score'] > 0)
            : $rawStudents;
        $xMin = $rescalingPool->isNotEmpty() ? (float) $rescalingPool->min('original_score') : 0.0;
        $xMax = $rescalingPool->isNotEmpty() ? (float) $rescalingPool->max('original_score') : 0.0;

        $weightSum = $weightSummative + $weightFormative + $weightAttendance;
        $wS = $weightSum > 0 ? $weightSummative / $weightSum : 0.6;
        $wF = $weightSum > 0 ? $weightFormative / $weightSum : 0.25;
        $wH = $weightSum > 0 ? $weightAttendance / $weightSum : 0.15;

        // Second pass: apply selected Katrol strategy
        $rows = $rawStudents->map(function ($item) use (
            $mode,
            $kktp,
            $maxScoreCap,
            $excludeZero,
            $attendanceRule,
            $minAttendancePct,
            $minFormativePct,
            $avgHadir,
            $wS,
            $wF,
            $wH,
            $xMin,
            $xMax,
            $targetMin,
            $targetMax,
            $existingAdjustments
        ) {
            $student = $item['student'];
            $orig = $item['original_score'];
            $hadir = $item['hadir'];
            $attPct = $item['attendance_pct'];
            $formPct = $item['formative_progress_pct'];

            $adjusted = $orig;
            $reason = 'Sesuai nilai asli';

            if ($orig == 0.0 && $excludeZero) {
                $adjusted = 0.0;
                $reason = 'Nilai 0 - Tidak Dikatrol Otomatis';
            } else {
                if ($mode === 'kktp_attendance') {
                    if ($orig < $kktp) {
                        $attendanceEligible = $attendanceRule === 'pct'
                            ? ($attPct >= $minAttendancePct)
                            : ($hadir >= $avgHadir);
                        $formativeEligible = $minFormativePct <= 0 || $formPct >= $minFormativePct;

                        if ($attendanceEligible && $formativeEligible) {
                            $adjusted = $kktp;
                            $reason = 'Dinaikkan ke KKTP (memenuhi syarat kehadiran/keaktifan)';
                        } else {
                            $adjusted = $orig;
                            $reason = 'Tetap di bawah KKTP (belum memenuhi syarat kehadiran/keaktifan)';
                        }
                    }
                } elseif ($mode === 'weighted_process') {
                    $weighted = round(($wS * $orig) + ($wF * $formPct) + ($wH * $attPct));
                    $adjusted = max($orig, $weighted);
                    if ($adjusted > $orig) {
                        $reason = 'Disesuaikan via pembobotan proses belajar';
                    }
                } elseif ($mode === 'minmax_rescaling') {
                    if ($xMax > $xMin) {
                        $scaled = round($targetMin + (($orig - $xMin) / ($xMax - $xMin)) * ($targetMax - $targetMin));
                    } else {
                        $scaled = $orig;
                    }
                    // Invariant: siswa >= KKTP tidak pernah diturunkan ke bawah nilai asli
                    $adjusted = $orig >= $kktp ? max($orig, $scaled) : $scaled;
                    if ($adjusted > $orig) {
                        $reason = 'Normalisasi proporsional (Min-Max)';
                    }
                }

                // Invariant: siswa >= KKTP tidak pernah diturunkan di bawah KKTP
                if ($orig >= $kktp && $adjusted < $kktp) {
                    $adjusted = $orig;
                }

                // Apply Max Score Cap (e.g. 100 -> 98)
                if ($maxScoreCap !== null && $adjusted > $maxScoreCap) {
                    $beforeCap = $adjusted;
                    $adjusted = $maxScoreCap;
                    $reason = "Dibatasi batas atas ({$beforeCap} -> {$maxScoreCap})";
                }
            }

            $saved = $existingAdjustments->get($student->id);

            return [
                'student_id'             => $student->id,
                'nis'                    => $student->nis ?? '-',
                'nisn'                   => self::cleanNis($student->nis),
                'name'                   => $student->name,
                'original_score'         => $orig,
                'adjusted_score'         => $adjusted,
                'diff'                   => round($adjusted - $orig, 2),
                'hadir'                  => $hadir,
                'sakit'                  => $item['sakit'],
                'izin'                   => $item['izin'],
                'alpa'                   => $item['alpa'],
                'total_meetings'         => $item['total_meetings'],
                'attendance_pct'         => $attPct,
                'formative_progress_pct' => $formPct,
                'has_remedial'           => $item['has_remedial'],
                'reason'                 => $reason,
                'is_excluded'            => $saved ? (bool) $saved->is_excluded : false,
                'saved_adjusted_score'   => $saved?->adjusted_score,
                'saved_mode'             => $saved?->adjustment_mode,
                'saved_reason'           => $saved?->reason,
                'tp_scores'              => $item['calc']['tp_scores'],
                'tp_average'             => $item['calc']['tp_average'],
                'sas_score'              => $item['calc']['sas_score'],
                'description'            => $item['calc']['description'],
                'highest_description'    => $item['calc']['highest_description'] ?? '',
                'lowest_description'     => $item['calc']['lowest_description'] ?? '',
                'optimal_tps'            => $item['calc']['optimal_tps'] ?? [],
                'needs_improvement_tps'  => $item['calc']['needs_improvement_tps'] ?? [],
            ];
        })->values();

        $raisedCount = $rows->filter(fn ($r) => $r['adjusted_score'] > $r['original_score'])->count();
        $cappedCount = $rows->filter(fn ($r) => $maxScoreCap !== null && $r['original_score'] > $maxScoreCap && $r['adjusted_score'] == $maxScoreCap)->count();
        $zeroOrBelowKktpCount = $rows->filter(fn ($r) => $r['adjusted_score'] < $kktp)->count();

        return [
            'context' => [
                'academic_year_id' => $activeYear?->id,
                'semester_id'      => $activeSemester?->id,
                'school_class_id'  => $classId,
                'subject_id'       => $subjectId,
                'mode'             => $mode,
                'kktp'             => $kktp,
                'max_score_cap'    => $maxScoreCap,
                'exclude_zero'     => $excludeZero,
            ],
            'stats' => [
                'total_students'          => $rows->count(),
                'avg_hadir'               => $avgHadir,
                'max_hadir'               => $maxHadir,
                'raised_count'            => $raisedCount,
                'capped_count'            => $cappedCount,
                'zero_or_below_kktp_count' => $zeroOrBelowKktpCount,
                'has_saved_adjustments'   => $existingAdjustments->isNotEmpty(),
            ],
            'rows' => $rows->all(),
        ];
    }

    /**
     * Persist adjustment simulation (with optional per-student manual overrides) inside a DB transaction.
     */
    public function apply(int $classId, int $subjectId, array $config, array $overrides, int $userId): array
    {
        $simulation = $this->preview($classId, $subjectId, $config);
        $ctx = $simulation['context'];
        $avgHadir = $simulation['stats']['avg_hadir'];
        $kktp = $ctx['kktp'];
        $maxScoreCap = $ctx['max_score_cap'];

        $overridesByStudent = collect($overrides)->keyBy('student_id');
        $now = now();

        DB::transaction(function () use ($simulation, $ctx, $avgHadir, $kktp, $maxScoreCap, $overridesByStudent, $userId, $now) {
            foreach ($simulation['rows'] as $row) {
                $studentId = $row['student_id'];
                $override = $overridesByStudent->get($studentId);

                $isExcluded = $override ? (bool) ($override['is_excluded'] ?? false) : false;
                $hasManualScore = $override && isset($override['manual_score']) && $override['manual_score'] !== '' && $override['manual_score'] !== null;

                $finalAdjusted = $row['adjusted_score'];
                $mode = $ctx['mode'];
                $reason = $row['reason'];

                if ($isExcluded) {
                    $finalAdjusted = $row['original_score'];
                    $reason = 'Dikecualikan oleh guru';
                } elseif ($hasManualScore) {
                    $finalAdjusted = (float) $override['manual_score'];
                    $mode = 'manual';
                    $reason = !empty($override['reason']) ? (string) $override['reason'] : 'Override manual oleh guru';
                }

                LmsRaporAdjustment::updateOrCreate(
                    [
                        'academic_year_id' => $ctx['academic_year_id'],
                        'semester_id'      => $ctx['semester_id'],
                        'school_class_id'  => $ctx['school_class_id'],
                        'subject_id'       => $ctx['subject_id'],
                        'student_id'       => $studentId,
                    ],
                    [
                        'original_score'         => $row['original_score'],
                        'adjusted_score'         => $finalAdjusted,
                        'kktp'                   => $kktp,
                        'max_score_cap'          => $maxScoreCap,
                        'adjustment_mode'        => $mode,
                        'attendance_hadir'       => $row['hadir'],
                        'attendance_avg'         => $avgHadir,
                        'attendance_pct'         => $row['attendance_pct'],
                        'formative_progress_pct' => $row['formative_progress_pct'],
                        'has_remedial'           => $row['has_remedial'],
                        'is_excluded'            => $isExcluded,
                        'reason'                 => $reason,
                        'adjusted_by'            => $userId,
                        'adjusted_at'            => $now,
                    ]
                );
            }
        });

        return $this->preview($classId, $subjectId, $config);
    }

    /**
     * Remove saved adjustments for the given class & subject in the active period.
     */
    public function reset(int $classId, int $subjectId, ?int $academicYearId = null, ?int $semesterId = null): int
    {
        $academicYearId = $academicYearId ?? AcademicYear::getActive()?->id;
        $semesterId = $semesterId ?? Semester::getActive()?->id;

        return LmsRaporAdjustment::where('school_class_id', $classId)
            ->where('subject_id', $subjectId)
            ->where('academic_year_id', $academicYearId)
            ->where('semester_id', $semesterId)
            ->delete();
    }
}
