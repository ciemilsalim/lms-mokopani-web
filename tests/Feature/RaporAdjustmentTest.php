<?php

namespace Tests\Feature;

use App\Models\AcademicYear;
use App\Models\GradebookFinalScore;
use App\Models\LmsAssignment;
use App\Models\LmsLearningObjective;
use App\Models\LmsSubmission;
use App\Models\Schedule;
use App\Models\SchoolClass;
use App\Models\Semester;
use App\Models\Student;
use App\Models\Subject;
use App\Models\SubjectAttendance;
use App\Models\Teacher;
use App\Models\TeachingAssignment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RaporAdjustmentTest extends TestCase
{
    use RefreshDatabase;

    protected User $teacherUser;
    protected Teacher $teacher;
    protected SchoolClass $schoolClass;
    protected Subject $subject;
    protected AcademicYear $year;
    protected Semester $semester;
    protected TeachingAssignment $teachingAssignment;
    protected Schedule $schedule;

    protected function setUp(): void
    {
        parent::setUp();

        $this->year = AcademicYear::create([
            'name'      => '2025/2026',
            'is_active' => true,
        ]);

        $this->semester = Semester::create([
            'academic_year_id' => $this->year->id,
            'name'             => 'Ganjil',
            'is_active'        => true,
        ]);

        $this->teacherUser = User::factory()->create(['role' => 'teacher']);
        $this->teacher = Teacher::create([
            'user_id' => $this->teacherUser->id,
            'name'    => 'Guru Bahasa Indonesia',
            'nip'     => '198001012010011001',
        ]);

        $this->schoolClass = SchoolClass::create(['name' => '9A']);
        $this->subject = Subject::create(['name' => 'Bahasa Indonesia', 'kktp' => 70]);

        $this->teachingAssignment = TeachingAssignment::create([
            'teacher_id'      => $this->teacher->id,
            'subject_id'      => $this->subject->id,
            'school_class_id' => $this->schoolClass->id,
        ]);

        $this->schedule = Schedule::create([
            'teaching_assignment_id' => $this->teachingAssignment->id,
            'day_of_week'            => 'Senin',
            'start_time'             => '07:30:00',
            'end_time'               => '09:00:00',
        ]);
    }

    protected function createStudentWithScores(string $name, string $nis, ?float $summativeScore, ?int $sasScore, int $hadirCount): Student
    {
        $user = User::factory()->create(['role' => 'student']);
        $student = Student::create([
            'user_id'         => $user->id,
            'name'            => $name,
            'nis'             => $nis,
            'unique_id'       => uniqid('stu_'),
            'school_class_id' => $this->schoolClass->id,
        ]);

        $tp = LmsLearningObjective::firstOrCreate(
            [
                'subject_id'       => $this->subject->id,
                'school_class_id'  => $this->schoolClass->id,
                'academic_year_id' => $this->year->id,
                'semester_id'      => $this->semester->id,
                'code'             => 'TP-1',
            ],
            [
                'teacher_id'  => $this->teacher->id,
                'description' => 'Memahami teks tanggapan kritis',
            ]
        );

        $assignment = LmsAssignment::first();
        if (!$assignment) {
            $assignment = LmsAssignment::create([
                'teacher_id'            => $this->teacher->id,
                'subject_id'            => $this->subject->id,
                'learning_objective_id' => $tp->id,
                'academic_year_id'      => $this->year->id,
                'semester_id'           => $this->semester->id,
                'title'                 => 'Sumatif TP 1',
                'description'           => 'Asesmen Sumatif TP 1',
                'assessment_type'       => 'summative',
                'max_points'            => 100,
            ]);
            $assignment->schoolClasses()->attach($this->schoolClass->id);
        }

        if ($summativeScore !== null) {
            LmsSubmission::create([
                'assignment_id' => $assignment->id,
                'student_id'    => $student->id,
                'score'         => $summativeScore,
                'submitted_at'  => now(),
            ]);
        }

        if ($sasScore !== null) {
            GradebookFinalScore::create([
                'student_id'       => $student->id,
                'subject_id'       => $this->subject->id,
                'school_class_id'  => $this->schoolClass->id,
                'academic_year_id' => $this->year->id,
                'semester_id'      => $this->semester->id,
                'score'            => $sasScore,
            ]);
        }

        for ($i = 0; $i < $hadirCount; $i++) {
            $att = new SubjectAttendance([
                'schedule_id'      => $this->schedule->id,
                'student_id'       => $student->id,
                'teacher_id'       => $this->teacher->id,
                'status'           => 'Hadir',
                'academic_year_id' => $this->year->id,
                'semester_id'      => $this->semester->id,
            ]);
            $att->created_at = now()->subDays($i + 1);
            $att->updated_at = now()->subDays($i + 1);
            $att->save();
        }

        return $student;
    }

    public function test_katrol_nilai_invariants_cap_100_to_98_exclude_zero_and_attendance_eligibility(): void
    {
        // Student 1: 100 -> capped to 98
        $s100 = $this->createStudentWithScores('Siswa Sempurna', '0011223344/0', 100, 100, 10);
        // Student 2: 0 -> excluded from auto-katrol
        $sZero = $this->createStudentWithScores('Adelia M. Souno', '0011223345/0', 0, 0, 10);
        // Student 3: 55, hadir 10 (>= avg) -> raised to 70
        $sRaised = $this->createStudentWithScores('Siswa Rajin', '0011223346/0', 55, 55, 10);
        // Student 4: 55, hadir 2 (< avg) -> stays 55
        $sLowAtt = $this->createStudentWithScores('Siswa Jarang Hadir', '0011223347/0', 55, 55, 2);
        // Student 5: 85 -> never lowered to 70
        $sHigh = $this->createStudentWithScores('Siswa Tuntas', '0011223348/0', 85, 85, 10);

        $response = $this->actingAs($this->teacherUser)->postJson(route('rapor.adjustment.preview'), [
            'class_id'        => $this->schoolClass->id,
            'subject_id'      => $this->subject->id,
            'mode'            => 'kktp_attendance',
            'kktp'            => 70,
            'max_score_cap'   => 98,
            'exclude_zero'    => true,
            'attendance_rule' => 'avg',
        ]);

        $response->assertOk();
        $rows = collect($response->json('rows'))->keyBy('student_id');

        $this->assertEquals(98, $rows[$s100->id]['adjusted_score']);
        $this->assertEquals(0, $rows[$sZero->id]['adjusted_score']);
        $this->assertStringContainsString('Nilai 0', $rows[$sZero->id]['reason']);
        $this->assertStringContainsString('Perlu pendampingan/peningkatan', $rows[$sZero->id]['description']);
        $this->assertEquals(70, $rows[$sRaised->id]['adjusted_score']);
        $this->assertEquals(55, $rows[$sLowAtt->id]['adjusted_score']);
        $this->assertEquals(85, $rows[$sHigh->id]['adjusted_score']);
        // NISN cleaned without /0
        $this->assertSame('0011223344', $rows[$s100->id]['nisn']);
    }

    public function test_apply_and_reset_katrol_nilai_updates_rapor_final_score(): void
    {
        $sRaised = $this->createStudentWithScores('Siswa Rajin', '0011223346', 55, 55, 10);

        $applyRes = $this->actingAs($this->teacherUser)->postJson(route('rapor.adjustment.apply'), [
            'class_id'      => $this->schoolClass->id,
            'subject_id'    => $this->subject->id,
            'mode'          => 'kktp_attendance',
            'kktp'          => 70,
            'max_score_cap' => 98,
            'exclude_zero'  => true,
        ]);

        $applyRes->assertOk();
        $this->assertDatabaseHas('lms_rapor_adjustments', [
            'student_id'     => $sRaised->id,
            'original_score' => 55,
            'adjusted_score' => 70,
        ]);

        $resetRes = $this->actingAs($this->teacherUser)->postJson(route('rapor.adjustment.reset'), [
            'class_id'   => $this->schoolClass->id,
            'subject_id' => $this->subject->id,
        ]);

        $resetRes->assertOk();
        $this->assertDatabaseMissing('lms_rapor_adjustments', [
            'student_id' => $sRaised->id,
        ]);
    }

    public function test_guest_and_unauthorized_teacher_cannot_access_katrol_endpoints(): void
    {
        $this->get(route('rapor.adjustment.index'))->assertRedirect();

        $otherTeacherUser = User::factory()->create(['role' => 'teacher']);
        Teacher::create(['user_id' => $otherTeacherUser->id, 'name' => 'Guru Lain', 'nip' => '123456']);

        $this->actingAs($otherTeacherUser)->postJson(route('rapor.adjustment.preview'), [
            'class_id'   => $this->schoolClass->id,
            'subject_id' => $this->subject->id,
        ])->assertForbidden();

        $this->actingAs($this->teacherUser)->postJson(route('rapor.adjustment.preview'), [
            'class_id' => $this->schoolClass->id,
        ])->assertStatus(422);
    }

    public function test_can_export_6_sheet_erapor_excel_workbook(): void
    {
        $this->createStudentWithScores('Siswa Uji', '0099887766/0', 100, 100, 8);

        $res = $this->actingAs($this->teacherUser)->get(route('rapor.adjustment.export-excel', [
            'class_id'      => $this->schoolClass->id,
            'subject_id'    => $this->subject->id,
            'kktp'          => 70,
            'max_score_cap' => 98,
        ]));

        $res->assertOk();
        $this->assertStringContainsString(
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            (string) $res->headers->get('content-type')
        );
    }

    public function test_rapor_preview_avoids_n_plus_one_and_cross_db_sql_joins(): void
    {
        for ($i = 1; $i <= 10; $i++) {
            $this->createStudentWithScores("Siswa {$i}", "00100{$i}/0", 75, 80, 5);
        }

        DB::enableQueryLog();
        $res = $this->actingAs($this->teacherUser)->get(route('rapor.preview', [
            'class_id'   => $this->schoolClass->id,
            'subject_id' => $this->subject->id,
        ]));
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $res->assertOk();
        // Ensure total queries remain bounded (no N+1 per student/attendance) and no cross-DB join to db_absen
        $this->assertLessThan(50, count($queries));
        foreach ($queries as $q) {
            $this->assertStringNotContainsString('db_absen.', $q['query']);
        }
    }

    public function test_total_sumatif_averages_per_tp_first_then_averages_across_tps_in_gradebook_and_rapor(): void
    {
        $user = User::factory()->create(['role' => 'student']);
        $student = Student::create([
            'user_id'         => $user->id,
            'name'            => 'Siswa Multi TP',
            'nis'             => '0055667788',
            'unique_id'       => uniqid('stu_'),
            'school_class_id' => $this->schoolClass->id,
        ]);

        $tp31 = LmsLearningObjective::create([
            'subject_id'       => $this->subject->id,
            'school_class_id'  => $this->schoolClass->id,
            'teacher_id'       => $this->teacher->id,
            'academic_year_id' => $this->year->id,
            'semester_id'      => $this->semester->id,
            'code'             => 'TP 3.1',
            'description'      => 'Memahami konsep dasar',
            'order'            => 1,
        ]);

        $tp32 = LmsLearningObjective::create([
            'subject_id'       => $this->subject->id,
            'school_class_id'  => $this->schoolClass->id,
            'teacher_id'       => $this->teacher->id,
            'academic_year_id' => $this->year->id,
            'semester_id'      => $this->semester->id,
            'code'             => 'TP 3.2',
            'description'      => 'Menerapkan proyek lanjutan',
            'order'            => 2,
        ]);

        $asm31 = LmsAssignment::create([
            'teacher_id'            => $this->teacher->id,
            'subject_id'            => $this->subject->id,
            'learning_objective_id' => $tp31->id,
            'academic_year_id'      => $this->year->id,
            'semester_id'           => $this->semester->id,
            'title'                 => 'TP 3.1 Tes Tulis',
            'description'           => 'Tes Tulis TP 3.1',
            'assessment_type'       => 'summative',
            'max_points'            => 100,
        ]);
        $asm31->schoolClasses()->attach($this->schoolClass->id);

        $asm32a = LmsAssignment::create([
            'teacher_id'            => $this->teacher->id,
            'subject_id'            => $this->subject->id,
            'learning_objective_id' => $tp32->id,
            'academic_year_id'      => $this->year->id,
            'semester_id'           => $this->semester->id,
            'title'                 => 'TP 3.2 Tes Lisan Sumatif',
            'description'           => 'Tes Lisan TP 3.2',
            'assessment_type'       => 'summative',
            'max_points'            => 100,
        ]);
        $asm32a->schoolClasses()->attach($this->schoolClass->id);

        $asm32b = LmsAssignment::create([
            'teacher_id'            => $this->teacher->id,
            'subject_id'            => $this->subject->id,
            'learning_objective_id' => $tp32->id,
            'academic_year_id'      => $this->year->id,
            'semester_id'           => $this->semester->id,
            'title'                 => 'TP 3.2 Penilaian Projek',
            'description'           => 'Penilaian Projek TP 3.2',
            'assessment_type'       => 'summative',
            'max_points'            => 100,
        ]);
        $asm32b->schoolClasses()->attach($this->schoolClass->id);

        LmsSubmission::create([
            'assignment_id' => $asm31->id,
            'student_id'    => $student->id,
            'score'         => 60,
            'submitted_at'  => now(),
        ]);
        LmsSubmission::create([
            'assignment_id' => $asm32a->id,
            'student_id'    => $student->id,
            'score'         => 80,
            'submitted_at'  => now(),
        ]);
        LmsSubmission::create([
            'assignment_id' => $asm32b->id,
            'student_id'    => $student->id,
            'score'         => 100,
            'submitted_at'  => now(),
        ]);

        $service = app(\App\Services\RaporCalculationService::class);
        $tps = $service->getEvaluatedTpsForClass($this->subject->id, $this->schoolClass->id, $this->year, $this->semester);
        $assignments = LmsAssignment::where('subject_id', $this->subject->id)->where('assessment_type', 'summative')->get();
        $submissions = LmsSubmission::where('student_id', $student->id)->get();

        // TP 3.1 = 60, TP 3.2 = (80 + 100)/2 = 90 => Total Sumatif = (60 + 90)/2 = 75 (NOT (60+80+100)/3 = 80)
        $calc = $service->calculateStudentSubjectReport($student->id, $this->subject->id, $tps, $assignments, $submissions, null, 70);
        $this->assertEquals(75.0, $calc['tp_average']);
        $this->assertEquals(75, $calc['final_score']);

        // Also check when 1 assignment in TP 3.2 is unsubmitted (counts as 0):
        // TP 3.1 = 60, TP 3.2 = (80 + 0)/2 = 40 => Total Sumatif = (60 + 40)/2 = 50
        LmsSubmission::where('assignment_id', $asm32b->id)->where('student_id', $student->id)->delete();
        $submissionsAfterDelete = LmsSubmission::where('student_id', $student->id)->get();
        $calcMissing = $service->calculateStudentSubjectReport($student->id, $this->subject->id, $tps, $assignments, $submissionsAfterDelete, null, 70);
        $this->assertEquals(50.0, $calcMissing['tp_average']);
        $this->assertEquals(50, $calcMissing['final_score']);
    }
}
