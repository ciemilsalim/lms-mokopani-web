<?php

namespace App\Http\Controllers;

use App\Models\AcademicYear;
use App\Models\LmsCapaianPembelajaran;
use App\Models\LmsLearningObjective;
use App\Models\Semester;
use App\Models\TeachingAssignment;
use App\Services\PlanningService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class LearningObjectiveController extends Controller
{
    protected $planningService;

    public function __construct(PlanningService $planningService)
    {
        $this->planningService = $planningService;
    }

    public function index()
    {
        $user = Auth::user();
        $teacher = $user->teacher ?? \App\Models\Teacher::where('user_id', $user->id)->first();
        $activeYear = AcademicYear::getActive();
        $activeSemester = Semester::getActive();

        $objectivesQuery = LmsLearningObjective::with(['subject', 'schoolClass', 'capaianPembelajaran', 'capaianPembelajarans', 'subObjectives'])
            ->whereNull('parent_id')
            ->where('academic_year_id', $activeYear?->id)
            ->where('semester_id', $activeSemester?->id);

        if ($user->role !== 'admin' || $teacher) {
            if (!$teacher) {
                abort(403, 'Akses khusus guru.');
            }
            $objectivesQuery->where('teacher_id', $teacher->id);
        }

        $objectives = $objectivesQuery->orderBy('order')->get();

        $subjectsQuery = TeachingAssignment::with('subject')
            ->where('academic_year_id', $activeYear?->id)
            ->where('semester_id', $activeSemester?->id);

        if ($teacher) {
            $subjectsQuery->where('teacher_id', $teacher->id);
        }

        $subjects = $subjectsQuery->get()
            ->pluck('subject')
            ->filter()
            ->unique('id');

        $cpList = LmsCapaianPembelajaran::with('subject')
            ->whereIn('subject_id', $subjects->pluck('id'))
            ->get();

        return Inertia::render('learning-objectives/index', [
            'objectives' => $objectives,
            'subjects'   => $subjects->values(),
            'cpList'     => $cpList,
        ]);
    }

    public function store(Request $request)
    {
        $user = Auth::user();
        $teacher = $user->teacher ?? \App\Models\Teacher::where('user_id', $user->id)->first();
        if (!$teacher) {
            abort(403, 'Akses khusus guru.');
        }

        $activeYear = AcademicYear::getActive();
        $activeSemester = Semester::getActive();

        if ($request->boolean('is_batch')) {
            $validated = $request->validate([
                'subject_id'         => 'required|exists:mysql_absensi.subjects,id',
                'school_class_id'    => 'nullable|exists:mysql_absensi.school_classes,id',
                'parent_id'          => 'nullable|exists:lms_learning_objectives,id',
                'cp_id'              => 'nullable|exists:lms_capaian_pembelajaran,id',
                'cp_ids'             => 'nullable|array',
                'cp_ids.*'           => 'exists:lms_capaian_pembelajaran,id',
                'sub_tps'            => 'required|array',
                'sub_tps.*.code'     => 'nullable|string',
                'sub_tps.*.description' => 'required|string',
                'sub_tps.*.competence' => 'nullable|string',
                'sub_tps.*.content'  => 'nullable|string',
                'sub_tps.*.formulation_method' => 'required|in:direct,analysis,cross_element',
            ]);

            $schoolClassId = $validated['school_class_id'] ?? null;

            foreach ($validated['sub_tps'] as $sub) {
                $order = LmsLearningObjective::where('subject_id', $validated['subject_id'])
                                    ->where('school_class_id', $schoolClassId)
                                    ->where('parent_id', $validated['parent_id'] ?? null)
                                    ->count() + 1;

                $objective = LmsLearningObjective::create([
                    'subject_id'         => $validated['subject_id'],
                    'school_class_id'    => $schoolClassId,
                    'teacher_id'         => $teacher->id,
                    'academic_year_id'   => $activeYear?->id,
                    'semester_id'        => $activeSemester?->id,
                    'code'               => !empty($sub['code']) ? $sub['code'] : ('TP-' . $order),
                    'description'        => $sub['description'],
                    'cp_id'              => $validated['cp_id'] ?? null,
                    'competence'         => $sub['competence'] ?? null,
                    'content'            => $sub['content'] ?? null,
                    'formulation_method' => $sub['formulation_method'],
                    'parent_id'          => $validated['parent_id'] ?? null,
                    'order'              => $order,
                ]);

                if (!empty($validated['cp_ids'])) {
                    $objective->capaianPembelajarans()->sync($validated['cp_ids']);
                }
            }

            return redirect()->back()->with('success', 'Sub Tujuan Pembelajaran berhasil ditambahkan.');
        }

        $validated = $request->validate([
            'subject_id'         => 'required|exists:mysql_absensi.subjects,id',
            'school_class_id'    => 'nullable|exists:mysql_absensi.school_classes,id',
            'code'               => 'nullable|string',
            'description'        => 'required|string',
            'cp_id'              => 'nullable|exists:lms_capaian_pembelajaran,id',
            'cp_ids'             => 'nullable|array',
            'cp_ids.*'           => 'exists:lms_capaian_pembelajaran,id',
            'competence'         => 'nullable|string',
            'content'            => 'nullable|string',
            'formulation_method' => 'required|in:direct,analysis,cross_element',
            'parent_id'          => 'nullable|exists:lms_learning_objectives,id',
        ]);

        $schoolClassId = $validated['school_class_id'] ?? null;

        $order = LmsLearningObjective::where('subject_id', $validated['subject_id'])
                            ->where('school_class_id', $schoolClassId)
                            ->where('parent_id', $validated['parent_id'] ?? null)
                            ->count() + 1;

        $objective = LmsLearningObjective::create([
            'subject_id'         => $validated['subject_id'],
            'school_class_id'    => $schoolClassId,
            'teacher_id'         => $teacher->id,
            'academic_year_id'   => $activeYear?->id,
            'semester_id'        => $activeSemester?->id,
            'code'               => !empty($validated['code']) ? $validated['code'] : ('TP-' . $order),
            'description'        => $validated['description'],
            'cp_id'              => $validated['cp_id'] ?? null,
            'competence'         => $validated['competence'] ?? null,
            'content'            => $validated['content'] ?? null,
            'formulation_method' => $validated['formulation_method'],
            'parent_id'          => $validated['parent_id'] ?? null,
            'order'              => $order,
        ]);

        if (!empty($validated['cp_ids'])) {
            $objective->capaianPembelajarans()->sync($validated['cp_ids']);
        }

        return redirect()->back()->with('success', 'Tujuan Pembelajaran berhasil ditambahkan.');
    }

    public function update(Request $request, LmsLearningObjective $objective)
    {
        $user = Auth::user();
        $teacher = $user->teacher ?? \App\Models\Teacher::where('user_id', $user->id)->first();
        if ($user->role !== 'admin' && (!$teacher || (int)$objective->teacher_id !== (int)$teacher->id)) {
            abort(403, 'Anda tidak memiliki hak untuk mengubah Tujuan Pembelajaran ini.');
        }

        $validated = $request->validate([
            'subject_id'         => 'required|exists:mysql_absensi.subjects,id',
            'school_class_id'    => 'nullable|exists:mysql_absensi.school_classes,id',
            'code'               => 'nullable|string',
            'description'        => 'required|string',
            'cp_id'              => 'nullable|exists:lms_capaian_pembelajaran,id',
            'cp_ids'             => 'nullable|array',
            'cp_ids.*'           => 'exists:lms_capaian_pembelajaran,id',
            'competence'         => 'nullable|string',
            'content'            => 'nullable|string',
            'formulation_method' => 'required|in:direct,analysis,cross_element',
            'parent_id'          => 'nullable|exists:lms_learning_objectives,id',
        ]);

        $objective->update([
            'subject_id'         => $validated['subject_id'],
            'school_class_id'    => $validated['school_class_id'] ?? null,
            'code'               => $validated['code'] ?? null,
            'description'        => $validated['description'],
            'cp_id'              => $validated['cp_id'] ?? null,
            'competence'         => $validated['competence'] ?? null,
            'content'            => $validated['content'] ?? null,
            'formulation_method' => $validated['formulation_method'],
            'parent_id'          => $validated['parent_id'] ?? null,
        ]);

        if (!empty($validated['cp_ids'])) {
            $objective->capaianPembelajarans()->sync($validated['cp_ids']);
        }

        return redirect()->back()->with('success', 'Tujuan Pembelajaran berhasil diperbarui.');
    }

    public function updateOrder(Request $request)
    {
        $user = Auth::user();
        $teacher = $user->teacher ?? \App\Models\Teacher::where('user_id', $user->id)->first();

        $request->validate([
            'orders'   => 'required|array',
            'orders.*.id'    => 'required|exists:lms_learning_objectives,id',
            'orders.*.order' => 'required|integer',
            'orders.*.time_allocation' => 'nullable|integer',
            'orders.*.notes' => 'nullable|string',
            'orders.*.sequencing_method' => 'nullable|string',
            'sequencing_method' => 'nullable|string', // Global fallback
        ]);

        if ($user->role !== 'admin') {
            if (!$teacher) {
                abort(403, 'Akses khusus guru.');
            }
            $objectiveIds = collect($request->orders)->pluck('id');
            $nonOwnedCount = LmsLearningObjective::whereIn('id', $objectiveIds)
                ->where('teacher_id', '!=', $teacher->id)
                ->count();
            if ($nonOwnedCount > 0) {
                abort(403, 'Anda hanya dapat mengubah urutan Tujuan Pembelajaran milik Anda.');
            }
        }

        DB::transaction(function () use ($request) {
            foreach ($request->orders as $item) {
                LmsLearningObjective::where('id', $item['id'])->update([
                    'order'             => $item['order'],
                    'time_allocation'   => $item['time_allocation'] ?? null,
                    'notes'             => $item['notes'] ?? null,
                    'sequencing_method' => $item['sequencing_method'] ?? $request->sequencing_method,
                ]);
            }
        });

        return back()->with('success', 'Urutan ATP berhasil diperbarui.');
    }

    public function autoSuggest(Request $request)
    {
        $request->validate([
            'method'     => 'required|in:direct,analysis,cross_element',
            'cp_id'      => 'nullable|exists:lms_capaian_pembelajaran,id',
            'cp_ids'     => 'nullable|array',
            'cp_ids.*'   => 'exists:lms_capaian_pembelajaran,id',
            'subject_id' => 'required',
            'regenerate' => 'nullable|boolean',
        ]);

        $user = Auth::user();
        $teacher = $user->teacher ?? \App\Models\Teacher::where('user_id', $user->id)->first();
        $method = $request->input('method');
        $cpId = $request->input('cp_id');
        $cpIds = $request->input('cp_ids', []);
        $subjectId = $request->input('subject_id');
        $regenerate = $request->boolean('regenerate', false);

        if ($method === 'direct' && $cpId) {
            $cp = LmsCapaianPembelajaran::find($cpId);
            $rawSuggestions = $this->planningService->suggestDirectTp($cp->deskripsi, $regenerate);
            
            $usedDescriptions = $teacher
                ? LmsLearningObjective::where('teacher_id', $teacher->id)
                    ->where('subject_id', $subjectId)
                    ->pluck('description')
                    ->toArray()
                : [];

            $suggestions = array_map(function($s) use ($usedDescriptions) {
                return [
                    'text' => $s,
                    'is_used' => in_array($s, $usedDescriptions)
                ];
            }, $rawSuggestions);

            return response()->json([
                'suggestions' => $suggestions,
                'ai_active' => $this->planningService->isLastRequestOnline
            ]);
        }

        if ($method === 'analysis' && $cpId) {
            $cp = LmsCapaianPembelajaran::find($cpId);
            $analysis = $this->planningService->analyzeCompetenceAndContent($cp->deskripsi, $regenerate);
            if (is_array($analysis)) {
                $analysis['ai_active'] = $this->planningService->isLastRequestOnline;
            }
            return response()->json(['analysis' => $analysis]);
        }

        if ($method === 'cross_element' && !empty($cpIds)) {
            $cps = LmsCapaianPembelajaran::whereIn('id', $cpIds)->pluck('deskripsi')->toArray();
            $suggestion = $this->planningService->suggestCrossElementTp($cps, $regenerate);
            return response()->json([
                'suggestion' => $suggestion,
                'ai_active' => $this->planningService->isLastRequestOnline
            ]);
        }

        return response()->json(['error' => 'Invalid parameters'], 400);
    }

    public function autoSequence(Request $request)
    {
        $user = Auth::user();
        $teacher = $user->teacher ?? \App\Models\Teacher::where('user_id', $user->id)->first();
        if (!$teacher && $user->role !== 'admin') {
            abort(403, 'Akses khusus guru.');
        }
        $subjectId = $request->input('subject_id');
        $classId = $request->input('school_class_id');
        $method = $request->input('method', 'Otomatis');
        $ids = $request->input('ids');

        $query = LmsLearningObjective::with(['subject', 'capaianPembelajaran']);
        
        if (!empty($ids) && is_array($ids)) {
            $objectives = $query->whereIn('id', $ids)->get();
        } else {
            $objectives = $query->whereNull('parent_id')
                ->where('teacher_id', $teacher->id)
                ->where('subject_id', $subjectId)
                ->where('school_class_id', $classId)
                ->get();
        }

        $sequenced = $this->planningService->suggestSequence($objectives, $method);

        return response()->json(['sequenced' => $sequenced]);
    }

    public function autoBreakdown(Request $request)
    {
        $request->validate([
            'description' => 'required|string',
            'regenerate'  => 'nullable|boolean',
        ]);

        $description = $request->input('description');
        $regenerate = $request->boolean('regenerate', false);

        $subTps = $this->planningService->breakdownTp($description, $regenerate);

        return response()->json([
            'sub_tps' => $subTps,
            'ai_active' => $this->planningService->isLastRequestOnline
        ]);
    }

    public function destroy(LmsLearningObjective $objective)
    {
        $user = Auth::user();
        $teacher = $user->teacher ?? \App\Models\Teacher::where('user_id', $user->id)->first();
        if ($user->role !== 'admin' && (!$teacher || (int)$objective->teacher_id !== (int)$teacher->id)) {
            abort(403, 'Anda tidak memiliki hak untuk menghapus Tujuan Pembelajaran ini.');
        }

        $objective->delete();

        return back()->with('success', 'Tujuan Pembelajaran berhasil dihapus.');
    }
}
