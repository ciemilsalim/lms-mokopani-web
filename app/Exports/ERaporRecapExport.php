<?php

namespace App\Exports;

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ERaporRecapExport
{
    public function __construct(
        protected array $simulation,
        protected string $className,
        protected string $subjectName,
        protected string $period
    ) {}

    public function buildSpreadsheet(): Spreadsheet
    {
        $spreadsheet = new Spreadsheet();
        $spreadsheet->getProperties()
            ->setCreator('LMS Mokopani')
            ->setTitle("Rekap e-Rapor {$this->subjectName} - {$this->className}");

        $ctx = $this->simulation['context'];
        $stats = $this->simulation['stats'];
        $rows = collect($this->simulation['rows']);
        $kktp = (float) ($ctx['kktp'] ?? 70);
        $maxCap = $ctx['max_score_cap'] !== null ? (float) $ctx['max_score_cap'] : null;

        // 1. Sheet: Ringkasan Per Kelas
        $s1 = $spreadsheet->getActiveSheet();
        $s1->setTitle('Ringkasan Per Kelas');
        $summaryRows = [
            ['REKAPITULASI PENILAIAN & KATROL NILAI e-RAPOR SMP', ''],
            ['Mata Pelajaran', $this->subjectName],
            ['Kelas', $this->className],
            ['Periode', $this->period],
            ['KKTP', $kktp],
            ['Batas Atas (Cap)', $maxCap ?? 'Tidak Dibatasi'],
            ['Mode Katrol', $ctx['mode'] ?? 'kktp_attendance'],
            ['Jumlah Siswa', $stats['total_students'] ?? 0],
            ['Rata-rata Hadir Kelas', $stats['avg_hadir'] ?? 0],
            ['Jumlah Dinaikkan ke KKTP', $stats['raised_count'] ?? 0],
            ['Jumlah Dibatasi Batas Atas', $stats['capped_count'] ?? 0],
            ['Jumlah Tidak Tuntas (< KKTP)', $stats['zero_or_below_kktp_count'] ?? 0],
        ];
        $s1->fromArray($summaryRows, null, 'A1');
        $this->styleHeader($s1, 'A1:B1');
        $this->autoSize($s1, ['A', 'B']);

        // 2. Sheet: Seluruh Siswa
        $s2 = $spreadsheet->createSheet();
        $s2->setTitle('Seluruh Siswa');
        $studentHeaders = [
            'No', 'NISN', 'Nama Siswa', 'Nilai Asli', 'Nilai Rapor', 'Selisih',
            'Hadir (H)', 'Sakit (S)', 'Izin (I)', 'Alpa (A)', '% Hadir',
            'Progres Formatif (%)', 'Status Ketuntasan', 'Catatan / Alasan',
        ];
        $s2->fromArray([$studentHeaders], null, 'A1');
        $s2Rows = $rows->values()->map(function ($r, $idx) use ($kktp) {
            return [
                $idx + 1,
                $r['nisn'] ?: $r['nis'],
                $r['name'],
                $r['original_score'],
                $r['adjusted_score'],
                $r['diff'],
                $r['hadir'],
                $r['sakit'],
                $r['izin'],
                $r['alpa'],
                $r['attendance_pct'],
                $r['formative_progress_pct'],
                $r['adjusted_score'] >= $kktp ? 'Tuntas' : 'Tidak Tuntas',
                $r['reason'],
            ];
        })->all();
        if (!empty($s2Rows)) {
            $s2->fromArray($s2Rows, null, 'A2');
        }
        $this->styleHeader($s2, 'A1:N1');
        $this->autoSize($s2, range('A', 'N'));

        // 3. Sheet: Dinaikkan ke KKTP
        $s3 = $spreadsheet->createSheet();
        $s3->setTitle('Dinaikkan ke KKTP');
        $s3->fromArray([['No', 'NISN', 'Nama Siswa', 'Nilai Asli', 'Nilai Rapor', 'Selisih', 'Hadir (H)', 'Alasan']], null, 'A1');
        $raisedRows = $rows->filter(fn ($r) => $r['adjusted_score'] > $r['original_score'])->values()->map(function ($r, $idx) {
            return [$idx + 1, $r['nisn'] ?: $r['nis'], $r['name'], $r['original_score'], $r['adjusted_score'], $r['diff'], $r['hadir'], $r['reason']];
        })->all();
        if (!empty($raisedRows)) {
            $s3->fromArray($raisedRows, null, 'A2');
        }
        $this->styleHeader($s3, 'A1:H1');
        $this->autoSize($s3, range('A', 'H'));

        // 4. Sheet: Tidak Tuntas
        $s4 = $spreadsheet->createSheet();
        $s4->setTitle('Tidak Tuntas');
        $s4->fromArray([['No', 'NISN', 'Nama Siswa', 'Nilai Asli', 'Nilai Rapor', 'Hadir (H)', 'Alpa (A)', 'Alasan']], null, 'A1');
        $failedRows = $rows->filter(fn ($r) => $r['adjusted_score'] < $kktp)->values()->map(function ($r, $idx) {
            return [$idx + 1, $r['nisn'] ?: $r['nis'], $r['name'], $r['original_score'], $r['adjusted_score'], $r['hadir'], $r['alpa'], $r['reason']];
        })->all();
        if (!empty($failedRows)) {
            $s4->fromArray($failedRows, null, 'A2');
        }
        $this->styleHeader($s4, 'A1:H1');
        $this->autoSize($s4, range('A', 'H'));

        // 5. Sheet: Catatan Khusus (100 -> Cap & Nilai 0)
        $s5 = $spreadsheet->createSheet();
        $s5->setTitle('Catatan Khusus');
        $s5->fromArray([['No', 'NISN', 'Nama Siswa', 'Kategori', 'Nilai Asli', 'Nilai Rapor', 'Keterangan']], null, 'A1');
        $specialRows = $rows->filter(function ($r) use ($maxCap) {
            $isCapped = $maxCap !== null && $r['original_score'] > $maxCap;
            $isZero = (float) $r['original_score'] === 0.0;
            return $isCapped || $isZero;
        })->values()->map(function ($r, $idx) use ($maxCap) {
            $isZero = (float) $r['original_score'] === 0.0;
            $category = $isZero ? 'Nilai 0 (Ditolak e-Rapor)' : "Batas Atas ({$r['original_score']} -> {$maxCap})";
            $note = $isZero
                ? 'Nilai 0 tidak dapat disimpan di e-Rapor SMP; perlu verifikasi/remedial guru.'
                : $r['reason'];
            return [$idx + 1, $r['nisn'] ?: $r['nis'], $r['name'], $category, $r['original_score'], $r['adjusted_score'], $note];
        })->all();
        if (!empty($specialRows)) {
            $s5->fromArray($specialRows, null, 'A2');
        }
        $this->styleHeader($s5, 'A1:G1');
        $this->autoSize($s5, range('A', 'G'));

        // 6. Sheet: Penyelarasan Deskripsi
        $s6 = $spreadsheet->createSheet();
        $s6->setTitle('Penyelarasan Deskripsi');
        $s6->fromArray([[
            'No', 'NISN', 'Nama Siswa', 'Kode TP', 'Kompetensi TP',
            'Nilai Sumatif TP', 'Status TP', 'Capaian Tertinggi', 'Perlu Peningkatan', 'Deskripsi Rapor Lengkap',
        ]], null, 'A1');

        $descRows = [];
        $no = 1;
        foreach ($rows as $r) {
            $tpList = collect($r['tp_scores'] ?? [])->filter(fn ($t) => !empty($t['has_assignment']));
            if ($tpList->isEmpty()) {
                $descRows[] = [
                    $no++,
                    $r['nisn'] ?: $r['nis'],
                    $r['name'],
                    '-',
                    '-',
                    0,
                    'Perlu Peningkatan',
                    $r['highest_description'] ?? '',
                    $r['lowest_description'] ?? '',
                    $r['description'] ?? '',
                ];
            } else {
                foreach ($tpList as $tp) {
                    $tpScore = $tp['score'] !== null ? (float) $tp['score'] : 0.0;
                    $descRows[] = [
                        $no++,
                        $r['nisn'] ?: $r['nis'],
                        $r['name'],
                        $tp['code'] ?? 'TP',
                        $tp['description'] ?? '-',
                        $tpScore,
                        $tpScore >= $kktp ? 'Tercapai Optimal' : 'Perlu Peningkatan',
                        $r['highest_description'] ?? '',
                        $r['lowest_description'] ?? '',
                        $r['description'] ?? '',
                    ];
                }
            }
        }
        if (!empty($descRows)) {
            $s6->fromArray($descRows, null, 'A2');
        }
        $this->styleHeader($s6, 'A1:J1');
        $this->autoSize($s6, range('A', 'J'));

        $spreadsheet->setActiveSheetIndex(0);

        return $spreadsheet;
    }

    public function download(string $filename): StreamedResponse
    {
        $spreadsheet = $this->buildSpreadsheet();

        return response()->streamDownload(function () use ($spreadsheet) {
            $writer = new Xlsx($spreadsheet);
            $writer->save('php://output');
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    protected function styleHeader($sheet, string $range): void
    {
        $sheet->getStyle($range)->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => [
                'fillType' => Fill::FILL_SOLID,
                'startColor' => ['rgb' => '1E293B'],
            ],
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
        ]);
    }

    protected function autoSize($sheet, array $columns): void
    {
        foreach ($columns as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }
    }
}
