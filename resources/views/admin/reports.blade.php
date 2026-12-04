@extends('layouts.admin')

@section('title', 'Laporan & Rekapitulasi Nilai - Bimbel Cemerlang')
@section('header_title', 'Laporan & Rekapitulasi Nilai Ujian')

@section('content')
<div class="space-y-6">

    <!-- Header Actions & Filters -->
    <div class="bg-white p-6 rounded-3xl shadow-sm border border-slate-200 flex flex-col md:flex-row items-center justify-between gap-4">
        <div>
            <h3 class="text-lg font-black font-serif text-[#1F366A]">Rekapitulasi Nilai Seluruh Peserta</h3>
            <p class="text-xs text-slate-500">Pantau performa kelulusan siswa dan unduh rekap nilai lengkap dalam format Excel (.xlsx) atau CSV.</p>
        </div>

        <div class="flex flex-wrap items-center gap-3">
            <!-- Filter Package Dropdown -->
            <form method="GET" action="{{ url('/admin/reports') }}" class="flex items-center space-x-2">
                <label class="text-xs font-bold text-slate-600">Paket:</label>
                <select name="package_id" onchange="this.form.submit()" class="px-3 py-2 rounded-xl border border-slate-300 text-xs font-semibold focus:outline-none focus:ring-2 focus:ring-[#FFBE2A]">
                    <option value="all">Semua Paket Try Out</option>
                    @foreach($packages as $pkg)
                        <option value="{{ $pkg['id'] }}" {{ $packageFilter === $pkg['id'] ? 'selected' : '' }}>
                            {{ $pkg['title'] }}
                        </option>
                    @endforeach
                </select>
            </form>

            <!-- Export Buttons -->
            <a href="{{ url('/admin/reports/export/excel?package_id=' . $packageFilter) }}" class="px-4 py-2.5 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-black shadow flex items-center transition">
                <i class="fa-solid fa-file-excel mr-2"></i> Ekspor Excel (.xlsx)
            </a>

            <a href="{{ url('/admin/reports/export/csv?package_id=' . $packageFilter) }}" class="px-4 py-2.5 rounded-xl border border-slate-300 bg-slate-50 hover:bg-slate-100 text-slate-700 text-xs font-black shadow-sm flex items-center transition">
                <i class="fa-solid fa-file-csv mr-2 text-slate-600"></i> Ekspor CSV
            </a>
        </div>
    </div>

    <!-- Grafik & Statistik Nilai Peserta -->
    @php
        $rStats = $reportStats ?? ['count' => 0, 'avg_score' => 0, 'max_score' => 0, 'min_score' => 0, 'pass_rate' => 0, 'passed_count' => 0, 'failed_count' => 0, 'dist_labels' => [], 'dist_values' => []];
    @endphp
    <div class="grid grid-cols-2 sm:grid-cols-4 gap-4">
        <div class="bg-white rounded-2xl p-4 border border-slate-200 shadow-sm">
            <span class="text-[10px] font-extrabold text-slate-500 uppercase tracking-wider block">Rata-rata Skor</span>
            <div class="text-2xl font-black text-[#1F366A] mt-1">{{ $rStats['avg_score'] }}</div>
        </div>
        <div class="bg-white rounded-2xl p-4 border border-emerald-300 bg-emerald-50/40 shadow-sm">
            <span class="text-[10px] font-extrabold text-emerald-800 uppercase tracking-wider block">Skor Tertinggi</span>
            <div class="text-2xl font-black text-emerald-700 mt-1">{{ $rStats['max_score'] }}</div>
        </div>
        <div class="bg-white rounded-2xl p-4 border border-rose-200 bg-rose-50/40 shadow-sm">
            <span class="text-[10px] font-extrabold text-rose-800 uppercase tracking-wider block">Skor Terendah</span>
            <div class="text-2xl font-black text-rose-700 mt-1">{{ $rStats['min_score'] }}</div>
        </div>
        <div class="bg-white rounded-2xl p-4 border border-amber-300 bg-amber-50/40 shadow-sm">
            <span class="text-[10px] font-extrabold text-amber-800 uppercase tracking-wider block">Tingkat Kelulusan</span>
            <div class="text-2xl font-black text-amber-700 mt-1">{{ $rStats['pass_rate'] }}%</div>
        </div>
    </div>

    @if($rStats['count'] > 0)
        <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
            <div class="lg:col-span-2 bg-white rounded-3xl p-6 shadow-sm border border-slate-200">
                <div class="flex items-center justify-between mb-3">
                    <h4 class="text-sm font-black text-[#1F366A]">Grafik Distribusi Rentang Skor IRT Siswa</h4>
                    <span class="text-[10px] font-bold px-2.5 py-1 rounded-full bg-blue-50 text-[#1F366A]">{{ $rStats['count'] }} Peserta</span>
                </div>
                <div class="relative h-60">
                    <canvas id="adminReportDistributionChart"></canvas>
                </div>
            </div>
            <div class="bg-white rounded-3xl p-6 shadow-sm border border-slate-200">
                <div class="flex items-center justify-between mb-3">
                    <h4 class="text-sm font-black text-[#1F366A]">Rasio Kelulusan</h4>
                    <span class="text-[10px] font-bold px-2.5 py-1 rounded-full bg-emerald-50 text-emerald-800">Passing Grade</span>
                </div>
                <div class="relative h-60">
                    <canvas id="adminReportPassDoughnutChart"></canvas>
                </div>
            </div>
        </div>
    @endif

    <!-- Scores Table -->
    <div class="bg-white rounded-3xl shadow-sm border border-slate-200 overflow-hidden">
        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs sm:text-sm">
                <thead class="bg-[#1F366A] text-white text-xs uppercase font-extrabold tracking-wider">
                    <tr>
                        <th class="py-3.5 px-4 text-center">No</th>
                        <th class="py-3.5 px-4">Nama Siswa</th>
                        <th class="py-3.5 px-4">Paket Try Out</th>
                        <th class="py-3.5 px-4 text-center">Statistik (B/S/K)</th>
                        <th class="py-3.5 px-4 text-center">Skor Akhir</th>
                        <th class="py-3.5 px-4 text-center">Passing Grade</th>
                        <th class="py-3.5 px-4 text-center">Status Kelulusan</th>
                        <th class="py-3.5 px-4 text-center">Pelanggaran</th>
                        <th class="py-3.5 px-4 text-right">Waktu Selesai</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 font-medium">
                    @forelse($sessions as $index => $s)
                        @php $isPassed = !empty($s['is_passed']); @endphp
                        <tr class="hover:bg-slate-50 transition">
                            <td class="py-3.5 px-4 text-center font-bold text-slate-500">{{ $index + 1 }}</td>
                            <td class="py-3.5 px-4">
                                <span class="font-bold text-[#1F366A] block">{{ $s['student_name'] }}</span>
                                <span class="text-[10px] text-slate-400">{{ $s['student_email'] }}</span>
                            </td>
                            <td class="py-3.5 px-4 font-semibold text-slate-700 truncate max-w-[180px]">
                                {{ $s['package_title'] ?? 'Try Out' }}
                            </td>
                            <td class="py-3.5 px-4 text-center text-xs">
                                <span class="text-emerald-700 font-bold">{{ $s['correct_count'] ?? 0 }}</span> /
                                <span class="text-rose-700 font-bold">{{ $s['wrong_count'] ?? 0 }}</span> /
                                <span class="text-slate-400 font-bold">{{ $s['empty_count'] ?? 0 }}</span>
                            </td>
                            <td class="py-3.5 px-4 text-center font-black text-sm text-[#1F366A]">
                                {{ $s['score'] ?? 0 }}
                            </td>
                            <td class="py-3.5 px-4 text-center font-bold text-slate-600">
                                {{ $s['passing_grade'] ?? 70 }}%
                            </td>
                            <td class="py-3.5 px-4 text-center">
                                @if($isPassed)
                                    <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-[11px] font-black bg-emerald-100 text-emerald-800 border border-emerald-300">
                                        <i class="fa-solid fa-trophy mr-1 text-amber-500"></i> LULUS
                                    </span>
                                @else
                                    <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-[11px] font-black bg-rose-100 text-rose-800 border border-rose-300">
                                        <i class="fa-solid fa-triangle-exclamation mr-1"></i> BELUM LULUS
                                    </span>
                                @endif
                            </td>
                            <td class="py-3.5 px-4 text-center font-bold text-slate-700">
                                {{ $s['violation_count'] ?? 0 }}x
                            </td>
                            <td class="py-3.5 px-4 text-right text-xs text-slate-500">
                                {{ substr($s['finished_at'] ?? $s['started_at'], 0, 16) }}
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="9" class="py-8 text-center text-xs text-slate-400">
                                Belum ada data rekapitulasi nilai untuk filter ini.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>

@if(($reportStats['count'] ?? 0) > 0)
@push('scripts')
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.4/dist/chart.umd.min.js"></script>
<script>
    document.addEventListener('DOMContentLoaded', function() {
        const distCtx = document.getElementById('adminReportDistributionChart');
        if (distCtx) {
            new Chart(distCtx, {
                type: 'bar',
                data: {
                    labels: @json($reportStats['dist_labels']),
                    datasets: [{
                        label: 'Jumlah Sesi Ujian',
                        data: @json($reportStats['dist_values']),
                        backgroundColor: ['#F43F5E', '#F59E0B', '#3B82F6', '#10B981', '#1F366A'],
                        borderRadius: 8,
                        maxBarThickness: 48
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: { legend: { display: false } },
                    scales: {
                        y: { beginAtZero: true, ticks: { precision: 0 } },
                        x: { grid: { display: false } }
                    }
                }
            });
        }

        const passCtx = document.getElementById('adminReportPassDoughnutChart');
        if (passCtx) {
            new Chart(passCtx, {
                type: 'doughnut',
                data: {
                    labels: ['Lulus Passing Grade', 'Belum Lulus'],
                    datasets: [{
                        data: [{{ (int) $reportStats['passed_count'] }}, {{ (int) $reportStats['failed_count'] }}],
                        backgroundColor: ['#10B981', '#F43F5E'],
                        borderWidth: 2,
                        borderColor: '#FFFFFF'
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    cutout: '62%',
                    plugins: {
                        legend: { position: 'bottom', labels: { font: { size: 11, weight: 'bold' } } }
                    }
                }
            });
        }
    });
</script>
@endpush
@endif
@endsection
