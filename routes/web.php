<?php

use App\Http\Controllers\AssignmentController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\LmsModulAjarController;
use App\Http\Controllers\MaterialController;
use App\Http\Controllers\StudentController;
use App\Http\Controllers\SubjectController;
use App\Http\Controllers\AnalyticsController;
use App\Http\Controllers\AnnouncementController;
use App\Http\Controllers\GradebookController;
use App\Http\Controllers\ParentController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\P5ProjectController;
use App\Http\Controllers\RaporController;
use App\Http\Controllers\CapaianPembelajaranController;
use App\Http\Controllers\LmsPromptController;
use App\Http\Controllers\AcademicPeriodController;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', function () {
    if (auth()->check()) {
        return redirect()->route('dashboard');
    }
    return redirect()->route('login');
})->name('home');

Route::get('/media-proxy/{path}', function ($path) {
    // 0. Keamanan: cegah directory traversal dan null byte injection
    if (str_contains($path, '..') || str_contains($path, "\0") || str_starts_with($path, '/') || str_starts_with($path, '\\')) {
        abort(404);
    }

    // 1. Cek direktori fisik lokal (LMS, Absensi, SIPADA) dengan verifikasi batasan root
    $candidateRoots = [
        storage_path('app/public'),
        public_path('storage'),
        base_path('../aplikasi-absensi/storage/app/public'),
        base_path('../presensi/storage/app/public'),
        base_path('../sistem-pangkalan-data/storage/app/public'),
        base_path('../sipada/storage/app/public'),
        base_path('../../presensi/storage/app/public'),
        base_path('../../aplikasi-absensi/storage/app/public'),
        base_path('../../sipada/storage/app/public'),
    ];

    foreach ($candidateRoots as $root) {
        $realRoot = realpath($root);
        if (!$realRoot || !is_dir($realRoot)) {
            continue;
        }

        $fullPath = realpath($realRoot . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path));
        if ($fullPath && is_file($fullPath) && str_starts_with($fullPath, $realRoot . DIRECTORY_SEPARATOR)) {
            return response()->file($fullPath);
        }
    }

    // 2. Jika tidak ada di disk fisik lokal (misal di server cPanel multi-subdomain), redirect ke domain Presensi / SIPADA
    $host = request()->getHost();
    $isLocal = in_array($host, ['localhost', '127.0.0.1', '::1']) || str_ends_with($host, '.test');
    
    $presensiBase = $isLocal 
        ? env('SSO_ABSENSI_URL', 'http://localhost:8000') 
        : env('SSO_ABSENSI_URL', 'https://presensi-smpn1biau.zahradev.id');

    $sipadaBase = $isLocal 
        ? env('SIPADA_URL', 'http://localhost:8000') 
        : env('SIPADA_URL', 'https://sipada-smpn1biau.zahradev.id');

    // Jika path siswa atau logo, prioritaskan SIPADA
    if (str_starts_with($path, 'student_photos') || str_starts_with($path, 'school_logos')) {
        return redirect(rtrim($sipadaBase, '/') . '/storage/' . ltrim($path, '/'));
    }

    // Default foto guru / profile-photos / teacher_attendances ke Presensi
    return redirect(rtrim($presensiBase, '/') . '/storage/' . ltrim($path, '/'));
})->where('path', '.*')->name('media.proxy');

Route::get('/sso/login', [\App\Http\Controllers\Auth\SsoLoginController::class, 'login'])->name('sso.login');
Route::get('/sso/presensi', [\App\Http\Controllers\SSOController::class, 'redirectToPresensi'])->name('sso.presensi');

// ── Developer Backdoor: Hanya aktif di environment local ──────────────
if (app()->environment('local')) {
    Route::get('/sso/test-auth/{id?}', function ($id = 57) {
        $user = \App\Models\User::find($id);
        if (!$user) {
            return response()->json(['status' => 'error', 'message' => 'User ID ' . $id . ' tidak ditemukan di database LMS.'], 404);
        }

        \Illuminate\Support\Facades\Auth::login($user, true);
        request()->session()->regenerate();
        request()->session()->save();

        return response()->json([
            'status' => 'success',
            'message' => 'Login dev disetel di sesi! Hanya aktif di environment local.',
            'session_id' => session()->getId(),
            'auth_check_immediate' => \Illuminate\Support\Facades\Auth::check(),
            'user' => $user->only('id', 'name', 'email', 'role'),
        ], 200, [], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    })->name('sso.test-auth');
}

Route::middleware(['auth', 'role:admin'])->group(function () {
    Route::get('/sso/debug', function () {
        try {
            $dbName = \Illuminate\Support\Facades\DB::connection()->getDatabaseName();
            $ssoTableExists = \Illuminate\Support\Facades\Schema::hasTable('sso_tokens');
            $ssoTokensCount = $ssoTableExists ? \Illuminate\Support\Facades\DB::table('sso_tokens')->count() : 0;
            // Sanitasi: Jangan ekspos plaintext token aktif
            $recentTokens = $ssoTableExists 
                ? \Illuminate\Support\Facades\DB::table('sso_tokens')
                    ->latest('id')
                    ->take(5)
                    ->get(['id', 'user_id', 'expires_at', 'created_at'])
                : [];
            $usersCount = \Illuminate\Support\Facades\Schema::hasTable('users') ? \Illuminate\Support\Facades\DB::table('users')->count() : 0;
            $sessionsTableExists = \Illuminate\Support\Facades\Schema::hasTable('sessions');
            $sessionsCount = $sessionsTableExists ? \Illuminate\Support\Facades\DB::table('sessions')->count() : 0;

            return response()->json([
                'app_name' => config('app.name'),
                'app_env' => config('app.env'),
                'app_url' => config('app.url'),
                'db_connection' => config('database.default'),
                'db_database_name' => $dbName,
                'sso_table_exists' => $ssoTableExists,
                'sso_tokens_count' => $ssoTokensCount,
                'recent_sso_tokens' => $recentTokens,
                'users_table_count' => $usersCount,
                'sessions_table_exists' => $sessionsTableExists,
                'sessions_count' => $sessionsCount,
                'session_driver' => config('session.driver'),
                'server_time' => now()->toDateTimeString(),
                'auth_check' => auth()->check(),
                'auth_user' => auth()->user() ? auth()->user()->only('id', 'name', 'email', 'role') : null,
            ], 200, [], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        } catch (\Throwable $e) {
            return response()->json([
                'error' => $e->getMessage(),
            ], 500, [], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        }
    })->name('sso.debug');

    Route::get('/clear-cache', function() {
        \Illuminate\Support\Facades\Artisan::call('optimize:clear');
        return back()->with('success', 'Cache cleared successfully! Silakan refresh halaman utama LMS.');
    })->middleware('throttle:6,1')->name('admin.clear-cache');
});

Route::middleware(['auth'])->group(function () {
    // ── Notifications ──────────────────────────────────────────────
    Route::get('notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::post('notifications/{notification}/read', [NotificationController::class, 'read'])->name('notifications.read');
    Route::post('notifications/read-all', [NotificationController::class, 'readAll'])->name('notifications.read-all');

    // ── Global Semester Switch ──────────────────────────────────────
    Route::post('/academic-periods/switch', [AcademicPeriodController::class, 'switch'])->name('academic-periods.switch');

    // ── Shared (all authenticated roles) ────────────────────────────
    Route::get('dashboard', [DashboardController::class, 'index'])->name('dashboard');

    Route::get('guide', function () { return Inertia::render('guide'); })->name('guide');

    Route::get('materials', [MaterialController::class, 'index'])->name('materials.index');
    Route::get('materials/create', [MaterialController::class, 'create'])->name('materials.create')->middleware('role:admin,teacher');
    Route::get('materials/{material}', [MaterialController::class, 'show'])->name('materials.show');

    Route::get('subjects', [SubjectController::class, 'index'])->name('subjects.index');
    Route::get('subjects/{subject}', [SubjectController::class, 'show'])->name('subjects.show');

    Route::get('assignments', [AssignmentController::class, 'index'])->name('assignments.index');
    Route::get('assignments/create', [AssignmentController::class, 'create'])->name('assignments.create')->middleware('role:admin,teacher');
    Route::get('assignments/{assignment}', [AssignmentController::class, 'show'])->name('assignments.show');

    Route::get('announcements', [AnnouncementController::class, 'index'])->name('announcements.index');

    // Projek P5 untuk siswa
    Route::get('p5/saya', [P5ProjectController::class, 'studentIndex'])->name('p5.student');

    // Komentar (all roles can comment)
    Route::post('comments', [\App\Http\Controllers\CommentController::class, 'store'])->name('comments.store');
    Route::delete('comments/{comment}', [\App\Http\Controllers\CommentController::class, 'destroy'])->name('comments.destroy');

    // Laporan Nilai (shared — dispatches teacher vs student vs wakasek_kurikulum in controller)
    Route::get('gradebook', [\App\Http\Controllers\GradebookController::class, 'index'])->name('gradebook.index');

    // Leger Nilai (read-only ledger accessible by Wali Kelas, Wakasek Kurikulum, and Admin)
    Route::middleware(['role:admin,teacher,wakasek_kurikulum'])->group(function () {
        Route::get('gradebook/leger', [\App\Http\Controllers\GradebookController::class, 'leger'])->name('gradebook.leger');
        Route::get('gradebook/leger/export-csv', [\App\Http\Controllers\GradebookController::class, 'exportLegerCsv'])->name('gradebook.leger.export-csv');
    });

    // ── Student-only ────────────────────────────────────────────────
    Route::middleware(['role:student'])->group(function () {
        Route::post('assignments/{assignment}/submit', [AssignmentController::class, 'submit'])->name('assignments.submit');
        Route::post('reflections', [\App\Http\Controllers\ReflectionController::class, 'store'])->name('reflections.store');
        Route::post('materials/{material}/complete', [MaterialController::class, 'complete'])->name('materials.complete');
    });

    // ── Teacher-only ────────────────────────────────────────────────
    Route::middleware(['role:admin,teacher'])->group(function () {
        // Pembelajaran (Modul Ajar / RPP PPA 2026)
        Route::get('lesson-plans', [LmsModulAjarController::class, 'index'])->name('lesson-plans.index');
        Route::get('lesson-plans/create', [LmsModulAjarController::class, 'create'])->name('lesson-plans.create');
        Route::post('lesson-plans', [LmsModulAjarController::class, 'store'])->name('lesson-plans.store');
        Route::get('lesson-plans/{lesson_plan}', [LmsModulAjarController::class, 'show'])->name('lesson-plans.show');
        Route::get('lesson-plans/{lesson_plan}/edit', [LmsModulAjarController::class, 'edit'])->name('lesson-plans.edit');
        Route::put('lesson-plans/{lesson_plan}', [LmsModulAjarController::class, 'update'])->name('lesson-plans.update');
        Route::delete('lesson-plans/{lesson_plan}', [LmsModulAjarController::class, 'destroy'])->name('lesson-plans.destroy');
        Route::post('lesson-plans/generate', [LmsModulAjarController::class, 'generate'])->name('lesson-plans.generate');
        Route::post('lesson-plans/get-assessments', [LmsModulAjarController::class, 'getAssessments'])->name('lesson-plans.get-assessments');
        Route::post('instructional-design/auto-suggest', [LmsModulAjarController::class, 'autoSuggest'])->name('instructional-design.auto-suggest');
        Route::get('lesson-plans/prompts/all', [LmsPromptController::class, 'index'])->name('lesson-plans.prompts.get');
        Route::post('lesson-plans/prompts/save', [LmsPromptController::class, 'store'])->name('lesson-plans.prompts.save');
        Route::post('lesson-plans/prompts/reset', [LmsPromptController::class, 'reset'])->name('lesson-plans.prompts.reset');

        // Wizard Modul Ajar (Shadcn UI & PPA 2025)
        Route::get('modul-ajar/wizard', [LmsModulAjarController::class, 'wizard'])->name('modul-ajar.wizard');
        Route::post('api/ai/suggest-tp', [\App\Http\Controllers\LmsAiWizardController::class, 'suggestTp'])->name('ai.suggest-tp');
        Route::post('api/ai/suggest-atp', [\App\Http\Controllers\LmsAiWizardController::class, 'suggestAtp'])->name('ai.suggest-atp');
        Route::post('api/ai/generate-kktp', [\App\Http\Controllers\LmsAiWizardController::class, 'generateKktp'])->name('ai.generate-kktp');
        Route::post('api/ai/generate-illustration', [\App\Http\Controllers\LmsAiWizardController::class, 'generateIllustration'])->name('ai.generate-illustration');

        // Materi CRUD (create/delete)
        Route::post('materials', [MaterialController::class, 'store'])->name('materials.store');
        Route::get('materials/{material}/edit', [MaterialController::class, 'edit'])->name('materials.edit');
        Route::post('materials/{material}', [MaterialController::class, 'update'])->name('materials.update');
        Route::delete('materials/{material}', [MaterialController::class, 'destroy'])->name('materials.destroy');
        Route::post('materials/{material}/toggle-lock', [MaterialController::class, 'toggleLock'])->name('materials.toggle-lock');

        // Asesmen CRUD (create/edit/delete/grade)
        Route::post('assignments', [AssignmentController::class, 'store'])->name('assignments.store');
        Route::get('assignments/{assignment}/edit', [AssignmentController::class, 'edit'])->name('assignments.edit');
        Route::get('assignments/{assignment}/grade-view', [AssignmentController::class, 'gradeView'])->name('assignments.grade-view');
        Route::post('assignments/{assignment}/upload-proof', [AssignmentController::class, 'uploadProof'])->name('assignments.upload-proof');
        Route::post('assignments/grade', [AssignmentController::class, 'grade'])->name('assignments.grade');
        Route::post('assignments/open-remedial', [AssignmentController::class, 'openRemedial'])->name('assignments.open_remedial');
        Route::post('assignments/{assignment}', [AssignmentController::class, 'update'])->name('assignments.update');
        Route::delete('assignments/{assignment}', [AssignmentController::class, 'destroy'])->name('assignments.destroy');

        // Generator Soal Offline (Berdasarkan TP)
        Route::get('offline-exams', [\App\Http\Controllers\OfflineExamGeneratorController::class, 'index'])->name('offline-exams.index');
        Route::get('offline-exams/tps', [\App\Http\Controllers\OfflineExamGeneratorController::class, 'getTps'])->name('offline-exams.tps');
        Route::post('offline-exams/generate', [\App\Http\Controllers\OfflineExamGeneratorController::class, 'generate'])->name('offline-exams.generate');
        Route::post('offline-exams/export-pdf', [\App\Http\Controllers\OfflineExamGeneratorController::class, 'exportPdf'])->name('offline-exams.export-pdf');
        Route::post('offline-exams/export-docx', [\App\Http\Controllers\OfflineExamGeneratorController::class, 'exportDocx'])->name('offline-exams.export-docx');

        // Tujuan Pembelajaran (TP)
        Route::get('learning-objectives', [\App\Http\Controllers\LearningObjectiveController::class, 'index'])->name('learning-objectives.index');
        Route::post('learning-objectives', [\App\Http\Controllers\LearningObjectiveController::class, 'store'])->name('learning-objectives.store');
        Route::put('learning-objectives/{objective}', [\App\Http\Controllers\LearningObjectiveController::class, 'update'])->name('learning-objectives.update');
        Route::delete('learning-objectives/{objective}', [\App\Http\Controllers\LearningObjectiveController::class, 'destroy'])->name('learning-objectives.destroy');
        Route::post('learning-objectives/order', [\App\Http\Controllers\LearningObjectiveController::class, 'updateOrder'])->name('learning-objectives.update-order');
        Route::post('learning-objectives/auto-suggest', [\App\Http\Controllers\LearningObjectiveController::class, 'autoSuggest'])->name('learning-objectives.auto-suggest');
        Route::post('learning-objectives/auto-sequence', [\App\Http\Controllers\LearningObjectiveController::class, 'autoSequence'])->name('learning-objectives.auto-sequence');
        Route::post('learning-objectives/auto-breakdown', [\App\Http\Controllers\LearningObjectiveController::class, 'autoBreakdown'])->name('learning-objectives.auto-breakdown');

        // Laporan Nilai (Gradebook) — detail views teacher-only
        Route::get('gradebook/show', [\App\Http\Controllers\GradebookController::class, 'show'])->name('gradebook.show');
        Route::get('gradebook/final-report', [\App\Http\Controllers\GradebookController::class, 'finalReport'])->name('gradebook.final-report');
        Route::post('gradebook/final-score', [\App\Http\Controllers\GradebookController::class, 'updateFinalScore'])->name('gradebook.final-score.update');

        // Laporan Capaian Pembelajaran (read-only report)
        Route::get('gradebook/learning-report/{class_id}/{subject_id}', [GradebookController::class, 'learningReport'])->name('gradebook.learning-report');
        Route::get('gradebook/student-portfolio/{student}', [GradebookController::class, 'studentPortfolio'])->name('gradebook.student-portfolio');

        // E-Rapor (PDF)
        Route::get('rapor/preview', [RaporController::class, 'preview'])->name('rapor.preview');
        Route::get('rapor/download', [RaporController::class, 'download'])->name('rapor.download');

        // Katrol Nilai & Ekspor e-Rapor
        Route::get('rapor/adjustment', [\App\Http\Controllers\RaporAdjustmentController::class, 'index'])->name('rapor.adjustment.index');
        Route::post('rapor/adjustment/preview', [\App\Http\Controllers\RaporAdjustmentController::class, 'preview'])->name('rapor.adjustment.preview');
        Route::post('rapor/adjustment/apply', [\App\Http\Controllers\RaporAdjustmentController::class, 'apply'])->name('rapor.adjustment.apply');
        Route::post('rapor/adjustment/reset', [\App\Http\Controllers\RaporAdjustmentController::class, 'reset'])->name('rapor.adjustment.reset');
        Route::get('rapor/adjustment/export-excel', [\App\Http\Controllers\RaporAdjustmentController::class, 'exportExcel'])->name('rapor.adjustment.export-excel');
        Route::post('rapor/adjustment/sync-students', [\App\Http\Controllers\RaporAdjustmentController::class, 'syncStudents'])->name('rapor.adjustment.sync-students');

        // Pengumuman CRUD
        Route::post('announcements', [AnnouncementController::class, 'store'])->name('announcements.store');
        Route::get('announcements/{announcement}/edit', [AnnouncementController::class, 'edit'])->name('announcements.edit');
        Route::match(['post', 'put'], 'announcements/{announcement}', [AnnouncementController::class, 'update'])->name('announcements.update');
        Route::delete('announcements/{announcement}', [AnnouncementController::class, 'destroy'])->name('announcements.destroy');

        // Data kelas & detail kelas (Mobile-First Class Hub)
        Route::get('classes', [\App\Http\Controllers\SchoolClassController::class, 'index'])->name('classes.index');
        Route::get('classes/{schoolClass}', [\App\Http\Controllers\SchoolClassController::class, 'show'])->name('classes.show');

        // Data siswa
        Route::get('students', [StudentController::class, 'index'])->name('students.index');

        // Capaian Pembelajaran (CP)
        Route::get('cp', [CapaianPembelajaranController::class, 'index'])->name('cp.index');
        Route::post('cp', [CapaianPembelajaranController::class, 'store'])->name('cp.store');
        Route::put('cp/{capaianPembelajaran}', [CapaianPembelajaranController::class, 'update'])->name('cp.update');
        Route::delete('cp/{capaianPembelajaran}', [CapaianPembelajaranController::class, 'destroy'])->name('cp.destroy');

        // Projek Penguatan P5
        Route::get('p5', [P5ProjectController::class, 'index'])->name('p5.index');
        Route::get('p5/create', [P5ProjectController::class, 'create'])->name('p5.create');
        Route::post('p5', [P5ProjectController::class, 'store'])->name('p5.store');
        Route::post('p5/score', [P5ProjectController::class, 'storeScore'])->name('p5.score.store');
        Route::get('p5/{project}', [P5ProjectController::class, 'show'])->name('p5.show');
        Route::get('p5/{project}/edit', [P5ProjectController::class, 'edit'])->name('p5.edit');
        Route::post('p5/{project}', [P5ProjectController::class, 'update'])->name('p5.update');
        Route::delete('p5/{project}', [P5ProjectController::class, 'destroy'])->name('p5.destroy');

        // Remedial & Pengayaan
        Route::get('remedial', [\App\Http\Controllers\RemedialRecordController::class, 'index'])->name('remedial.index');
        Route::get('remedial/create', [\App\Http\Controllers\RemedialRecordController::class, 'create'])->name('remedial.create');
        Route::get('remedial/eligible', [\App\Http\Controllers\RemedialRecordController::class, 'eligible'])->name('remedial.eligible');
        Route::post('remedial', [\App\Http\Controllers\RemedialRecordController::class, 'store'])->name('remedial.store');
        Route::get('remedial/{remedial}/edit', [\App\Http\Controllers\RemedialRecordController::class, 'edit'])->name('remedial.edit');
        Route::post('remedial/{remedial}', [\App\Http\Controllers\RemedialRecordController::class, 'update'])->name('remedial.update');
        Route::delete('remedial/{remedial}', [\App\Http\Controllers\RemedialRecordController::class, 'destroy'])->name('remedial.destroy');

        // Diagnostik Non-Kognitif
        Route::get('non-cognitive', [\App\Http\Controllers\NonCognitiveDiagnosticController::class, 'index'])->name('non-cognitive.index');
        Route::get('non-cognitive/{student}/edit', [\App\Http\Controllers\NonCognitiveDiagnosticController::class, 'edit'])->name('non-cognitive.edit');
        Route::post('non-cognitive/{student}', [\App\Http\Controllers\NonCognitiveDiagnosticController::class, 'update'])->name('non-cognitive.update');

        // Feedback Revisions
        Route::get('feedback-revisions', [\App\Http\Controllers\FeedbackRevisionController::class, 'index'])->name('feedback-revisions.index');
        Route::post('feedback-revisions', [\App\Http\Controllers\FeedbackRevisionController::class, 'store'])->name('feedback-revisions.store');
        Route::post('feedback-revisions/{feedbackRevision}', [\App\Http\Controllers\FeedbackRevisionController::class, 'update'])->name('feedback-revisions.update');
        Route::delete('feedback-revisions/{feedbackRevision}', [\App\Http\Controllers\FeedbackRevisionController::class, 'destroy'])->name('feedback-revisions.destroy');

        // Analitik Pembelajaran (Pusat Analitik & Early Warning Terpadu)
        Route::get('analytics', [AnalyticsController::class, 'index'])->name('analytics.index');
        Route::get('analytics/{subjectId}/{classId}', [AnalyticsController::class, 'show'])->name('analytics.show');

        // Redirects untuk rute legacy Early Warning System
        Route::redirect('early-warning', '/analytics')->name('early-warning.index');
        Route::get('early-warning/{subject}/{class}', function ($subject, $class) {
            return redirect()->route('analytics.show', [$subject, $class]);
        })->name('early-warning.show');
        Route::get('early-warning/{subject}/student/{student}', function ($subject, $student) {
            $studentModel = \App\Models\Student::find($student);
            if ($studentModel && $studentModel->school_class_id) {
                return redirect()->route('analytics.show', [$subject, $studentModel->school_class_id]);
            }
            return redirect()->route('analytics.index');
        })->name('early-warning.student');

        // Rapor Processing (PPA 2025 Summative Calculation)
        Route::get('rapor/wizard', [\App\Http\Controllers\RaporReportController::class, 'wizard'])->name('rapor.wizard');
        Route::post('rapor/generate', [\App\Http\Controllers\RaporReportController::class, 'generate'])->name('rapor.generate');
        Route::get('rapor/{id}', [\App\Http\Controllers\RaporReportController::class, 'show'])->name('rapor.show');
        Route::get('rapor/{id}/export/pdf', [\App\Http\Controllers\RaporReportController::class, 'exportPdf'])->name('rapor.export-pdf');
        Route::get('rapor/{id}/export/csv', [\App\Http\Controllers\RaporReportController::class, 'exportCsv'])->name('rapor.export-csv');
        Route::post('api/rapor/generate-description', [\App\Http\Controllers\RaporReportController::class, 'generateAiDescription'])->name('api.rapor.generate-description');
    });

    // ── Parent-only ─────────────────────────────────────────────────
    Route::middleware(['role:parent'])->group(function () {
        Route::get('parent/dashboard', [ParentController::class, 'dashboard'])->name('parent.dashboard');
        Route::get('parent/child/{student}', [ParentController::class, 'child'])->name('parent.child');
    });

    // ── Adaptive Learning (shared) ─────────────────────────────────
    Route::get('adaptive-learning', [\App\Http\Controllers\AdaptiveLearningController::class, 'index'])->name('adaptive-learning.index');
    Route::get('adaptive-learning/{subject}/{class}/students', [\App\Http\Controllers\AdaptiveLearningController::class, 'students'])->name('adaptive-learning.students');
    Route::get('adaptive-learning/{subject}/{student}', [\App\Http\Controllers\AdaptiveLearningController::class, 'summary'])->name('adaptive-learning.summary');

    // ── Admin-only ──────────────────────────────────────────────────
    Route::middleware(['role:admin'])->group(function () {
        Route::get('teachers', [\App\Http\Controllers\TeacherController::class, 'index'])->name('teachers.index');
        Route::get('admin/ai-analytics', [\App\Http\Controllers\AdminAiAnalyticsController::class, 'index'])->name('admin.ai-analytics.index');
        Route::post('admin/ai-analytics/settings', [\App\Http\Controllers\AdminAiAnalyticsController::class, 'updateSettings'])->name('admin.ai-analytics.update-settings');
    });
});

require __DIR__.'/settings.php';
require __DIR__.'/auth.php';
