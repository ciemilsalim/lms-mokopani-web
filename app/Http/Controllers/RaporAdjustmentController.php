<?php

namespace App\Http\Controllers;

use App\Exports\ERaporRecapExport;
use App\Models\AcademicYear;
use App\Models\SchoolClass;
use App\Models\Semester;
use App\Models\Student;
use App\Models\Subject;
use App\Models\TeachingAssignment;
use App\Services\RaporAdjustmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use PhpOffice\PhpSpreadsheet\IOFactory;

class RaporAdjustmentController extends Controller
{
    public function __construct(
        protected RaporAdjustmentService $adjustmentService
    ) {}

    /**
     * Authorize that a non-admin teacher teaches the given class & subject.
     */
    protected function authorizeClassSubject(int $classId, int $subjectId): void
    {
        $user = Auth::user();
        if ($user->role === 'admin') {
            return;
        }

        $teacher = $user->teacher;
        if (!$teacher) {
            abort(403, 'Akses ditolak.');
        }

        $isAssigned = TeachingAssignment::where('teacher_id', $teacher->id)
            ->where('subject_id', $subjectId)
            ->where('school_class_id', $classId)
            ->exists();

        if (!$isAssigned) {
            abort(403, 'Anda tidak memiliki penugasan mengajar untuk mata pelajaran dan kelas ini.');
        }
    }

    /**
     * Display the Katrol Nilai simulation page.
     */
    public function index(Request $request)
    {
        $user = Auth::user();
        $teacher = $user->teacher;
        $activeYear = AcademicYear::getActive();
        $activeSemester = Semester::getActive();

        $taQuery = TeachingAssignment::with(['schoolClass', 'subject']);
        if ($user->role !== 'admin' && $teacher) {
            $taQuery->where('teacher_id', $teacher->id);
        }

        $assignments = $taQuery->get()
            ->filter(fn ($ta) => $ta->schoolClass && $ta->subject)
            ->unique(fn ($ta) => $ta->school_class_id . '_' . $ta->subject_id)
            ->values();

        $classOptions = $assignments->pluck('schoolClass')->unique('id')->sortBy('name')->values()
            ->map(fn ($c) => ['id' => $c->id, 'name' => $c->name]);
        $subjectOptions = $assignments->pluck('subject')->unique('id')->sortBy('name')->values()
            ->map(fn ($s) => ['id' => $s->id, 'name' => $s->name, 'kktp' => $s->kktp ?? get_kktp($s->id)]);
        $assignmentPairs = $assignments->map(fn ($ta) => [
            'class_id'   => $ta->school_class_id,
            'subject_id' => $ta->subject_id,
        ])->values();

        $selectedClassId = $request->integer('class_id') ?: ($assignments->first()?->school_class_id ?? 0);
        $selectedSubjectId = $request->integer('subject_id') ?: ($assignments->first()?->subject_id ?? 0);

        $initialSimulation = null;
        if ($selectedClassId && $selectedSubjectId) {
            $this->authorizeClassSubject($selectedClassId, $selectedSubjectId);
            $initialSimulation = $this->adjustmentService->preview($selectedClassId, $selectedSubjectId, [
                'kktp'          => get_kktp($selectedSubjectId),
                'max_score_cap' => 98,
                'exclude_zero'  => true,
            ]);
        }

        return Inertia::render('rapor/adjustment', [
            'classes'            => $classOptions,
            'subjects'           => $subjectOptions,
            'assignment_pairs'   => $assignmentPairs,
            'selected_class_id'  => $selectedClassId ?: null,
            'selected_subject_id' => $selectedSubjectId ?: null,
            'period'             => ($activeYear?->name ?? '') . ($activeSemester ? ' - ' . $activeSemester->name : ''),
            'initial_simulation' => $initialSimulation,
        ]);
    }

    /**
     * Simulate Katrol Nilai without persisting to DB.
     */
    public function preview(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'class_id'            => ['required', 'integer', 'exists:school_classes,id'],
            'subject_id'          => ['required', 'integer', 'exists:subjects,id'],
            'mode'                => ['nullable', 'in:kktp_attendance,weighted_process,minmax_rescaling'],
            'kktp'                => ['nullable', 'numeric', 'min:0', 'max:100'],
            'max_score_cap'       => ['nullable', 'numeric', 'min:1', 'max:100'],
            'exclude_zero'        => ['nullable', 'boolean'],
            'attendance_rule'     => ['nullable', 'in:avg,pct'],
            'min_attendance_pct'  => ['nullable', 'numeric', 'min:0', 'max:100'],
            'min_formative_pct'   => ['nullable', 'numeric', 'min:0', 'max:100'],
            'weight_summative'    => ['nullable', 'numeric', 'min:0', 'max:1'],
            'weight_formative'    => ['nullable', 'numeric', 'min:0', 'max:1'],
            'weight_attendance'   => ['nullable', 'numeric', 'min:0', 'max:1'],
            'target_min'          => ['nullable', 'numeric', 'min:0', 'max:100'],
            'target_max'          => ['nullable', 'numeric', 'min:0', 'max:100'],
        ]);

        $this->authorizeClassSubject((int) $validated['class_id'], (int) $validated['subject_id']);

        $result = $this->adjustmentService->preview(
            (int) $validated['class_id'],
            (int) $validated['subject_id'],
            $validated
        );

        return response()->json($result);
    }

    /**
     * Persist Katrol Nilai adjustments (and optional per-student manual overrides).
     */
    public function apply(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'class_id'                => ['required', 'integer', 'exists:school_classes,id'],
            'subject_id'              => ['required', 'integer', 'exists:subjects,id'],
            'mode'                    => ['nullable', 'in:kktp_attendance,weighted_process,minmax_rescaling'],
            'kktp'                    => ['nullable', 'numeric', 'min:0', 'max:100'],
            'max_score_cap'           => ['nullable', 'numeric', 'min:1', 'max:100'],
            'exclude_zero'            => ['nullable', 'boolean'],
            'attendance_rule'         => ['nullable', 'in:avg,pct'],
            'min_attendance_pct'      => ['nullable', 'numeric', 'min:0', 'max:100'],
            'min_formative_pct'       => ['nullable', 'numeric', 'min:0', 'max:100'],
            'weight_summative'        => ['nullable', 'numeric', 'min:0', 'max:1'],
            'weight_formative'        => ['nullable', 'numeric', 'min:0', 'max:1'],
            'weight_attendance'       => ['nullable', 'numeric', 'min:0', 'max:1'],
            'target_min'              => ['nullable', 'numeric', 'min:0', 'max:100'],
            'target_max'              => ['nullable', 'numeric', 'min:0', 'max:100'],
            'overrides'               => ['nullable', 'array'],
            'overrides.*.student_id'  => ['required', 'integer'],
            'overrides.*.manual_score' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'overrides.*.is_excluded' => ['nullable', 'boolean'],
            'overrides.*.reason'      => ['nullable', 'string', 'max:500'],
        ]);

        $this->authorizeClassSubject((int) $validated['class_id'], (int) $validated['subject_id']);

        $result = $this->adjustmentService->apply(
            (int) $validated['class_id'],
            (int) $validated['subject_id'],
            $validated,
            $validated['overrides'] ?? [],
            (int) Auth::id()
        );

        return response()->json([
            'message' => 'Penyesuaian katrol nilai berhasil disimpan ke rapor.',
            'data'    => $result,
        ]);
    }

    /**
     * Reset saved adjustments for a class & subject.
     */
    public function reset(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'class_id'   => ['required', 'integer', 'exists:school_classes,id'],
            'subject_id' => ['required', 'integer', 'exists:subjects,id'],
        ]);

        $this->authorizeClassSubject((int) $validated['class_id'], (int) $validated['subject_id']);

        $deleted = $this->adjustmentService->reset(
            (int) $validated['class_id'],
            (int) $validated['subject_id']
        );

        $fresh = $this->adjustmentService->preview(
            (int) $validated['class_id'],
            (int) $validated['subject_id'],
            ['kktp' => get_kktp((int) $validated['subject_id']), 'max_score_cap' => 98, 'exclude_zero' => true]
        );

        return response()->json([
            'message' => "Berhasil mereset {$deleted} data penyesuaian nilai.",
            'data'    => $fresh,
        ]);
    }

    /**
     * Export 6-sheet e-Rapor SMP Excel workbook (.xlsx).
     */
    public function exportExcel(Request $request)
    {
        $validated = $request->validate([
            'class_id'           => ['required', 'integer', 'exists:school_classes,id'],
            'subject_id'         => ['required', 'integer', 'exists:subjects,id'],
            'mode'               => ['nullable', 'in:kktp_attendance,weighted_process,minmax_rescaling'],
            'kktp'               => ['nullable', 'numeric', 'min:0', 'max:100'],
            'max_score_cap'      => ['nullable', 'numeric', 'min:1', 'max:100'],
            'exclude_zero'       => ['nullable', 'boolean'],
            'attendance_rule'    => ['nullable', 'in:avg,pct'],
            'min_attendance_pct' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'min_formative_pct'  => ['nullable', 'numeric', 'min:0', 'max:100'],
        ]);

        $classId = (int) $validated['class_id'];
        $subjectId = (int) $validated['subject_id'];
        $this->authorizeClassSubject($classId, $subjectId);

        $simulation = $this->adjustmentService->preview($classId, $subjectId, $validated);
        $schoolClass = SchoolClass::findOrFail($classId);
        $subject = Subject::findOrFail($subjectId);
        $activeYear = AcademicYear::getActive();
        $activeSemester = Semester::getActive();
        $period = trim(($activeYear?->name ?? '') . ($activeSemester ? ' - ' . $activeSemester->name : ''));

        $safeSubject = preg_replace('/[^A-Za-z0-9\-_]+/', '_', $subject->name);
        $safeClass = preg_replace('/[^A-Za-z0-9\-_]+/', '_', $schoolClass->name);
        $filename = "Rekap_eRapor_{$safeSubject}_{$safeClass}.xlsx";

        return (new ERaporRecapExport($simulation, $schoolClass->name, $subject->name, $period))
            ->download($filename);
    }

    /**
     * Compare LMS enrolled students with an uploaded e-Rapor / Dapodik Excel/CSV roster.
     */
    public function syncStudents(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'class_id'   => ['required', 'integer', 'exists:school_classes,id'],
            'subject_id' => ['required', 'integer', 'exists:subjects,id'],
            'file'       => ['required', 'file', 'mimes:xlsx,xls,csv,txt', 'max:5120'],
        ]);

        $classId = (int) $validated['class_id'];
        $subjectId = (int) $validated['subject_id'];
        $this->authorizeClassSubject($classId, $subjectId);

        $teachingAssignment = TeachingAssignment::where('subject_id', $subjectId)
            ->where('school_class_id', $classId)
            ->first();

        $lmsStudents = ($teachingAssignment
            ? $teachingAssignment->getEnrolledStudents()
            : Student::where('school_class_id', $classId)->orderBy('name', 'asc')->get())
            ->map(fn ($s) => [
                'id'        => $s->id,
                'nisn'      => RaporAdjustmentService::cleanNis($s->nis),
                'raw_nis'   => $s->nis ?? '-',
                'name'      => trim((string) $s->name),
                'norm_name' => mb_strtolower(preg_replace('/\s+/', ' ', trim((string) $s->name))),
            ])
            ->values();

        $spreadsheet = IOFactory::load($request->file('file')->getRealPath());
        $sheetRows = $spreadsheet->getActiveSheet()->toArray(null, true, true, false);

        // Auto-detect header row in first 10 rows
        $headerIdx = null;
        $nisCol = null;
        $nameCol = null;
        foreach (array_slice($sheetRows, 0, 10, true) as $idx => $row) {
            foreach ($row as $colIdx => $cell) {
                $val = mb_strtolower(trim((string) $cell));
                if ($nisCol === null && (str_contains($val, 'nisn') || $val === 'nis' || str_contains($val, 'nipd'))) {
                    $nisCol = $colIdx;
                }
                if ($nameCol === null && (str_contains($val, 'nama') || str_contains($val, 'peserta didik') || $val === 'name')) {
                    $nameCol = $colIdx;
                }
            }
            if ($nameCol !== null || $nisCol !== null) {
                $headerIdx = $idx;
                break;
            }
        }

        if ($headerIdx === null) {
            $headerIdx = 0;
            $nisCol = 0;
            $nameCol = 1;
        }

        $eraporRows = [];
        foreach ($sheetRows as $idx => $row) {
            if ($idx <= $headerIdx) {
                continue;
            }
            $rawNis = $nisCol !== null ? ($row[$nisCol] ?? '') : '';
            $rawName = $nameCol !== null ? ($row[$nameCol] ?? '') : '';
            $cleanNis = RaporAdjustmentService::cleanNis((string) $rawNis);
            $cleanName = trim((string) $rawName);

            if ($cleanNis === '' && $cleanName === '') {
                continue;
            }

            $eraporRows[] = [
                'nisn'      => $cleanNis,
                'name'      => $cleanName,
                'norm_name' => mb_strtolower(preg_replace('/\s+/', ' ', $cleanName)),
            ];
        }

        $eraporByNis = collect($eraporRows)->filter(fn ($r) => $r['nisn'] !== '')->keyBy('nisn');
        $eraporByName = collect($eraporRows)->filter(fn ($r) => $r['norm_name'] !== '')->keyBy('norm_name');

        $matchedEraporKeys = [];
        $onlyInLms = [];
        $matchedCount = 0;

        foreach ($lmsStudents as $s) {
            $foundByNis = $s['nisn'] !== '' && $eraporByNis->has($s['nisn']);
            $foundByName = !$foundByNis && $s['norm_name'] !== '' && $eraporByName->has($s['norm_name']);

            if ($foundByNis) {
                $matchedCount++;
                $matchedEraporKeys[] = 'nis:' . $s['nisn'];
                $matchedEraporKeys[] = 'name:' . $eraporByNis->get($s['nisn'])['norm_name'];
            } elseif ($foundByName) {
                $matchedCount++;
                $matchedEraporKeys[] = 'name:' . $s['norm_name'];
                if ($eraporByName->get($s['norm_name'])['nisn'] !== '') {
                    $matchedEraporKeys[] = 'nis:' . $eraporByName->get($s['norm_name'])['nisn'];
                }
            } else {
                $onlyInLms[] = [
                    'id'   => $s['id'],
                    'nisn' => $s['nisn'] ?: $s['raw_nis'],
                    'name' => $s['name'],
                ];
            }
        }

        $onlyInErapor = collect($eraporRows)->filter(function ($r) use ($matchedEraporKeys) {
            $nisMatched = $r['nisn'] !== '' && in_array('nis:' . $r['nisn'], $matchedEraporKeys, true);
            $nameMatched = $r['norm_name'] !== '' && in_array('name:' . $r['norm_name'], $matchedEraporKeys, true);
            return !$nisMatched && !$nameMatched;
        })->map(fn ($r) => [
            'nisn' => $r['nisn'] ?: '-',
            'name' => $r['name'],
        ])->values()->all();

        return response()->json([
            'total_lms'      => $lmsStudents->count(),
            'total_erapor'   => count($eraporRows),
            'matched_count'  => $matchedCount,
            'only_in_lms'    => $onlyInLms,
            'only_in_erapor' => $onlyInErapor,
        ]);
    }
}
