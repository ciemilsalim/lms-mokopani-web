import React, { useMemo, useState } from 'react';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { Head, Link } from '@inertiajs/react';
import axios from 'axios';
import {
    AlertTriangle,
    ArrowUpRight,
    CheckCircle2,
    FileSpreadsheet,
    RefreshCw,
    RotateCcw,
    Save,
    ShieldAlert,
    SlidersHorizontal,
    Sparkles,
    Upload,
    Users,
    X,
} from 'lucide-react';

interface ClassOption {
    id: number;
    name: string;
}

interface SubjectOption {
    id: number;
    name: string;
    kktp?: number;
}

interface AssignmentPair {
    class_id: number;
    subject_id: number;
}

interface SimulationRow {
    student_id: number;
    nis: string;
    nisn: string;
    name: string;
    original_score: number;
    adjusted_score: number;
    diff: number;
    hadir: number;
    sakit: number;
    izin: number;
    alpa: number;
    total_meetings: number;
    attendance_pct: number;
    formative_progress_pct: number;
    has_remedial: boolean;
    reason: string;
    is_excluded: boolean;
    saved_adjusted_score?: number | null;
    saved_mode?: string | null;
    saved_reason?: string | null;
}

interface SimulationData {
    context: {
        academic_year_id: number | null;
        semester_id: number | null;
        school_class_id: number;
        subject_id: number;
        mode: string;
        kktp: number;
        max_score_cap: number | null;
        exclude_zero: boolean;
    };
    stats: {
        total_students: number;
        avg_hadir: number;
        max_hadir: number;
        raised_count: number;
        capped_count: number;
        zero_or_below_kktp_count: number;
        has_saved_adjustments: boolean;
    };
    rows: SimulationRow[];
}

interface SyncResult {
    total_lms: number;
    total_erapor: number;
    matched_count: number;
    only_in_lms: { id: number; nisn: string; name: string }[];
    only_in_erapor: { nisn: string; name: string }[];
}

interface Props {
    classes: ClassOption[];
    subjects: SubjectOption[];
    assignment_pairs: AssignmentPair[];
    selected_class_id: number | null;
    selected_subject_id: number | null;
    period: string;
    initial_simulation: SimulationData | null;
}

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Buku Nilai', href: '/gradebook' },
    { title: 'Katrol Nilai & e-Rapor', href: '/rapor/adjustment' },
];

function getErrorMessage(err: unknown, fallback: string): string {
    if (axios.isAxiosError(err)) {
        const msg = (err.response?.data as { message?: string } | undefined)?.message;
        if (msg) return msg;
    }
    return fallback;
}

export default function RaporAdjustmentPage({
    classes,
    subjects,
    assignment_pairs,
    selected_class_id,
    selected_subject_id,
    period,
    initial_simulation,
}: Props) {
    const [classId, setClassId] = useState<number>(selected_class_id ?? classes[0]?.id ?? 0);
    const [subjectId, setSubjectId] = useState<number>(selected_subject_id ?? subjects[0]?.id ?? 0);

    const [mode, setMode] = useState<string>(initial_simulation?.context?.mode ?? 'kktp_attendance');
    const [kktp, setKktp] = useState<number>(initial_simulation?.context?.kktp ?? 70);
    const [maxScoreCap, setMaxScoreCap] = useState<string>(
        initial_simulation?.context?.max_score_cap !== null && initial_simulation?.context?.max_score_cap !== undefined
            ? String(initial_simulation.context.max_score_cap)
            : '98'
    );
    const [excludeZero, setExcludeZero] = useState<boolean>(initial_simulation?.context?.exclude_zero ?? true);
    const [attendanceRule, setAttendanceRule] = useState<'avg' | 'pct'>('avg');
    const [minAttendancePct, setMinAttendancePct] = useState<number>(75);
    const [minFormativePct, setMinFormativePct] = useState<number>(0);
    const [weightSummative, setWeightSummative] = useState<number>(0.6);
    const [weightFormative, setWeightFormative] = useState<number>(0.25);
    const [weightAttendance, setWeightAttendance] = useState<number>(0.15);
    const [targetMin, setTargetMin] = useState<number>(70);
    const [targetMax, setTargetMax] = useState<number>(95);

    const [simulation, setSimulation] = useState<SimulationData | null>(initial_simulation);
    const [overrides, setOverrides] = useState<Record<number, { manual_score?: string; is_excluded?: boolean }>>({});
    const [loading, setLoading] = useState<boolean>(false);
    const [saving, setSaving] = useState<boolean>(false);
    const [showConfirmModal, setShowConfirmModal] = useState<boolean>(false);
    const [showSyncModal, setShowSyncModal] = useState<boolean>(false);
    const [syncFile, setSyncFile] = useState<File | null>(null);
    const [syncLoading, setSyncLoading] = useState<boolean>(false);
    const [syncResult, setSyncResult] = useState<SyncResult | null>(null);
    const [feedback, setFeedback] = useState<{ type: 'success' | 'error'; text: string } | null>(null);

    const availableSubjectsForClass = useMemo(() => {
        const validSubjectIds = new Set(
            assignment_pairs.filter((p) => p.class_id === classId).map((p) => p.subject_id)
        );
        const filtered = subjects.filter((s) => validSubjectIds.has(s.id));
        return filtered.length > 0 ? filtered : subjects;
    }, [classId, subjects, assignment_pairs]);

    const buildPayload = (overrideClassId = classId, overrideSubjectId = subjectId) => ({
        class_id: overrideClassId,
        subject_id: overrideSubjectId,
        mode,
        kktp,
        max_score_cap: maxScoreCap.trim() === '' ? null : Number(maxScoreCap),
        exclude_zero: excludeZero,
        attendance_rule: attendanceRule,
        min_attendance_pct: minAttendancePct,
        min_formative_pct: minFormativePct,
        weight_summative: weightSummative,
        weight_formative: weightFormative,
        weight_attendance: weightAttendance,
        target_min: targetMin,
        target_max: targetMax,
    });

    const handlePreview = async (overrideClassId?: number, overrideSubjectId?: number) => {
        const targetClass = overrideClassId ?? classId;
        const targetSubject = overrideSubjectId ?? subjectId;
        if (!targetClass || !targetSubject) return;

        setLoading(true);
        setFeedback(null);
        try {
            const res = await axios.post<SimulationData>(route('rapor.adjustment.preview'), buildPayload(targetClass, targetSubject));
            setSimulation(res.data);
            setOverrides({});
        } catch (err: unknown) {
            setFeedback({
                type: 'error',
                text: getErrorMessage(err, 'Gagal menghitung simulasi katrol nilai.'),
            });
        } finally {
            setLoading(false);
        }
    };

    const handleClassChange = (newClassId: number) => {
        setClassId(newClassId);
        const validIds = assignment_pairs.filter((p) => p.class_id === newClassId).map((p) => p.subject_id);
        const nextSubjectId = validIds.includes(subjectId) ? subjectId : (validIds[0] ?? subjectId);
        setSubjectId(nextSubjectId);
        handlePreview(newClassId, nextSubjectId);
    };

    const handleSubjectChange = (newSubjectId: number) => {
        setSubjectId(newSubjectId);
        const subj = subjects.find((s) => s.id === newSubjectId);
        if (subj?.kktp) {
            setKktp(subj.kktp);
        }
        handlePreview(classId, newSubjectId);
    };

    const handleApply = async () => {
        setSaving(true);
        setFeedback(null);
        try {
            const overrideList = Object.entries(overrides).map(([studentId, ov]) => ({
                student_id: Number(studentId),
                manual_score: ov.manual_score !== undefined && ov.manual_score !== '' ? Number(ov.manual_score) : null,
                is_excluded: Boolean(ov.is_excluded),
            }));

            const res = await axios.post(route('rapor.adjustment.apply'), {
                ...buildPayload(),
                overrides: overrideList,
            });
            setSimulation(res.data.data);
            setShowConfirmModal(false);
            setFeedback({ type: 'success', text: res.data.message || 'Katrol nilai berhasil disimpan ke rapor.' });
        } catch (err: unknown) {
            setFeedback({
                type: 'error',
                text: getErrorMessage(err, 'Gagal menyimpan penyesuaian katrol nilai.'),
            });
        } finally {
            setSaving(false);
        }
    };

    const handleReset = async () => {
        if (!classId || !subjectId) return;
        setSaving(true);
        setFeedback(null);
        try {
            const res = await axios.post(route('rapor.adjustment.reset'), {
                class_id: classId,
                subject_id: subjectId,
            });
            setSimulation(res.data.data);
            setOverrides({});
            setFeedback({ type: 'success', text: res.data.message || 'Penyesuaian nilai berhasil direset.' });
        } catch (err: unknown) {
            setFeedback({
                type: 'error',
                text: getErrorMessage(err, 'Gagal mereset penyesuaian nilai.'),
            });
        } finally {
            setSaving(false);
        }
    };

    const handleSyncSubmit = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!syncFile || !classId || !subjectId) return;

        setSyncLoading(true);
        setSyncResult(null);
        try {
            const formData = new FormData();
            formData.append('class_id', String(classId));
            formData.append('subject_id', String(subjectId));
            formData.append('file', syncFile);
            const res = await axios.post<SyncResult>(route('rapor.adjustment.sync-students'), formData, {
                headers: { 'Content-Type': 'multipart/form-data' },
            });
            setSyncResult(res.data);
        } catch (err: unknown) {
            setFeedback({
                type: 'error',
                text: getErrorMessage(err, 'Gagal membaca file daftar siswa e-Rapor/Dapodik.'),
            });
        } finally {
            setSyncLoading(false);
        }
    };

    const exportUrl = useMemo(() => {
        const params = new URLSearchParams({
            class_id: String(classId),
            subject_id: String(subjectId),
            mode,
            kktp: String(kktp),
            exclude_zero: excludeZero ? '1' : '0',
            attendance_rule: attendanceRule,
            min_attendance_pct: String(minAttendancePct),
            min_formative_pct: String(minFormativePct),
        });
        if (maxScoreCap.trim() !== '') {
            params.set('max_score_cap', maxScoreCap.trim());
        }
        return `${route('rapor.adjustment.export-excel')}?${params.toString()}`;
    }, [classId, subjectId, mode, kktp, maxScoreCap, excludeZero, attendanceRule, minAttendancePct, minFormativePct]);

    const rows = simulation?.rows ?? [];
    const stats = simulation?.stats;

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Simulasi Katrol Nilai & Ekspor e-Rapor" />

            <div className="mx-auto max-w-7xl space-y-6 p-4 sm:p-6">
                {/* Header */}
                <div className="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <div className="flex items-center gap-2 text-xs font-medium text-indigo-600 dark:text-indigo-400">
                            <Sparkles className="h-3.5 w-3.5" />
                            <span>PPA Kurikulum Merdeka • {period || 'Semester Aktif'}</span>
                        </div>
                        <h1 className="mt-1 text-2xl font-bold tracking-tight text-slate-900 dark:text-slate-100">
                            Simulasi Katrol Nilai & Ekspor e-Rapor
                        </h1>
                        <p className="mt-1 text-sm text-slate-600 dark:text-slate-400">
                            Penyesuaian nilai akhir berbasis data kehadiran, progres formatif, dan batas atas sebelum dicetak ke e-Rapor SMP.
                        </p>
                    </div>
                    <div className="flex flex-wrap items-center gap-2">
                        <button
                            type="button"
                            onClick={() => setShowSyncModal(true)}
                            className="inline-flex items-center gap-2 rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-medium text-slate-700 shadow-xs hover:bg-slate-50 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-200"
                        >
                            <Users className="h-4 w-4 text-indigo-500" />
                            <span>Cek Sinkronisasi Siswa</span>
                        </button>
                        <a
                            href={exportUrl}
                            className="inline-flex items-center gap-2 rounded-lg bg-emerald-600 px-3.5 py-2 text-sm font-medium text-white shadow-xs hover:bg-emerald-700"
                        >
                            <FileSpreadsheet className="h-4 w-4" />
                            <span>Ekspor Excel Rekap e-Rapor</span>
                        </a>
                        {classId > 0 && subjectId > 0 && (
                            <Link
                                href={route('gradebook.final-report', { class_id: classId, subject_id: subjectId })}
                                className="inline-flex items-center gap-1.5 rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-200"
                            >
                                <span>Lihat Rapor</span>
                                <ArrowUpRight className="h-4 w-4" />
                            </Link>
                        )}
                    </div>
                </div>

                {feedback && (
                    <div
                        className={`flex items-center justify-between rounded-xl border px-4 py-3 text-sm ${
                            feedback.type === 'success'
                                ? 'border-emerald-200 bg-emerald-50 text-emerald-800 dark:border-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-200'
                                : 'border-rose-200 bg-rose-50 text-rose-800 dark:border-rose-800 dark:bg-rose-950/40 dark:text-rose-200'
                        }`}
                    >
                        <div className="flex items-center gap-2">
                            {feedback.type === 'success' ? (
                                <CheckCircle2 className="h-4 w-4 shrink-0" />
                            ) : (
                                <AlertTriangle className="h-4 w-4 shrink-0" />
                            )}
                            <span>{feedback.text}</span>
                        </div>
                        <button type="button" onClick={() => setFeedback(null)} className="p-1 opacity-70 hover:opacity-100">
                            <X className="h-4 w-4" />
                        </button>
                    </div>
                )}

                {/* Panel Konfigurasi */}
                <div className="rounded-2xl border border-slate-200 bg-white p-4 shadow-xs sm:p-5 dark:border-slate-800 dark:bg-slate-900">
                    <div className="mb-4 flex items-center gap-2 text-sm font-semibold text-slate-800 dark:text-slate-200">
                        <SlidersHorizontal className="h-4 w-4 text-indigo-500" />
                        <span>Panel Konfigurasi Katrol Nilai</span>
                    </div>

                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
                        <div>
                            <label className="mb-1 block text-xs font-medium text-slate-600 dark:text-slate-400">Kelas</label>
                            <select
                                value={classId}
                                onChange={(e) => handleClassChange(Number(e.target.value))}
                                className="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-100"
                            >
                                {classes.map((c) => (
                                    <option key={c.id} value={c.id}>
                                        {c.name}
                                    </option>
                                ))}
                            </select>
                        </div>

                        <div>
                            <label className="mb-1 block text-xs font-medium text-slate-600 dark:text-slate-400">Mata Pelajaran</label>
                            <select
                                value={subjectId}
                                onChange={(e) => handleSubjectChange(Number(e.target.value))}
                                className="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-100"
                            >
                                {availableSubjectsForClass.map((s) => (
                                    <option key={s.id} value={s.id}>
                                        {s.name}
                                    </option>
                                ))}
                            </select>
                        </div>

                        <div>
                            <label className="mb-1 block text-xs font-medium text-slate-600 dark:text-slate-400">Mode Strategi Katrol</label>
                            <select
                                value={mode}
                                onChange={(e) => setMode(e.target.value)}
                                className="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-100"
                            >
                                <option value="kktp_attendance">Mode 1: KKTP & Kehadiran (Default)</option>
                                <option value="weighted_process">Mode 2: Pembobotan Proses Belajar</option>
                                <option value="minmax_rescaling">Mode 3: Normalisasi Min–Max</option>
                            </select>
                        </div>

                        <div className="grid grid-cols-2 gap-2">
                            <div>
                                <label className="mb-1 block text-xs font-medium text-slate-600 dark:text-slate-400">KKTP</label>
                                <input
                                    type="number"
                                    min={0}
                                    max={100}
                                    value={kktp}
                                    onChange={(e) => setKktp(Number(e.target.value))}
                                    className="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-100"
                                />
                            </div>
                            <div>
                                <label className="mb-1 block text-xs font-medium text-slate-600 dark:text-slate-400">Batas Atas (Cap)</label>
                                <input
                                    type="number"
                                    min={1}
                                    max={100}
                                    placeholder="98"
                                    value={maxScoreCap}
                                    onChange={(e) => setMaxScoreCap(e.target.value)}
                                    className="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-100"
                                />
                            </div>
                        </div>
                    </div>

                    <div className="mt-4 grid grid-cols-1 gap-4 border-t border-slate-100 pt-4 sm:grid-cols-2 lg:grid-cols-4 dark:border-slate-800">
                        {mode === 'kktp_attendance' && (
                            <>
                                <div>
                                    <label className="mb-1 block text-xs font-medium text-slate-600 dark:text-slate-400">Syarat Kehadiran</label>
                                    <select
                                        value={attendanceRule}
                                        onChange={(e) => setAttendanceRule(e.target.value as 'avg' | 'pct')}
                                        className="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-800"
                                    >
                                        <option value="avg">Hadir &ge; Rata-rata Kelas</option>
                                        <option value="pct">% Hadir &ge; Batas Minimum</option>
                                    </select>
                                </div>
                                {attendanceRule === 'pct' && (
                                    <div>
                                        <label className="mb-1 block text-xs font-medium text-slate-600 dark:text-slate-400">Min. Kehadiran (%)</label>
                                        <input
                                            type="number"
                                            min={0}
                                            max={100}
                                            value={minAttendancePct}
                                            onChange={(e) => setMinAttendancePct(Number(e.target.value))}
                                            className="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-800"
                                        />
                                    </div>
                                )}
                                <div>
                                    <label className="mb-1 block text-xs font-medium text-slate-600 dark:text-slate-400">Min. Progres Formatif (%)</label>
                                    <input
                                        type="number"
                                        min={0}
                                        max={100}
                                        value={minFormativePct}
                                        onChange={(e) => setMinFormativePct(Number(e.target.value))}
                                        className="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-800"
                                    />
                                </div>
                            </>
                        )}

                        {mode === 'weighted_process' && (
                            <>
                                <div>
                                    <label className="mb-1 block text-xs font-medium text-slate-600 dark:text-slate-400">Bobot Sumatif</label>
                                    <input
                                        type="number"
                                        step="0.05"
                                        min={0}
                                        max={1}
                                        value={weightSummative}
                                        onChange={(e) => setWeightSummative(Number(e.target.value))}
                                        className="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-800"
                                    />
                                </div>
                                <div>
                                    <label className="mb-1 block text-xs font-medium text-slate-600 dark:text-slate-400">Bobot Formatif/Materi</label>
                                    <input
                                        type="number"
                                        step="0.05"
                                        min={0}
                                        max={1}
                                        value={weightFormative}
                                        onChange={(e) => setWeightFormative(Number(e.target.value))}
                                        className="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-800"
                                    />
                                </div>
                                <div>
                                    <label className="mb-1 block text-xs font-medium text-slate-600 dark:text-slate-400">Bobot Kehadiran</label>
                                    <input
                                        type="number"
                                        step="0.05"
                                        min={0}
                                        max={1}
                                        value={weightAttendance}
                                        onChange={(e) => setWeightAttendance(Number(e.target.value))}
                                        className="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-800"
                                    />
                                </div>
                            </>
                        )}

                        {mode === 'minmax_rescaling' && (
                            <>
                                <div>
                                    <label className="mb-1 block text-xs font-medium text-slate-600 dark:text-slate-400">Target Min</label>
                                    <input
                                        type="number"
                                        min={0}
                                        max={100}
                                        value={targetMin}
                                        onChange={(e) => setTargetMin(Number(e.target.value))}
                                        className="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-800"
                                    />
                                </div>
                                <div>
                                    <label className="mb-1 block text-xs font-medium text-slate-600 dark:text-slate-400">Target Max</label>
                                    <input
                                        type="number"
                                        min={0}
                                        max={100}
                                        value={targetMax}
                                        onChange={(e) => setTargetMax(Number(e.target.value))}
                                        className="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-800"
                                    />
                                </div>
                            </>
                        )}

                        <div className="flex items-end">
                            <label className="flex cursor-pointer items-center gap-2 rounded-lg border border-slate-200 px-3 py-2 text-sm text-slate-700 dark:border-slate-700 dark:text-slate-300">
                                <input
                                    type="checkbox"
                                    checked={excludeZero}
                                    onChange={(e) => setExcludeZero(e.target.checked)}
                                    className="h-4 w-4 rounded border-slate-300 text-indigo-600"
                                />
                                <span>Kecualikan Nilai 0</span>
                            </label>
                        </div>
                    </div>

                    {/* Action Buttons */}
                    <div className="mt-4 flex flex-wrap items-center justify-between gap-3 border-t border-slate-100 pt-4 dark:border-slate-800">
                        <div className="flex flex-wrap items-center gap-2">
                            <button
                                type="button"
                                disabled={loading}
                                onClick={() => handlePreview()}
                                className="inline-flex items-center gap-2 rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700 disabled:opacity-50"
                            >
                                <RefreshCw className={`h-4 w-4 ${loading ? 'animate-spin' : ''}`} />
                                <span>{loading ? 'Menghitung...' : 'Hitung Simulasi'}</span>
                            </button>
                            <button
                                type="button"
                                disabled={saving || rows.length === 0}
                                onClick={() => setShowConfirmModal(true)}
                                className="inline-flex items-center gap-2 rounded-lg bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-800 disabled:opacity-50 dark:bg-slate-100 dark:text-slate-900 dark:hover:bg-slate-200"
                            >
                                <Save className="h-4 w-4" />
                                <span>Terapkan & Simpan ke Rapor</span>
                            </button>
                            <button
                                type="button"
                                disabled={saving || !stats?.has_saved_adjustments}
                                onClick={handleReset}
                                className="inline-flex items-center gap-2 rounded-lg border border-rose-200 bg-rose-50 px-3.5 py-2 text-sm font-medium text-rose-700 hover:bg-rose-100 disabled:opacity-40 dark:border-rose-900 dark:bg-rose-950/30 dark:text-rose-300"
                            >
                                <RotateCcw className="h-4 w-4" />
                                <span>Reset ke Nilai Asli</span>
                            </button>
                        </div>
                        {stats?.has_saved_adjustments && (
                            <span className="inline-flex items-center gap-1.5 rounded-full bg-emerald-50 px-3 py-1 text-xs font-medium text-emerald-700 dark:bg-emerald-950/40 dark:text-emerald-300">
                                <CheckCircle2 className="h-3.5 w-3.5" />
                                Penyesuaian tersimpan di Rapor
                            </span>
                        )}
                    </div>
                </div>

                {/* 4 Summary Cards */}
                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
                    <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-xs dark:border-slate-800 dark:bg-slate-900">
                        <p className="text-xs font-medium text-slate-500">Rata-rata Hadir Kelas</p>
                        <p className="mt-1 text-2xl font-bold text-slate-900 dark:text-slate-100">
                            {stats ? `${stats.avg_hadir}x` : '-'}
                        </p>
                        <p className="mt-0.5 text-xs text-slate-500">Maksimal {stats?.max_hadir ?? 0} pertemuan</p>
                    </div>
                    <div className="rounded-xl border border-emerald-200 bg-emerald-50/40 p-4 shadow-xs dark:border-emerald-900/50 dark:bg-emerald-950/20">
                        <p className="text-xs font-medium text-emerald-700 dark:text-emerald-400">Dinaikkan ke KKTP</p>
                        <p className="mt-1 text-2xl font-bold text-emerald-700 dark:text-emerald-300">
                            {stats?.raised_count ?? 0} siswa
                        </p>
                        <p className="mt-0.5 text-xs text-emerald-600/80">Memenuhi syarat keaktifan</p>
                    </div>
                    <div className="rounded-xl border border-amber-200 bg-amber-50/40 p-4 shadow-xs dark:border-amber-900/50 dark:bg-amber-950/20">
                        <p className="text-xs font-medium text-amber-700 dark:text-amber-400">
                            Dibatasi ({maxScoreCap || '-'})
                        </p>
                        <p className="mt-1 text-2xl font-bold text-amber-700 dark:text-amber-300">
                            {stats?.capped_count ?? 0} siswa
                        </p>
                        <p className="mt-0.5 text-xs text-amber-600/80">Penyesuaian batas atas rapor</p>
                    </div>
                    <div className="rounded-xl border border-rose-200 bg-rose-50/40 p-4 shadow-xs dark:border-rose-900/50 dark:bg-rose-950/20">
                        <p className="text-xs font-medium text-rose-700 dark:text-rose-400">Nilai 0 / Tetap &lt; KKTP</p>
                        <p className="mt-1 text-2xl font-bold text-rose-700 dark:text-rose-300">
                            {stats?.zero_or_below_kktp_count ?? 0} siswa
                        </p>
                        <p className="mt-0.5 text-xs text-rose-600/80">Perlu tindak lanjut / remedial</p>
                    </div>
                </div>

                {/* Live Simulation Table */}
                <div className="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-xs dark:border-slate-800 dark:bg-slate-900">
                    <div className="overflow-x-auto">
                        <table className="min-w-full divide-y divide-slate-200 text-sm dark:divide-slate-800">
                            <thead className="bg-slate-50 text-xs font-semibold text-slate-600 uppercase dark:bg-slate-800/60 dark:text-slate-300">
                                <tr>
                                    <th className="px-3 py-3 text-left">No</th>
                                    <th className="px-3 py-3 text-left">NIS/NISN</th>
                                    <th className="px-3 py-3 text-left">Nama Siswa</th>
                                    <th className="px-3 py-3 text-right">Nilai Asli</th>
                                    <th className="px-3 py-3 text-center">Hadir (H/S/I/A)</th>
                                    <th className="px-3 py-3 text-right">Formatif</th>
                                    <th className="px-3 py-3 text-center">Remedial</th>
                                    <th className="px-3 py-3 text-right">Nilai Rapor</th>
                                    <th className="px-3 py-3 text-right">Selisih</th>
                                    <th className="px-3 py-3 text-left">Alasan Otomatis</th>
                                    <th className="px-3 py-3 text-center">Override / Kecualikan</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                                {rows.length === 0 ? (
                                    <tr>
                                        <td colSpan={11} className="px-4 py-8 text-center text-slate-500">
                                            Belum ada data siswa untuk kelas dan mata pelajaran ini.
                                        </td>
                                    </tr>
                                ) : (
                                    rows.map((row, idx) => {
                                        const ov = overrides[row.student_id] ?? {};
                                        const isExcluded = ov.is_excluded ?? row.is_excluded;
                                        const manualScoreVal = ov.manual_score ?? '';
                                        const displayScore = isExcluded
                                            ? row.original_score
                                            : manualScoreVal !== ''
                                              ? Number(manualScoreVal)
                                              : row.adjusted_score;
                                        const displayDiff = Number((displayScore - row.original_score).toFixed(2));

                                        return (
                                            <tr key={row.student_id} className="hover:bg-slate-50/70 dark:hover:bg-slate-800/40">
                                                <td className="px-3 py-2.5 text-slate-500">{idx + 1}</td>
                                                <td className="px-3 py-2.5 font-mono text-xs text-slate-600 dark:text-slate-400">
                                                    {row.nisn || row.nis}
                                                </td>
                                                <td className="px-3 py-2.5 font-medium text-slate-900 dark:text-slate-100">
                                                    {row.name}
                                                </td>
                                                <td className="px-3 py-2.5 text-right font-semibold text-slate-700 dark:text-slate-300">
                                                    {row.original_score}
                                                </td>
                                                <td className="px-3 py-2.5 text-center text-xs text-slate-600 dark:text-slate-400">
                                                    <span className="font-medium text-slate-800 dark:text-slate-200">{row.hadir}</span>/
                                                    {row.sakit}/{row.izin}/{row.alpa}
                                                    <div className="text-[11px] text-slate-400">{row.attendance_pct}%</div>
                                                </td>
                                                <td className="px-3 py-2.5 text-right text-xs text-slate-600 dark:text-slate-400">
                                                    {row.formative_progress_pct}%
                                                </td>
                                                <td className="px-3 py-2.5 text-center">
                                                    {row.has_remedial ? (
                                                        <span className="inline-flex rounded-full bg-amber-100 px-2 py-0.5 text-[11px] font-medium text-amber-800">
                                                            Ada
                                                        </span>
                                                    ) : (
                                                        <span className="text-xs text-slate-400">-</span>
                                                    )}
                                                </td>
                                                <td className="px-3 py-2.5 text-right font-bold">
                                                    <span
                                                        className={
                                                            displayScore >= kktp
                                                                ? 'text-emerald-600 dark:text-emerald-400'
                                                                : 'text-rose-600 dark:text-rose-400'
                                                        }
                                                    >
                                                        {displayScore}
                                                    </span>
                                                </td>
                                                <td className="px-3 py-2.5 text-right text-xs font-semibold">
                                                    {displayDiff > 0 ? (
                                                        <span className="text-emerald-600">+{displayDiff}</span>
                                                    ) : displayDiff < 0 ? (
                                                        <span className="text-amber-600">{displayDiff}</span>
                                                    ) : (
                                                        <span className="text-slate-400">0</span>
                                                    )}
                                                </td>
                                                <td className="max-w-xs px-3 py-2.5 text-xs text-slate-600 dark:text-slate-400">
                                                    {row.reason}
                                                </td>
                                                <td className="px-3 py-2.5">
                                                    <div className="flex items-center justify-center gap-2">
                                                        <input
                                                            type="number"
                                                            min={0}
                                                            max={100}
                                                            disabled={isExcluded}
                                                            placeholder="Auto"
                                                            value={manualScoreVal}
                                                            onChange={(e) =>
                                                                setOverrides((prev) => ({
                                                                    ...prev,
                                                                    [row.student_id]: {
                                                                        ...prev[row.student_id],
                                                                        manual_score: e.target.value,
                                                                    },
                                                                }))
                                                            }
                                                            className="w-16 rounded border border-slate-300 px-2 py-1 text-center text-xs disabled:bg-slate-100 dark:border-slate-700 dark:bg-slate-800"
                                                        />
                                                        <label className="flex cursor-pointer items-center gap-1 text-xs text-slate-600 dark:text-slate-400">
                                                            <input
                                                                type="checkbox"
                                                                checked={isExcluded}
                                                                onChange={(e) =>
                                                                    setOverrides((prev) => ({
                                                                        ...prev,
                                                                        [row.student_id]: {
                                                                            ...prev[row.student_id],
                                                                            is_excluded: e.target.checked,
                                                                        },
                                                                    }))
                                                                }
                                                                className="h-3.5 w-3.5 rounded border-slate-300 text-rose-600"
                                                            />
                                                            <span>Kecualikan</span>
                                                        </label>
                                                    </div>
                                                </td>
                                            </tr>
                                        );
                                    })
                                )}
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            {/* Modal Konfirmasi Simpan */}
            {showConfirmModal && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4">
                    <div className="w-full max-w-md rounded-2xl bg-white p-6 shadow-xl dark:bg-slate-900">
                        <div className="flex items-start gap-3">
                            <ShieldAlert className="mt-0.5 h-6 w-6 shrink-0 text-amber-500" />
                            <div>
                                <h3 className="text-base font-bold text-slate-900 dark:text-slate-100">
                                    Terapkan & Simpan Katrol Nilai?
                                </h3>
                                <p className="mt-1 text-sm text-slate-600 dark:text-slate-400">
                                    Nilai hasil penyesuaian akan digunakan sebagai <strong>Nilai Akhir Rapor</strong> untuk kelas dan mata pelajaran ini. Deskripsi capaian kompetensi tetap mengacu pada nilai sumatif asli per TP.
                                </p>
                            </div>
                        </div>
                        <div className="mt-5 flex justify-end gap-2">
                            <button
                                type="button"
                                onClick={() => setShowConfirmModal(false)}
                                className="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50 dark:border-slate-700 dark:text-slate-300"
                            >
                                Batal
                            </button>
                            <button
                                type="button"
                                disabled={saving}
                                onClick={handleApply}
                                className="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700 disabled:opacity-50"
                            >
                                {saving ? 'Menyimpan...' : 'Ya, Simpan ke Rapor'}
                            </button>
                        </div>
                    </div>
                </div>
            )}

            {/* Modal Cek Sinkronisasi Siswa */}
            {showSyncModal && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4">
                    <div className="max-h-[90vh] w-full max-w-2xl overflow-y-auto rounded-2xl bg-white p-6 shadow-xl dark:bg-slate-900">
                        <div className="flex items-center justify-between border-b border-slate-200 pb-3 dark:border-slate-800">
                            <h3 className="text-base font-bold text-slate-900 dark:text-slate-100">
                                Cek Sinkronisasi Siswa (LMS vs e-Rapor / Dapodik)
                            </h3>
                            <button type="button" onClick={() => setShowSyncModal(false)} className="p-1 text-slate-500 hover:text-slate-800">
                                <X className="h-5 w-5" />
                            </button>
                        </div>

                        <form onSubmit={handleSyncSubmit} className="mt-4 space-y-4">
                            <div>
                                <label className="mb-1 block text-xs font-medium text-slate-600 dark:text-slate-400">
                                    Unggah Daftar Siswa e-Rapor / Dapodik (.xlsx, .xls, .csv)
                                </label>
                                <input
                                    type="file"
                                    accept=".xlsx,.xls,.csv,.txt"
                                    onChange={(e) => setSyncFile(e.target.files?.[0] ?? null)}
                                    className="w-full rounded-lg border border-slate-300 p-2 text-sm dark:border-slate-700 dark:bg-slate-800"
                                />
                            </div>
                            <div className="flex justify-end gap-2">
                                <button
                                    type="submit"
                                    disabled={!syncFile || syncLoading}
                                    className="inline-flex items-center gap-2 rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700 disabled:opacity-50"
                                >
                                    <Upload className="h-4 w-4" />
                                    <span>{syncLoading ? 'Memeriksa...' : 'Bandingkan Daftar Siswa'}</span>
                                </button>
                            </div>
                        </form>

                        {syncResult && (
                            <div className="mt-5 space-y-4 border-t border-slate-200 pt-4 dark:border-slate-800">
                                <div className="grid grid-cols-3 gap-3 text-center">
                                    <div className="rounded-lg bg-slate-50 p-3 dark:bg-slate-800">
                                        <div className="text-xs text-slate-500">Total LMS</div>
                                        <div className="text-lg font-bold">{syncResult.total_lms}</div>
                                    </div>
                                    <div className="rounded-lg bg-slate-50 p-3 dark:bg-slate-800">
                                        <div className="text-xs text-slate-500">Total e-Rapor</div>
                                        <div className="text-lg font-bold">{syncResult.total_erapor}</div>
                                    </div>
                                    <div className="rounded-lg bg-emerald-50 p-3 dark:bg-emerald-950/30">
                                        <div className="text-xs text-emerald-700">Cocok</div>
                                        <div className="text-lg font-bold text-emerald-700">{syncResult.matched_count}</div>
                                    </div>
                                </div>

                                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                    <div className="rounded-xl border border-amber-200 p-3 dark:border-amber-900">
                                        <h4 className="text-xs font-bold text-amber-800 dark:text-amber-300">
                                            Ada di LMS, Tidak Ada di e-Rapor ({syncResult.only_in_lms.length})
                                        </h4>
                                        <ul className="mt-2 max-h-40 space-y-1 overflow-y-auto text-xs">
                                            {syncResult.only_in_lms.length === 0 ? (
                                                <li className="text-slate-400">Tidak ada selisih.</li>
                                            ) : (
                                                syncResult.only_in_lms.map((s) => (
                                                    <li key={s.id} className="flex justify-between gap-2">
                                                        <span>{s.name}</span>
                                                        <span className="font-mono text-slate-500">{s.nisn}</span>
                                                    </li>
                                                ))
                                            )}
                                        </ul>
                                    </div>
                                    <div className="rounded-xl border border-rose-200 p-3 dark:border-rose-900">
                                        <h4 className="text-xs font-bold text-rose-800 dark:text-rose-300">
                                            Ada di e-Rapor, Tidak Ada di LMS ({syncResult.only_in_erapor.length})
                                        </h4>
                                        <ul className="mt-2 max-h-40 space-y-1 overflow-y-auto text-xs">
                                            {syncResult.only_in_erapor.length === 0 ? (
                                                <li className="text-slate-400">Tidak ada selisih.</li>
                                            ) : (
                                                syncResult.only_in_erapor.map((s, i) => (
                                                    <li key={i} className="flex justify-between gap-2">
                                                        <span>{s.name}</span>
                                                        <span className="font-mono text-slate-500">{s.nisn}</span>
                                                    </li>
                                                ))
                                            )}
                                        </ul>
                                    </div>
                                </div>
                            </div>
                        )}
                    </div>
                </div>
            )}
        </AppLayout>
    );
}
