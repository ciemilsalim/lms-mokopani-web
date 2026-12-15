<?php

namespace Tests\Unit;

use App\Models\LmsLearningObjective;
use App\Services\RaporDescriptionService;
use PHPUnit\Framework\TestCase;

class RaporDescriptionTest extends TestCase
{
    protected RaporDescriptionService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new RaporDescriptionService();
    }

    public function test_all_zero_summative_scores_produce_needs_improvement_description_for_all_active_tps(): void
    {
        $tpScores = collect([
            [
                'tp_id'          => 1,
                'code'           => 'TP-1',
                'description'    => 'Uji Kinerja: Memahami teks deskripsi secara kritis',
                'score'          => 0,
                'has_assignment' => true,
            ],
            [
                'tp_id'          => 2,
                'code'           => 'TP-2',
                'description'    => 'Tes Lisan Sumatif: Menulis teks prosedur dengan struktur tepat',
                'score'          => 0,
                'has_assignment' => true,
            ],
        ]);

        $result = $this->service->evaluateTpScores($tpScores, 70);

        $this->assertEmpty($result['optimal_tps']);
        $this->assertCount(2, $result['needs_improvement_tps']);
        $this->assertSame('', $result['highest_description']);
        $this->assertStringContainsString('Perlu pendampingan/peningkatan dalam hal', $result['lowest_description']);
        $this->assertStringContainsString('Memahami teks deskripsi secara kritis', $result['description']);
        $this->assertStringContainsString('Menulis teks prosedur dengan struktur tepat', $result['description']);
        $this->assertStringNotContainsString('Uji Kinerja:', $result['description']);
        $this->assertStringNotContainsString('Tes Lisan Sumatif:', $result['description']);
    }

    public function test_mixed_tp_scores_separate_optimal_and_needs_improvement_cleanly(): void
    {
        $tpScores = collect([
            [
                'tp_id'          => 1,
                'code'           => 'TP-1',
                'description'    => 'Penilaian Projek: Menganalisis struktur teks berita',
                'score'          => 85,
                'has_assignment' => true,
            ],
            [
                'tp_id'          => 2,
                'code'           => 'TP-2',
                'description'    => 'Menyusun kalimat persuasif secara efektif',
                'score'          => 55,
                'has_assignment' => true,
            ],
        ]);

        $result = $this->service->evaluateTpScores($tpScores, 70);

        $this->assertCount(1, $result['optimal_tps']);
        $this->assertCount(1, $result['needs_improvement_tps']);
        $this->assertSame(
            'Menunjukkan penguasaan yang baik dalam hal Menganalisis struktur teks berita.',
            $result['highest_description']
        );
        $this->assertSame(
            'Perlu pendampingan/peningkatan dalam hal Menyusun kalimat persuasif secara efektif.',
            $result['lowest_description']
        );
    }

    public function test_clean_competency_text_strips_assessment_prefixes(): void
    {
        $this->assertSame(
            'Mengidentifikasi unsur intrinsik cerpen',
            LmsLearningObjective::cleanCompetencyText('Tes Lisan Sumatif: Mengidentifikasi unsur intrinsik cerpen.')
        );
        $this->assertSame(
            'Mempresentasikan hasil observasi',
            LmsLearningObjective::cleanCompetencyText('Uji Kinerja - Mempresentasikan hasil observasi')
        );
        $this->assertSame(
            'Jaringan Komputer',
            LmsLearningObjective::cleanCompetencyText('Tes Sumatif: Jaringan Komputer')
        );
    }
}
