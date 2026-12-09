<?php

namespace Tests\Feature;

use App\Models\AcademicYear;
use App\Models\LmsCapaianPembelajaran;
use App\Models\LmsLearningObjective;
use App\Models\SchoolClass;
use App\Models\Semester;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class LearningObjectiveStoreTest extends TestCase
{
    use RefreshDatabase;

    protected AcademicYear $academicYear;
    protected Semester $semester;

    protected function setUp(): void
    {
        parent::setUp();

        config(['database.connections.mysql_absensi' => config('database.connections.sqlite')]);
        DB::purge('mysql_absensi');
        DB::connection('mysql_absensi')->setPdo(DB::connection('sqlite')->getPdo());

        $this->academicYear = AcademicYear::create([
            'name'      => '2026/2027',
            'is_active' => true,
        ]);
        $this->semester = Semester::create([
            'academic_year_id' => $this->academicYear->id,
            'name'             => 'Ganjil',
            'semester'         => '1',
            'is_active'        => true,
        ]);
    }

    protected function createTeacherWithUser(string $name = 'Guru Mapel'): array
    {
        $user = User::factory()->create(['role' => 'teacher', 'name' => $name]);
        $teacher = Teacher::create([
            'user_id' => $user->id,
            'name'    => $name,
            'nip'     => '19850101' . rand(1000, 9999),
        ]);

        return [$user, $teacher];
    }

    public function test_teacher_can_publish_learning_objective_without_school_class_id(): void
    {
        [$user, $teacher] = $this->createTeacherWithUser();
        $subject = Subject::create(['name' => 'Bahasa Indonesia', 'code' => 'BIND']);
        $cp = LmsCapaianPembelajaran::create([
            'subject_id' => $subject->id,
            'fase'       => 'E',
            'elemen'     => 'Menyimak',
            'deskripsi'  => 'Peserta didik mampu mengevaluasi informasi.',
        ]);

        // Ensure school_classes is empty (no id=1 exists)
        $this->assertSame(0, SchoolClass::count());

        $response = $this->actingAs($user)->post(route('learning-objectives.store'), [
            'subject_id'         => $subject->id,
            'school_class_id'    => null,
            'cp_id'              => $cp->id,
            'cp_ids'             => [],
            'description'        => 'Peserta didik mampu mengevaluasi gagasan utama teks.',
            'formulation_method' => 'direct',
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('success');

        $this->assertDatabaseHas('lms_learning_objectives', [
            'teacher_id'         => $teacher->id,
            'subject_id'         => $subject->id,
            'school_class_id'    => null,
            'cp_id'              => $cp->id,
            'description'        => 'Peserta didik mampu mengevaluasi gagasan utama teks.',
            'formulation_method' => 'direct',
            'code'               => 'TP-1',
        ]);
    }

    public function test_teacher_can_publish_cross_element_and_batch_sub_tp_without_school_class_id(): void
    {
        [$user, $teacher] = $this->createTeacherWithUser();
        $subject = Subject::create(['name' => 'Matematika', 'code' => 'MTK']);
        $cp1 = LmsCapaianPembelajaran::create([
            'subject_id' => $subject->id,
            'fase'       => 'E',
            'elemen'     => 'Bilangan',
            'deskripsi'  => 'Memahami bilangan berpangkat.',
        ]);
        $cp2 = LmsCapaianPembelajaran::create([
            'subject_id' => $subject->id,
            'fase'       => 'E',
            'elemen'     => 'Aljabar',
            'deskripsi'  => 'Menyelesaikan sistem persamaan.',
        ]);

        $response = $this->actingAs($user)->post(route('learning-objectives.store'), [
            'subject_id'         => $subject->id,
            'cp_ids'             => [$cp1->id, $cp2->id],
            'description'        => 'Mengintegrasikan bilangan berpangkat dalam sistem persamaan.',
            'formulation_method' => 'cross_element',
        ]);

        $response->assertRedirect();
        $response->assertSessionHasNoErrors();

        $parentTp = LmsLearningObjective::where('teacher_id', $teacher->id)->firstOrFail();
        $this->assertCount(2, $parentTp->capaianPembelajarans);

        $batchResponse = $this->actingAs($user)->post(route('learning-objectives.store'), [
            'is_batch'        => true,
            'subject_id'      => $subject->id,
            'school_class_id' => null,
            'parent_id'       => $parentTp->id,
            'cp_ids'          => [$cp1->id, $cp2->id],
            'sub_tps'         => [
                [
                    'code'               => 'TP-1.1',
                    'description'        => 'Mengidentifikasi sifat eksponen.',
                    'formulation_method' => 'direct',
                ],
            ],
        ]);

        $batchResponse->assertRedirect();
        $batchResponse->assertSessionHasNoErrors();

        $this->assertDatabaseHas('lms_learning_objectives', [
            'parent_id'   => $parentTp->id,
            'code'        => 'TP-1.1',
            'description' => 'Mengidentifikasi sifat eksponen.',
        ]);
    }

    public function test_teacher_can_update_learning_objective_without_school_class_id(): void
    {
        [$user, $teacher] = $this->createTeacherWithUser();
        $subject = Subject::create(['name' => 'Fisika', 'code' => 'FIS']);
        $objective = LmsLearningObjective::create([
            'teacher_id'         => $teacher->id,
            'subject_id'         => $subject->id,
            'school_class_id'    => null,
            'code'               => 'TP-1',
            'description'        => 'Rumusan awal.',
            'formulation_method' => 'direct',
            'academic_year_id'   => $this->academicYear->id,
            'semester_id'        => $this->semester->id,
        ]);

        $response = $this->actingAs($user)->put(route('learning-objectives.update', $objective), [
            'subject_id'         => $subject->id,
            'school_class_id'    => null,
            'code'               => 'TP-1',
            'description'        => 'Rumusan diperbarui.',
            'formulation_method' => 'analysis',
            'competence'         => 'Menganalisis',
            'content'            => 'Gerak lurus',
        ]);

        $response->assertRedirect();
        $response->assertSessionHasNoErrors();
        $this->assertDatabaseHas('lms_learning_objectives', [
            'id'                 => $objective->id,
            'description'        => 'Rumusan diperbarui.',
            'formulation_method' => 'analysis',
        ]);
    }

    public function test_guest_and_unauthorized_users_cannot_store_learning_objective(): void
    {
        $subject = Subject::create(['name' => 'Biologi', 'code' => 'BIO']);

        // Guest redirected to login
        $guestResponse = $this->post(route('learning-objectives.store'), [
            'subject_id'         => $subject->id,
            'description'        => 'TP Guest',
            'formulation_method' => 'direct',
        ]);
        $guestResponse->assertRedirect(route('login'));

        // Student forbidden (403)
        $studentUser = User::factory()->create(['role' => 'student']);
        $studentResponse = $this->actingAs($studentUser)->postJson(route('learning-objectives.store'), [
            'subject_id'         => $subject->id,
            'description'        => 'TP Student',
            'formulation_method' => 'direct',
        ]);
        $studentResponse->assertStatus(403);

        // Teacher role without Teacher profile forbidden (403)
        $orphanTeacherUser = User::factory()->create(['role' => 'teacher']);
        $orphanResponse = $this->actingAs($orphanTeacherUser)->postJson(route('learning-objectives.store'), [
            'subject_id'         => $subject->id,
            'description'        => 'TP Orphan',
            'formulation_method' => 'direct',
        ]);
        $orphanResponse->assertStatus(403);

        // Invalid payload returns 422
        [$teacherUser] = $this->createTeacherWithUser();
        $invalidResponse = $this->actingAs($teacherUser)->postJson(route('learning-objectives.store'), [
            'subject_id'         => '',
            'description'        => '',
            'formulation_method' => 'invalid_method',
        ]);
        $invalidResponse->assertStatus(422)
            ->assertJsonValidationErrors(['subject_id', 'description', 'formulation_method']);
    }
}
