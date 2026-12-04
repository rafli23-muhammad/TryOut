@extends('layouts.cemerlang')

@section('title', 'Dashboard Siswa - Bimbel Cemerlang')

@section('content')
<div class="max-w-7xl mx-auto px-3 sm:px-6 lg:px-8 py-6 sm:py-10 space-y-6 sm:space-y-8">

    <!-- Profile & Welcome Banner -->
    <div class="bg-gradient-to-r from-[#1F366A] to-[#132347] text-white rounded-2xl sm:rounded-3xl p-5 sm:p-8 shadow-xl border-2 sm:border-4 border-[#FFBE2A] flex flex-col md:flex-row items-start md:items-center justify-between gap-4 sm:gap-6">
        <div class="flex items-center space-x-3.5 sm:space-x-5 min-w-0">
            <div class="w-14 h-14 sm:w-20 sm:h-20 rounded-2xl sm:rounded-3xl overflow-hidden bg-[#FFBE2A] text-[#1F366A] font-black text-xl sm:text-3xl flex items-center justify-center shadow-lg border-2 border-white/20 flex-shrink-0">
                @if(session('student_avatar'))
                    <img src="{{ asset(session('student_avatar')) }}" alt="Foto Siswa" class="w-full h-full object-cover">
                @else
                    {{ strtoupper(substr(session('student_name', 'S'), 0, 1)) }}
                @endif
            </div>
            <div class="min-w-0">
                <div class="flex flex-wrap items-center gap-2 mb-1">
                    <span class="text-[10px] sm:text-xs font-bold text-[#FFBE2A] uppercase tracking-wider block">Panel Siswa Terdaftar</span>
                    @if(session('student_type') === 'bimbel' || \App\Services\BimbelTokenService::isBimbelStudent(session('student_id')))
                        <span class="inline-flex items-center gap-1 bg-emerald-500 text-white text-[10px] font-black px-2.5 py-0.5 rounded-full uppercase tracking-wider shadow-sm">
                            <i class="fa-solid fa-graduation-cap"></i> Siswa Bimbel Resmi (Akses Gratis)
                        </span>
                    @else
                        <span class="inline-flex items-center gap-1 bg-amber-400 text-[#1F366A] text-[10px] font-black px-2.5 py-0.5 rounded-full uppercase tracking-wider shadow-sm">
                            <i class="fa-solid fa-user"></i> Siswa Umum
                        </span>
                        <a href="{{ url('/student/profile') }}#token-card" class="text-[10px] font-extrabold text-[#FFBE2A] underline hover:text-white transition">
                            <i class="fa-solid fa-key mr-0.5"></i> Punya Token Bimbel? Klaim di sini
                        </a>
                    @endif
                </div>
                <h1 class="text-xl sm:text-3xl font-extrabold font-serif truncate">{{ session('student_name') }}</h1>
                <p class="text-xs sm:text-sm text-slate-300 mt-1 flex flex-wrap items-center gap-2 sm:gap-3">
                    <span class="truncate"><i class="fa-solid fa-envelope mr-1 text-[#FFBE2A]"></i>{{ session('student_email') }}</span>
                    <span><i class="fa-solid fa-phone mr-1 text-[#FFBE2A]"></i>{{ session('student_phone', '-') }}</span>
                    <span><i class="fa-solid fa-school mr-1 text-[#FFBE2A]"></i>{{ session('student_school', '-') }}</span>
                </p>
            </div>
        </div>
        <div class="w-full md:w-auto">
            <a href="{{ url('/student/catalog') }}" class="btn-cemerlang-yellow text-xs font-extrabold px-5 py-3 rounded-xl shadow flex items-center justify-center w-full md:w-auto">
                <i class="fa-solid fa-cart-plus mr-2"></i> Tambah Paket Try Out
            </a>
        </div>
    </div>

    <!-- 1. Enrolled & Active Packages -->
    <div>
        <div class="flex items-center justify-between mb-4">
            <h2 class="text-xl font-black font-serif text-[#1F366A] flex items-center">
                <i class="fa-solid fa-circle-check text-emerald-600 mr-2"></i> Paket Try Out Aktif Saya
            </h2>
            <span class="text-xs font-bold text-slate-500">{{ $enrolledPackages->count() }} Paket Siap Dikerjakan</span>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-3 gap-6">
            @forelse($enrolledPackages as $pkg)
                @php
                    $qCount = $questionsCount->get($pkg['id'], 0);
                    $pkgCat = \App\Services\TryoutDataStore::normalizeCategory($pkg['category'] ?? '', $pkg['title'] ?? '');
                    $attMeta = ($attemptsByPackage ?? [])[$pkg['id']] ?? ['used' => 0, 'max' => (int)($pkg['max_attempts'] ?? 2), 'in_progress' => null, 'latest_submitted' => null];
                    $attUsed = $attMeta['used'];
                    $attMax = $attMeta['max'];
                    $limitReached = ($attUsed >= $attMax) && empty($attMeta['in_progress']);
                    $latestSubmitted = $attMeta['latest_submitted'];
                @endphp
                <div class="bg-white rounded-3xl p-6 shadow-md border-2 {{ $limitReached ? 'border-slate-300' : 'border-emerald-400' }} hover:shadow-xl transition flex flex-col justify-between">
                    <div>
                        <div class="flex items-center justify-between gap-2 mb-3">
                            <span class="bg-[#1F366A] text-[#FFBE2A] text-[10px] font-extrabold px-3 py-1 rounded-full uppercase tracking-wider">
                                {{ $pkgCat }}
                            </span>
                            <span class="text-[11px] font-extrabold {{ $limitReached ? 'text-slate-700 bg-slate-100' : 'text-emerald-700 bg-emerald-50' }} px-2.5 py-1 rounded-full">
                                <i class="fa-solid {{ $limitReached ? 'fa-check-double' : 'fa-rotate-right' }} mr-1"></i>
                                Kesempatan: {{ $attUsed }}/{{ $attMax }}
                            </span>
                        </div>
                        <h3 class="text-lg font-black text-[#1F366A] font-serif mb-2 line-clamp-2">{{ $pkg['title'] }}</h3>
                        <p class="text-xs text-slate-600 line-clamp-2 mb-4">{{ $pkg['description'] }}</p>

                        <div class="bg-[#FFF7E9] p-3 rounded-2xl border border-amber-200/60 grid grid-cols-2 gap-2 text-xs mb-4">
                            <div>
                                <span class="text-[10px] text-slate-500 block">Durasi Ujian:</span>
                                <span class="font-bold text-[#1F366A]">{{ $pkg['duration_minutes'] }} Menit</span>
                            </div>
                            <div>
                                <span class="text-[10px] text-slate-500 block">Total Soal:</span>
                                <span class="font-bold text-[#1F366A]">{{ $qCount }} Butir</span>
                            </div>
                            <div>
                                <span class="text-[10px] text-slate-500 block">Passing Grade:</span>
                                <span class="font-bold text-emerald-700">{{ $pkg['passing_grade'] > 100 ? $pkg['passing_grade'] . ' Poin' : $pkg['passing_grade'] . '%' }}</span>
                            </div>
                            <div>
                                <span class="text-[10px] text-slate-500 block">Maks. Pengerjaan:</span>
                                <span class="font-bold text-[#1F366A]">{{ $attMax }}x (Kunci Aktif)</span>
                            </div>
                        </div>
                    </div>

                    <div class="space-y-2">
                        @if(!empty($attMeta['in_progress']))
                            <a href="{{ url('/exam/' . $pkg['id']) }}" class="btn-cemerlang-yellow w-full py-3 rounded-xl font-extrabold text-xs text-center block shadow">
                                <i class="fa-solid fa-play mr-1.5"></i> Lanjutkan Ujian
                            </a>
                        @elseif($limitReached)
                            <div class="w-full py-2.5 px-3 rounded-xl bg-slate-100 border border-slate-200 text-slate-600 font-extrabold text-xs text-center">
                                <i class="fa-solid fa-lock mr-1"></i> Batas Pengerjaan ({{ $attUsed }}/{{ $attMax }}) Tercapai
                            </div>
                        @else
                            <a href="{{ url('/exam/' . $pkg['id']) }}" class="btn-cemerlang-yellow w-full py-3 rounded-xl font-extrabold text-xs text-center block shadow">
                                <i class="fa-solid fa-play mr-1.5"></i> {{ $attUsed > 0 ? 'Kerjakan Ulang (Kesempatan ' . ($attUsed + 1) . '/' . $attMax . ')' : 'Mulai Ujian Sekarang' }}
                            </a>
                        @endif

                        @if($latestSubmitted)
                            <a href="{{ url('/exam/' . $latestSubmitted['id'] . '/result') }}" class="w-full py-2.5 rounded-xl border-2 border-[#1F366A] text-[#1F366A] hover:bg-[#1F366A] hover:text-white font-extrabold text-xs text-center block transition">
                                <i class="fa-solid fa-key mr-1.5 text-[#FFBE2A]"></i> Lihat Kunci Jawaban &amp; Hasil
                            </a>
                        @endif
                    </div>
                </div>
            @empty
                <div class="col-span-3 bg-white rounded-3xl p-8 text-center border-2 border-dashed border-slate-300">
                    <i class="fa-solid fa-graduation-cap text-4xl text-slate-300 mb-2"></i>
                    <h3 class="font-bold text-slate-700 text-sm">Belum ada paket try out yang aktif</h3>
                    <p class="text-xs text-slate-500 mb-4">Ambil paket simulasi gratis atau lakukan checkout untuk memulai try out.</p>
                    <a href="{{ url('/student/catalog') }}" class="btn-cemerlang-navy text-xs font-bold px-4 py-2 rounded-xl">
                        Buka Katalog Paket
                    </a>
                </div>
            @endforelse
        </div>
    </div>

    <!-- 1.5 Grafik Perkembangan & Analisis Nilai Saya -->
    @php
        $scData = $scoreChartData ?? ['count' => 0, 'avg_score' => 0, 'max_score' => 0, 'passed_count' => 0, 'labels' => [], 'scores' => [], 'passing_grades' => [], 'meta' => [], 'category_labels' => ['SNBT','TKA SD','TKA SMP','TKA SMA'], 'category_scores' => [0,0,0,0]];
    @endphp
    <div>
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 mb-4">
            <h2 class="text-xl font-black font-serif text-[#1F366A] flex items-center">
                <i class="fa-solid fa-chart-area text-[#FFBE2A] mr-2"></i> Grafik Perkembangan &amp; Analisis Nilai
            </h2>
            <span class="text-xs font-bold text-slate-500">Evaluasi Skor IRT dari Waktu ke Waktu</span>
        </div>

        <div class="grid grid-cols-2 sm:grid-cols-4 gap-4 mb-5">
            <div class="bg-white rounded-2xl p-4 border border-slate-200 shadow-sm">
                <span class="text-[10px] font-extrabold text-slate-500 uppercase tracking-wider block">Rata-rata Skor</span>
                <div class="text-2xl font-black text-[#1F366A] mt-1">{{ $scData['avg_score'] }}</div>
            </div>
            <div class="bg-white rounded-2xl p-4 border border-amber-300 bg-amber-50/40 shadow-sm">
                <span class="text-[10px] font-extrabold text-amber-800 uppercase tracking-wider block">Skor Tertinggi</span>
                <div class="text-2xl font-black text-amber-700 mt-1">{{ $scData['max_score'] }}</div>
            </div>
            <div class="bg-white rounded-2xl p-4 border border-emerald-300 bg-emerald-50/40 shadow-sm">
                <span class="text-[10px] font-extrabold text-emerald-800 uppercase tracking-wider block">Lulus Passing Grade</span>
                <div class="text-2xl font-black text-emerald-700 mt-1">{{ $scData['passed_count'] }} <span class="text-xs font-bold text-slate-400">/ {{ $scData['count'] }}</span></div>
            </div>
            <div class="bg-white rounded-2xl p-4 border border-slate-200 shadow-sm">
                <span class="text-[10px] font-extrabold text-slate-500 uppercase tracking-wider block">Total Selesai</span>
                <div class="text-2xl font-black text-[#1F366A] mt-1">{{ $scData['count'] }} <span class="text-xs font-bold text-slate-400">Sesi</span></div>
            </div>
        </div>

        @if($scData['count'] > 0)
            <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
                <div class="lg:col-span-2 bg-white rounded-3xl p-5 sm:p-6 shadow-md border border-slate-200">
                    <div class="flex items-center justify-between mb-3">
                        <h3 class="text-sm font-black text-[#1F366A]">Tren Skor Try Out vs Target Passing Grade</h3>
                        <span class="text-[10px] font-bold px-2.5 py-1 rounded-full bg-blue-50 text-[#1F366A]">Skala IRT</span>
                    </div>
                    <div class="relative h-64">
                        <canvas id="studentScoreTrendChart"></canvas>
                    </div>
                </div>
                <div class="bg-white rounded-3xl p-5 sm:p-6 shadow-md border border-slate-200">
                    <div class="flex items-center justify-between mb-3">
                        <h3 class="text-sm font-black text-[#1F366A]">Skor Terbaik per Program</h3>
                        <span class="text-[10px] font-bold px-2.5 py-1 rounded-full bg-amber-50 text-amber-800">SNBT &amp; TKA</span>
                    </div>
                    <div class="relative h-64">
                        <canvas id="studentCategoryBestChart"></canvas>
                    </div>
                </div>
            </div>
        @else
            <div class="bg-white rounded-3xl p-8 text-center border border-slate-200 shadow-sm">
                <i class="fa-solid fa-chart-line text-4xl text-slate-300 mb-2"></i>
                <h3 class="text-sm font-bold text-slate-700">Grafik Nilai Belum Tersedia</h3>
                <p class="text-xs text-slate-500 mt-1">Selesaikan minimal 1 paket try out untuk melihat grafik perkembangan nilai IRT Anda.</p>
            </div>
        @endif
    </div>

    <!-- 2. Exam History & Evaluation Results -->
    <div>
        <div class="flex items-center justify-between mb-4">
            <h2 class="text-xl font-black font-serif text-[#1F366A] flex items-center">
                <i class="fa-solid fa-chart-line text-[#FFBE2A] mr-2"></i> Riwayat & Hasil Evaluasi Ujian
            </h2>
            <span class="text-xs font-bold text-slate-500">{{ $attempts->count() }} Sesi Tercatat</span>
        </div>

        <div class="bg-white rounded-3xl shadow-md border border-slate-200 overflow-hidden">
            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs sm:text-sm">
                    <thead class="bg-[#1F366A] text-white text-xs uppercase font-extrabold tracking-wider">
                        <tr>
                            <th class="py-3.5 px-4">Paket Try Out</th>
                            <th class="py-3.5 px-4">Waktu Selesai</th>
                            <th class="py-3.5 px-4 text-center">Skor Akhir</th>
                            <th class="py-3.5 px-4 text-center">Passing Grade</th>
                            <th class="py-3.5 px-4 text-center">Status Kelulusan</th>
                            <th class="py-3.5 px-4 text-right">Aksi</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 font-medium">
                        @forelse($attempts as $att)
                            @php
                                $pkg = $packages->get($att['package_id']);
                                $isPassed = !empty($att['is_passed']);
                                $isSubmitted = ($att['status'] ?? '') === 'submitted';
                            @endphp
                            <tr class="hover:bg-slate-50 transition">
                                <td class="py-4 px-4 font-bold text-[#1F366A]">
                                    <div class="flex items-center gap-2 flex-wrap">
                                        <span>{{ $att['package_title'] ?? ($pkg['title'] ?? 'Try Out') }}</span>
                                        @if(!empty($att['attempt_number']))
                                            <span class="text-[10px] font-black bg-blue-50 text-[#1F366A] border border-blue-200 px-2 py-0.5 rounded-full">
                                                Percobaan #{{ $att['attempt_number'] }}
                                            </span>
                                        @endif
                                    </div>
                                    <div class="text-[11px] text-slate-500 font-normal mt-0.5">
                                        Benar: <span class="text-emerald-600 font-bold">{{ $att['correct_count'] ?? 0 }}</span> | Salah: <span class="text-rose-600 font-bold">{{ $att['wrong_count'] ?? 0 }}</span>
                                    </div>
                                </td>
                                <td class="py-4 px-4 text-xs text-slate-600">
                                    {{ $att['finished_at'] ?? $att['started_at'] }}
                                </td>
                                <td class="py-4 px-4 text-center">
                                    @if($isSubmitted)
                                        <span class="text-base font-extrabold text-[#1F366A]">{{ $att['score'] }}</span>
                                        <span class="text-[10px] text-slate-400 block">/ {{ ($att['score'] ?? 0) > 100 || ($att['passing_grade'] ?? 0) > 100 ? '1000' : '100' }}</span>
                                    @else
                                        <span class="text-xs text-amber-600 font-bold bg-amber-50 px-2 py-1 rounded">Sedang Berlangsung</span>
                                    @endif
                                </td>
                                <td class="py-4 px-4 text-center font-bold text-slate-700">
                                    @php $pgVal = $att['passing_grade'] ?? ($pkg['passing_grade'] ?? 650); @endphp
                                    {{ $pgVal > 100 ? $pgVal . ' Poin' : $pgVal . '%' }}
                                </td>
                                <td class="py-4 px-4 text-center">
                                    @if($isSubmitted)
                                        @if($isPassed)
                                            <span class="inline-flex items-center px-3 py-1 rounded-full text-xs font-black bg-emerald-100 text-emerald-800 border border-emerald-300">
                                                <i class="fa-solid fa-trophy mr-1.5 text-amber-500"></i> LULUS
                                            </span>
                                        @else
                                            <span class="inline-flex items-center px-3 py-1 rounded-full text-xs font-black bg-rose-100 text-rose-800 border border-rose-300">
                                                <i class="fa-solid fa-triangle-exclamation mr-1.5"></i> BELUM LULUS
                                            </span>
                                        @endif
                                    @else
                                        <span class="text-xs text-slate-500">-</span>
                                    @endif
                                </td>
                                <td class="py-4 px-4 text-right">
                                    @if($isSubmitted)
                                        <a href="{{ url('/exam/' . $att['id'] . '/result') }}" class="btn-cemerlang-navy text-xs font-bold px-3 py-1.5 rounded-lg shadow inline-flex items-center">
                                            <i class="fa-solid fa-key mr-1.5 text-[#FFBE2A]"></i> Kunci Jawaban &amp; Pembahasan
                                        </a>
                                    @else
                                        <a href="{{ url('/exam/' . $att['package_id']) }}" class="btn-cemerlang-yellow text-xs font-bold px-3 py-1.5 rounded-lg shadow inline-flex items-center">
                                            Lanjutkan Ujian
                                        </a>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="py-8 text-center text-xs text-slate-400">
                                    Belum ada riwayat pengerjaan ujian.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- 3. Transactions / Order History -->
    <div>
        <div class="flex items-center justify-between mb-4">
            <h2 class="text-xl font-black font-serif text-[#1F366A] flex items-center">
                <i class="fa-solid fa-receipt text-[#1F366A] mr-2"></i> Status Transaksi & Pembayaran
            </h2>
        </div>

        <div class="bg-white rounded-3xl shadow-md border border-slate-200 overflow-hidden">
            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs sm:text-sm">
                    <thead class="bg-slate-100 text-slate-700 text-xs uppercase font-extrabold">
                        <tr>
                            <th class="py-3 px-4">No. Transaksi</th>
                            <th class="py-3 px-4">Paket Try Out</th>
                            <th class="py-3 px-4">Metode & Nominal</th>
                            <th class="py-3 px-4">Tanggal</th>
                            <th class="py-3 px-4 text-center">Status Akses</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 font-medium">
                        @forelse($orders as $ord)
                            <tr class="hover:bg-slate-50">
                                <td class="py-3.5 px-4 font-mono font-bold text-xs text-slate-600">
                                    {{ $ord['id'] }}
                                </td>
                                <td class="py-3.5 px-4 font-bold text-[#1F366A]">
                                    {{ $ord['package_title'] }}
                                </td>
                                <td class="py-3.5 px-4 text-xs">
                                    <span class="block text-slate-600">{{ $ord['payment_method'] ?? 'Transfer' }}</span>
                                    <span class="font-bold text-[#1F366A]">
                                        {{ $ord['amount'] == 0 ? 'GRATIS' : 'Rp ' . number_format($ord['amount'], 0, ',', '.') }}
                                    </span>
                                </td>
                                <td class="py-3.5 px-4 text-xs text-slate-500">
                                    {{ $ord['created_at'] }}
                                </td>
                                <td class="py-3.5 px-4 text-center">
                                    @if($ord['status'] === 'approved')
                                        <span class="px-3 py-1 rounded-full text-xs font-black bg-emerald-100 text-emerald-800">
                                            <i class="fa-solid fa-check mr-1"></i> Disetujui (Aktif)
                                        </span>
                                    @elseif($ord['status'] === 'pending')
                                        <span class="px-3 py-1 rounded-full text-xs font-black bg-amber-100 text-amber-800">
                                            <i class="fa-solid fa-hourglass-half mr-1"></i> Menunggu Verifikasi Admin
                                        </span>
                                    @else
                                        <span class="px-3 py-1 rounded-full text-xs font-black bg-rose-100 text-rose-800">
                                            <i class="fa-solid fa-xmark mr-1"></i> Ditolak
                                        </span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5" class="py-6 text-center text-xs text-slate-400">
                                    Belum ada transaksi pembelian paket.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

@if(($scoreChartData['count'] ?? 0) > 0)
@push('scripts')
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.4/dist/chart.umd.min.js"></script>
<script>
    document.addEventListener('DOMContentLoaded', function() {
        const labels = @json($scoreChartData['labels']);
        const scores = @json($scoreChartData['scores']);
        const passingGrades = @json($scoreChartData['passing_grades']);
        const meta = @json($scoreChartData['meta']);

        const trendCtx = document.getElementById('studentScoreTrendChart');
        if (trendCtx) {
            const ctx = trendCtx.getContext('2d');
            const gradient = ctx.createLinearGradient(0, 0, 0, 260);
            gradient.addColorStop(0, 'rgba(31, 54, 106, 0.28)');
            gradient.addColorStop(1, 'rgba(31, 54, 106, 0.01)');

            new Chart(trendCtx, {
                type: 'line',
                data: {
                    labels: labels,
                    datasets: [
                        {
                            label: 'Skor IRT Anda',
                            data: scores,
                            borderColor: '#1F366A',
                            backgroundColor: gradient,
                            borderWidth: 3,
                            pointBackgroundColor: '#FFBE2A',
                            pointBorderColor: '#1F366A',
                            pointBorderWidth: 2,
                            pointRadius: 5,
                            pointHoverRadius: 7,
                            fill: true,
                            tension: 0.32
                        },
                        {
                            label: 'Target Passing Grade',
                            data: passingGrades,
                            borderColor: '#10B981',
                            borderWidth: 2,
                            borderDash: [6, 5],
                            pointRadius: 3,
                            fill: false,
                            tension: 0.2
                        }
                    ]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: {
                        legend: {
                            position: 'bottom',
                            labels: { font: { size: 11, weight: 'bold' } }
                        },
                        tooltip: {
                            callbacks: {
                                title: function(items) {
                                    const i = items[0].dataIndex;
                                    return meta[i] ? (meta[i].title + ' (Percobaan #' + meta[i].attempt + ')') : items[0].label;
                                },
                                afterBody: function(items) {
                                    const i = items[0].dataIndex;
                                    if (!meta[i]) return [];
                                    return [
                                        'Akurasi: ' + meta[i].accuracy + '%',
                                        'Status: ' + (meta[i].passed ? 'LULUS' : 'BELUM LULUS'),
                                        'Waktu: ' + meta[i].date
                                    ];
                                }
                            }
                        }
                    },
                    scales: {
                        y: {
                            beginAtZero: true,
                            suggestedMax: 1000,
                            grid: { color: 'rgba(148, 163, 184, 0.15)' }
                        },
                        x: {
                            grid: { display: false },
                            ticks: { font: { size: 10 } }
                        }
                    }
                }
            });
        }

        const catCtx = document.getElementById('studentCategoryBestChart');
        if (catCtx) {
            new Chart(catCtx, {
                type: 'bar',
                data: {
                    labels: @json($scoreChartData['category_labels']),
                    datasets: [{
                        label: 'Skor Terbaik',
                        data: @json($scoreChartData['category_scores']),
                        backgroundColor: ['#1F366A', '#E11D48', '#1D4ED8', '#059669'],
                        borderRadius: 8,
                        maxBarThickness: 42
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: {
                        legend: { display: false }
                    },
                    scales: {
                        y: {
                            beginAtZero: true,
                            suggestedMax: 1000,
                            grid: { color: 'rgba(148, 163, 184, 0.15)' }
                        },
                        x: {
                            grid: { display: false },
                            ticks: { font: { size: 11, weight: 'bold' } }
                        }
                    }
                }
            });
        }
    });
</script>
@endpush
@endif
@endsection
