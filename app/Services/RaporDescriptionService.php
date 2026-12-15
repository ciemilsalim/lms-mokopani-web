<?php

namespace App\Services;

use App\Models\LmsLearningObjective;
use Illuminate\Support\Collection;

class RaporDescriptionService
{
    /**
     * Evaluate TP achievements and generate e-Rapor SMP compliant descriptions
     * from a pre-grouped list of TP scores.
     *
     * @param  Collection  $tpScoresList  Items with keys: tp_id, code, description, score, has_assignment
     * @param  float|int   $kktp
     * @return array{
     *     optimal_tps: array<int, array>,
     *     needs_improvement_tps: array<int, array>,
     *     highest_description: string,
     *     lowest_description: string,
     *     description: string
     * }
     */
    public function evaluateTpScores(Collection $tpScoresList, float|int $kktp = 70): array
    {
        $activeTps = $tpScoresList
            ->filter(fn ($item) => !empty($item['has_assignment']))
            ->values();

        if ($activeTps->isEmpty()) {
            return [
                'optimal_tps'           => [],
                'needs_improvement_tps' => [],
                'highest_description'   => '',
                'lowest_description'    => '',
                'description'           => 'Siswa belum memiliki data penilaian sumatif yang mencukupi untuk membuat deskripsi capaian.',
            ];
        }

        $kktpValue = (float) $kktp;
        $optimalTps = [];
        $needsImprovementTps = [];

        $allZeroOrNull = $activeTps->every(fn ($item) => $item['score'] === null || (float) $item['score'] <= 0);

        foreach ($activeTps as $item) {
            $rawText = $item['description'] ?: ($item['code'] ?? 'kompetensi terkait');
            $cleanText = LmsLearningObjective::cleanCompetencyText($rawText);
            $score = $item['score'] !== null ? (float) $item['score'] : 0.0;

            $entry = [
                'tp_id'            => $item['tp_id'] ?? null,
                'code'             => $item['code'] ?? 'TP',
                'competency'       => $cleanText,
                'score'            => $score,
                'status'           => (!$allZeroOrNull && $score >= $kktpValue) ? 'Tercapai Optimal' : 'Perlu Peningkatan',
            ];

            if (!$allZeroOrNull && $score >= $kktpValue) {
                $optimalTps[] = $entry;
            } else {
                $needsImprovementTps[] = $entry;
            }
        }

        $highestDescription = '';
        $lowestDescription = '';

        if (!empty($optimalTps)) {
            $optimalTexts = collect($optimalTps)
                ->pluck('competency')
                ->filter()
                ->unique()
                ->values()
                ->all();
            if (!empty($optimalTexts)) {
                $highestDescription = 'Menunjukkan penguasaan yang baik dalam hal ' . implode(', ', $optimalTexts) . '.';
            }
        }

        if (!empty($needsImprovementTps)) {
            $needsTexts = collect($needsImprovementTps)
                ->pluck('competency')
                ->filter()
                ->unique()
                ->values()
                ->all();
            if (!empty($needsTexts)) {
                $lowestDescription = 'Perlu pendampingan/peningkatan dalam hal ' . implode(', ', $needsTexts) . '.';
            }
        }

        $parts = array_filter([$highestDescription, $lowestDescription]);
        $description = !empty($parts)
            ? implode(' ', $parts)
            : 'Siswa belum memiliki data penilaian sumatif yang mencukupi untuk membuat deskripsi capaian.';

        return [
            'optimal_tps'           => $optimalTps,
            'needs_improvement_tps' => $needsImprovementTps,
            'highest_description'   => $highestDescription,
            'lowest_description'    => $lowestDescription,
            'description'           => $description,
        ];
    }

    /**
     * Group summative assignments by learning_objective_id, compute average per TP,
     * and evaluate descriptions against KKTP.
     */
    public function generateFromAssignments(
        Collection $evaluatedTps,
        Collection $summativeAssignments,
        Collection $studentSubmissions,
        float|int $kktp = 70
    ): array {
        $mappedAssignmentIds = collect();

        $tpScoresList = $evaluatedTps->map(function ($tp) use ($summativeAssignments, $studentSubmissions, &$mappedAssignmentIds) {
            $tpAssignments = $summativeAssignments->where('learning_objective_id', $tp->id);
            if ($tpAssignments->isEmpty() && $tp->parent_id) {
                $tpAssignments = $summativeAssignments->where('learning_objective_id', $tp->parent_id);
            }
            if ($tpAssignments->isEmpty() && $tp->subObjectives && $tp->subObjectives->isNotEmpty()) {
                $tpAssignments = $summativeAssignments->whereIn('learning_objective_id', $tp->subObjectives->pluck('id'));
            }

            foreach ($tpAssignments->pluck('id') as $id) {
                $mappedAssignmentIds->push($id);
            }

            $hasAssignment = $tpAssignments->isNotEmpty();
            $score = null;
            if ($hasAssignment) {
                $totalScore = $tpAssignments->sum(function ($asm) use ($studentSubmissions) {
                    $sub = $studentSubmissions->where('assignment_id', $asm->id)->first();
                    return ($sub && $sub->score !== null && $sub->score !== '') ? (float) $sub->score : 0.0;
                });
                $score = round($totalScore / $tpAssignments->count(), 1);
            }

            return [
                'tp_id'          => $tp->id,
                'code'           => $tp->code ?: 'TP',
                'description'    => $tp->description,
                'score'          => $score,
                'has_assignment' => $hasAssignment,
            ];
        });

        $unmappedAssignments = $summativeAssignments->whereNotIn('id', $mappedAssignmentIds->unique());
        foreach ($unmappedAssignments as $unmapped) {
            $unmappedSubs = $studentSubmissions->where('assignment_id', $unmapped->id)
                ->filter(fn ($s) => $s->score !== null && $s->score !== '');
            $score = $unmappedSubs->isNotEmpty() ? round((float) $unmappedSubs->avg('score'), 1) : 0;

            $tpScoresList->push([
                'tp_id'          => 'asm_' . $unmapped->id,
                'code'           => 'Sumatif',
                'description'    => $unmapped->title,
                'score'          => $score,
                'has_assignment' => true,
            ]);
        }

        return $this->evaluateTpScores($tpScoresList, $kktp);
    }
}
