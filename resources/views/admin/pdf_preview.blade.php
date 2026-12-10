@php
    $sourceLabel = $sourceType ?? 'PDF';
@endphp
@extends('layouts.admin')

@section('title', 'Tinjau Hasil Ekstraksi ' . $sourceLabel . ' - Bimbel Cemerlang')
@section('header_title', 'Tinjau Hasil Ekstraksi Soal ' . $sourceLabel)

@section('content')
<div class="space-y-6">

    <!-- Header Banner & Action Toolbar -->
    <div class="bg-white rounded-3xl p-6 shadow-sm border border-slate-200 flex flex-col md:flex-row items-start md:items-center justify-between gap-4">
        <div>
            <div class="flex flex-wrap items-center gap-2 mb-1">
                <span class="bg-emerald-100 text-emerald-800 text-xs font-black px-3 py-0.5 rounded-full flex items-center">
                    <i class="fa-solid fa-check mr-1.5 text-emerald-600"></i> {{ count($extractedQuestions) }} Soal Ditemukan
                </span>
                <span class="bg-blue-100 text-[#1F366A] text-xs font-black px-3 py-0.5 rounded-full flex items-center">
                    <i class="fa-solid fa-images mr-1.5 text-blue-600"></i> {{ count($extractedImages) }} Gambar Diagram / Ilustrasi
                </span>
                <span class="text-xs text-slate-500 font-bold ml-1">Paket: {{ $package['title'] }}</span>
            </div>
            <h2 class="text-xl font-black font-serif text-[#1F366A]">Tinjau & Verifikasi Soal ({{ $sourceLabel }})</h2>
            <p class="text-xs text-slate-500">Karakter rumus matematika telah dinormalisasi secara otomatis. Anda dapat meninjau gambar ilustrasi dan merapikan pembahasan sebelum disimpan.</p>
        </div>

        <div class="flex flex-wrap items-center gap-2.5">
            <!-- AI Auto-Refine Button -->
            <button type="button" onclick="runAiRefinement()" id="btn-ai-refine" class="px-4 py-2.5 rounded-xl bg-gradient-to-r from-purple-600 via-indigo-600 to-blue-600 hover:from-purple-700 hover:to-blue-700 text-white font-extrabold text-xs shadow-md hover:shadow-lg transition flex items-center">
                <i class="fa-solid fa-wand-magic-sparkles mr-2 text-[#FFBE2A] animate-pulse"></i>
                <span id="btn-ai-text">✨ Rapikan dengan AI</span>
            </button>

            <a href="{{ url('/admin/packages/' . $package['id'] . '/questions') }}" class="px-4 py-2.5 rounded-xl border border-slate-300 text-xs font-bold text-slate-600 hover:bg-slate-50 transition">
                <i class="fa-solid fa-arrow-left mr-1"></i> Kembali ke Bank Soal
            </a>

            <button type="button" onclick="document.getElementById('form-save-pdf-questions').submit()" class="btn-cemerlang-yellow px-5 py-2.5 rounded-xl text-xs font-black shadow flex items-center">
                <i class="fa-solid fa-cloud-arrow-down mr-2"></i> Simpan Semua Soal
            </button>
        </div>
    </div>

    <!-- AI Refine Status Alert Box (Hidden by default) -->
    <div id="ai-status-banner" class="hidden p-4 rounded-2xl bg-purple-50 border border-purple-200 text-xs text-purple-900 flex items-center justify-between shadow-sm">
        <div class="flex items-center space-x-3">
            <div class="w-8 h-8 rounded-xl bg-purple-600 text-white flex items-center justify-center font-bold">
                <i class="fa-solid fa-wand-magic-sparkles text-sm animate-spin"></i>
            </div>
            <div>
                <b class="block font-bold">AI Smart Refiner Aktif</b>
                <span id="ai-status-desc">Sedang merapikan rumus matematika, simbol koordinat, dan struktur pembahasan...</span>
            </div>
        </div>
    </div>

    <!-- Edit Form for Extracted Questions -->
    <form id="form-save-pdf-questions" method="POST" action="{{ url('/admin/packages/' . $package['id'] . '/pdf/save') }}" class="space-y-6">
        @csrf

        @foreach($extractedQuestions as $i => $item)
            @php
                $assignedImage = $item['image'] ?? null;
            @endphp

            <div class="question-row bg-white rounded-3xl p-6 sm:p-7 shadow-sm border-2 border-slate-200/80 space-y-5 transition hover:border-[#1F366A]/40" data-index="{{ $i }}">
                
                <!-- Card Header -->
                @php
                    $qType = $item['type'] ?? 'pg';
                    if (!in_array($qType, ['pg', 'mcma', 'tf', 'matrix_tf'], true)) {
                        $qType = 'pg';
                    }
                    $matrixStmts = $item['statements'] ?? ($qType === 'matrix_tf' && is_array($item['options'] ?? null) ? array_values($item['options']) : []);
                    $matrixCorrect = is_array($item['correct_answer'] ?? null) ? $item['correct_answer'] : [];
                    $correctScalar = is_array($item['correct_answer'] ?? null)
                        ? implode(',', $item['correct_answer'])
                        : (string) ($item['correct_answer'] ?? ($qType === 'tf' ? 'Benar' : 'A'));
                @endphp
                <div class="flex flex-col sm:flex-row items-start sm:items-center justify-between gap-3 pb-4 border-b border-slate-100">
                    <div class="flex items-center space-x-3">
                        <span class="w-9 h-9 rounded-2xl bg-[#1F366A] text-[#FFBE2A] font-black text-sm flex items-center justify-center shadow-sm">
                            {{ $i + 1 }}
                        </span>
                        @if(!empty($item['number']) && (int) $item['number'] !== ($i + 1))
                            <span class="px-2 py-0.5 rounded-lg bg-slate-100 text-slate-600 text-[10px] font-bold">Asli No. {{ $item['number'] }}</span>
                        @endif
                        <div class="flex items-center space-x-2">
                            <label class="text-xs font-bold text-slate-600">Tipe Soal:</label>
                            <select name="questions[{{ $i }}][type]" onchange="handleQuestionTypeChange({{ $i }}, this.value)" class="q-type px-3 py-1.5 rounded-xl border border-slate-300 text-xs font-bold bg-white focus:ring-2 focus:ring-[#FFBE2A] focus:outline-none">
                                <option value="pg" {{ $qType === 'pg' ? 'selected' : '' }}>Pilihan Ganda (PG)</option>
                                <option value="mcma" {{ $qType === 'mcma' ? 'selected' : '' }}>MCMA (Multi-Choice)</option>
                                <option value="tf" {{ $qType === 'tf' ? 'selected' : '' }}>Benar / Salah (TF)</option>
                                <option value="matrix_tf" {{ $qType === 'matrix_tf' ? 'selected' : '' }}>Tabel Benar / Salah Majemuk</option>
                            </select>
                        </div>
                    </div>

                    <div id="key-text-wrap-{{ $i }}" class="{{ in_array($qType, ['pg', 'mcma'], true) ? '' : 'hidden' }} flex items-center space-x-2">
                        <label class="text-xs font-bold text-emerald-800">Kunci Jawaban:</label>
                        <input type="text" id="input-correct-{{ $i }}" name="questions[{{ $i }}][correct_answer]" value="{{ $correctScalar }}" placeholder="{{ $qType === 'mcma' ? 'A,C' : 'A' }}" class="q-correct w-28 px-3 py-1.5 rounded-xl border-2 border-emerald-400 bg-emerald-50 text-xs font-black text-center text-emerald-900 focus:outline-none">
                        <span id="mcma-key-hint-{{ $i }}" class="{{ $qType === 'mcma' ? '' : 'hidden' }} text-[10px] text-purple-700 font-bold bg-purple-50 px-2 py-1 rounded-lg">Pisah koma (A,C)</span>
                    </div>

                    <span id="key-matrix-badge-{{ $i }}" class="{{ $qType === 'matrix_tf' ? '' : 'hidden' }} px-3 py-1 rounded-xl bg-amber-100 text-amber-900 text-[11px] font-bold">Kunci Pernyataan di Bawah</span>

                    <span id="key-tf-badge-{{ $i }}" class="{{ $qType === 'tf' ? '' : 'hidden' }} px-3 py-1 rounded-xl bg-blue-100 text-blue-900 text-[11px] font-bold">Soal Benar / Salah Tunggal</span>
                </div>

                <!-- Text Question -->
                <div class="space-y-2">
                    <label class="block text-xs font-bold text-[#1F366A] uppercase tracking-wider flex items-center">
                        <i class="fa-solid fa-pen-nib mr-1.5 text-amber-500"></i> Pertanyaan Soal:
                    </label>
                    <textarea name="questions[{{ $i }}][text]" rows="3" oninput="refreshMathPreview({{ $i }})" class="q-text w-full px-4 py-2.5 rounded-2xl border border-slate-300 text-xs sm:text-sm font-medium leading-relaxed focus:ring-2 focus:ring-[#FFBE2A] focus:border-transparent">{{ $item['text'] }}</textarea>
                    <div class="rounded-xl bg-slate-50 border border-slate-200/80 px-3.5 py-2.5 text-xs sm:text-sm text-slate-800 leading-relaxed">
                        <span class="text-[10px] font-black uppercase tracking-wider text-indigo-700 block mb-1"><i class="fa-solid fa-eye mr-1"></i> Pratinjau Tampilan Siswa:</span>
                        <div id="preview-text-{{ $i }}" class="math-live-preview">{!! \App\Services\PdfQuestionExtractor::renderSafeMathHtml($item['text'], true) !!}</div>
                    </div>
                </div>

                <!-- Question Image / Diagram Section -->
                <div class="bg-[#F8FAFD] rounded-2xl p-4 border border-slate-200/80 space-y-3">
                    <div class="flex items-center justify-between">
                        <span class="text-xs font-extrabold text-[#1F366A] flex items-center">
                            <i class="fa-solid fa-image text-amber-500 mr-2"></i> Gambar / Ilustrasi Soal:
                        </span>
                        @if($assignedImage)
                            <span class="text-[11px] font-bold text-emerald-700 bg-emerald-100 px-2.5 py-0.5 rounded-full">
                                <i class="fa-solid fa-circle-check mr-1"></i> Gambar Terdeteksi dari PDF
                            </span>
                        @else
                            <span class="text-[11px] font-semibold text-slate-400">
                                Tanpa Gambar
                            </span>
                        @endif
                    </div>

                    <div class="flex flex-col sm:flex-row items-center gap-4">
                        <!-- Preview Thumbnail Box -->
                        <div id="img-preview-box-{{ $i }}" class="w-32 h-28 rounded-xl border-2 border-dashed border-slate-300 bg-white flex items-center justify-center overflow-hidden shrink-0 shadow-inner">
                            @if($assignedImage)
                                <img id="img-preview-{{ $i }}" src="{{ asset($assignedImage) }}" alt="Diagram Soal {{ $i + 1 }}" class="w-full h-full object-contain p-1">
                            @else
                                <div id="img-empty-{{ $i }}" class="text-center text-slate-400 p-2">
                                    <i class="fa-regular fa-image text-2xl block mb-1 opacity-40"></i>
                                    <span class="text-[10px] font-semibold block">Tidak Ada</span>
                                </div>
                            @endif
                        </div>

                        <!-- Image Selector & Controls -->
                        <div class="flex-1 space-y-2 w-full">
                            <input type="hidden" name="questions[{{ $i }}][image]" id="input-img-{{ $i }}" value="{{ $assignedImage ?? '' }}">
                            
                            <div class="flex items-center gap-2">
                                <select onchange="updateQuestionImage({{ $i }}, this.value)" class="flex-1 px-3 py-2 rounded-xl border border-slate-300 text-xs font-semibold bg-white focus:ring-2 focus:ring-[#FFBE2A] focus:outline-none">
                                    <option value="">-- Tanpa Gambar (Hanya Teks) --</option>
                                    @foreach($extractedImages as $imgIdx => $img)
                                        <option value="{{ $img['url'] }}" {{ $assignedImage === $img['url'] ? 'selected' : '' }}>
                                            {{ $img['title'] ?? ('Gambar ' . ($imgIdx + 1)) }} (Hlm. {{ $img['page'] ?? 1 }} - {{ round(($img['size'] ?? 0) / 1024) }} KB)
                                        </option>
                                    @endforeach
                                </select>

                                @if($assignedImage)
                                    <button type="button" onclick="clearQuestionImage({{ $i }})" class="px-3 py-2 rounded-xl border border-rose-300 bg-rose-50 text-rose-700 hover:bg-rose-100 text-xs font-bold transition">
                                        <i class="fa-solid fa-trash-can mr-1"></i> Hapus
                                    </button>
                                @endif
                            </div>

                            <p class="text-[11px] text-slate-500">
                                Gambar otomatis dicocokkan berdasarkan nomor dan halaman PDF. Anda dapat mengganti atau memilih diagram lain jika diperlukan.
                            </p>
                        </div>
                    </div>
                </div>

                <!-- Options / Single TF / Matrix TF Statements -->
                <div id="section-matrix-{{ $i }}" class="{{ $qType === 'matrix_tf' ? '' : 'hidden' }} space-y-2">
                    <div class="flex items-center justify-between">
                        <label class="block text-xs font-bold text-slate-600">Daftar Pernyataan & Kunci (Tabel Benar / Salah):</label>
                        <button type="button" onclick="addPreviewMatrixRow({{ $i }})" class="px-2.5 py-1 rounded-lg bg-amber-100 hover:bg-amber-200 text-amber-900 text-[11px] font-extrabold transition">
                            <i class="fa-solid fa-plus mr-1"></i> Tambah Pernyataan
                        </button>
                    </div>
                    <div id="matrix-rows-{{ $i }}" class="space-y-2">
                        @foreach($matrixStmts as $mIdx => $stmt)
                            @php $mKey = $matrixCorrect[(string)$mIdx] ?? ($matrixCorrect[$mIdx] ?? 'Benar'); @endphp
                            <div class="matrix-row-item flex items-center gap-2">
                                <span class="matrix-num w-6 h-6 rounded-lg bg-slate-100 text-slate-700 font-bold text-xs flex items-center justify-center shrink-0">{{ $mIdx + 1 }}</span>
                                <input type="text" name="questions[{{ $i }}][matrix_statements][]" value="{{ $stmt }}" oninput="refreshMathPreview({{ $i }})" class="q-matrix-stmt flex-1 px-3 py-2 rounded-xl border border-slate-300 text-xs font-medium focus:ring-2 focus:ring-[#FFBE2A]">
                                <select name="questions[{{ $i }}][correct_matrix][]" onchange="refreshMathPreview({{ $i }})" class="q-matrix-key px-2.5 py-2 rounded-xl border-2 border-emerald-400 bg-emerald-50 text-xs font-bold text-emerald-900">
                                    <option value="Benar" {{ strcasecmp($mKey, 'Benar') === 0 ? 'selected' : '' }}>Benar</option>
                                    <option value="Salah" {{ strcasecmp($mKey, 'Salah') === 0 ? 'selected' : '' }}>Salah</option>
                                </select>
                                <button type="button" onclick="removePreviewMatrixRow({{ $i }}, this)" class="text-slate-400 hover:text-rose-600 text-xs px-1.5 py-1" title="Hapus baris"><i class="fa-solid fa-xmark"></i></button>
                            </div>
                        @endforeach
                    </div>
                    <div class="rounded-xl bg-slate-50 border border-slate-200/80 px-3.5 py-2 text-xs text-slate-700 space-y-1">
                        <span class="text-[10px] font-black uppercase tracking-wider text-indigo-700 block"><i class="fa-solid fa-eye mr-1"></i> Pratinjau Pernyataan Siswa:</span>
                        <div id="preview-matrix-{{ $i }}" class="space-y-1 math-live-preview">
                            @foreach($matrixStmts as $mIdx => $stmt)
                                @php $mKey = $matrixCorrect[(string)$mIdx] ?? ($matrixCorrect[$mIdx] ?? 'Benar'); @endphp
                                <div class="flex items-center justify-between gap-2">
                                    <span><b>{{ $mIdx + 1 }}.</b> {!! \App\Services\PdfQuestionExtractor::renderSafeMathHtml($stmt, false) !!}</span>
                                    <span class="px-2 py-0.5 rounded bg-emerald-100 text-emerald-800 font-bold text-[10px]">{{ ucfirst(strtolower($mKey)) }}</span>
                                </div>
                            @endforeach
                        </div>
                    </div>
                </div>

                <div id="section-tf-{{ $i }}" class="{{ $qType === 'tf' ? '' : 'hidden' }} bg-amber-50/70 border border-amber-200 rounded-2xl p-4 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                    <div>
                        <span class="text-xs font-extrabold text-amber-950 block">Pilihan Benar / Salah Tunggal</span>
                        <span class="text-[11px] text-amber-800">Siswa akan memilih tombol <b>Benar</b> atau <b>Salah</b> untuk pernyataan soal ini.</span>
                    </div>
                    <div class="flex items-center space-x-2 shrink-0">
                        <label class="text-xs font-bold text-emerald-900">Kunci:</label>
                        <select id="tf-select-{{ $i }}" onchange="syncTfKey({{ $i }}, this.value)" class="px-3 py-1.5 rounded-xl border-2 border-emerald-400 bg-white text-xs font-black text-emerald-900">
                            <option value="Benar" {{ strcasecmp($correctScalar, 'Salah') !== 0 ? 'selected' : '' }}>Benar (True)</option>
                            <option value="Salah" {{ strcasecmp($correctScalar, 'Salah') === 0 ? 'selected' : '' }}>Salah (False)</option>
                        </select>
                    </div>
                </div>

                <div id="section-options-{{ $i }}" class="{{ in_array($qType, ['pg', 'mcma'], true) ? '' : 'hidden' }}">
                    <label id="label-options-{{ $i }}" class="block text-xs font-bold text-slate-600 mb-1.5">
                        {{ $qType === 'mcma' ? 'Pilihan Jawaban Kompleks / Kotak Centang (Opsi A - E):' : 'Pilihan Jawaban (Opsi A - E):' }}
                    </label>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                        <div class="flex items-center space-x-2">
                            <span class="w-6 h-6 rounded-lg bg-slate-100 text-slate-700 font-bold text-xs flex items-center justify-center shrink-0">A</span>
                            <input type="text" name="questions[{{ $i }}][option_a]" value="{{ $item['options']['A'] ?? '' }}" oninput="refreshMathPreview({{ $i }})" placeholder="Opsi A" class="q-opt-a w-full px-3 py-2 rounded-xl border border-slate-300 text-xs font-medium focus:ring-2 focus:ring-[#FFBE2A]">
                        </div>
                        <div class="flex items-center space-x-2">
                            <span class="w-6 h-6 rounded-lg bg-slate-100 text-slate-700 font-bold text-xs flex items-center justify-center shrink-0">B</span>
                            <input type="text" name="questions[{{ $i }}][option_b]" value="{{ $item['options']['B'] ?? '' }}" oninput="refreshMathPreview({{ $i }})" placeholder="Opsi B" class="q-opt-b w-full px-3 py-2 rounded-xl border border-slate-300 text-xs font-medium focus:ring-2 focus:ring-[#FFBE2A]">
                        </div>
                        <div class="flex items-center space-x-2">
                            <span class="w-6 h-6 rounded-lg bg-slate-100 text-slate-700 font-bold text-xs flex items-center justify-center shrink-0">C</span>
                            <input type="text" name="questions[{{ $i }}][option_c]" value="{{ $item['options']['C'] ?? '' }}" oninput="refreshMathPreview({{ $i }})" placeholder="Opsi C" class="q-opt-c w-full px-3 py-2 rounded-xl border border-slate-300 text-xs font-medium focus:ring-2 focus:ring-[#FFBE2A]">
                        </div>
                        <div class="flex items-center space-x-2">
                            <span class="w-6 h-6 rounded-lg bg-slate-100 text-slate-700 font-bold text-xs flex items-center justify-center shrink-0">D</span>
                            <input type="text" name="questions[{{ $i }}][option_d]" value="{{ $item['options']['D'] ?? '' }}" oninput="refreshMathPreview({{ $i }})" placeholder="Opsi D" class="q-opt-d w-full px-3 py-2 rounded-xl border border-slate-300 text-xs font-medium focus:ring-2 focus:ring-[#FFBE2A]">
                        </div>
                        <div class="sm:col-span-2 flex items-center space-x-2">
                            <span class="w-6 h-6 rounded-lg bg-slate-100 text-slate-700 font-bold text-xs flex items-center justify-center shrink-0">E</span>
                            <input type="text" name="questions[{{ $i }}][option_e]" value="{{ $item['options']['E'] ?? '' }}" oninput="refreshMathPreview({{ $i }})" placeholder="Opsi E" class="q-opt-e w-full px-3 py-2 rounded-xl border border-slate-300 text-xs font-medium focus:ring-2 focus:ring-[#FFBE2A]">
                        </div>
                    </div>
                    <div class="mt-2 rounded-xl bg-slate-50 border border-slate-200/80 px-3.5 py-2.5 text-xs text-slate-700">
                        <span class="text-[10px] font-black uppercase tracking-wider text-indigo-700 block mb-1"><i class="fa-solid fa-eye mr-1"></i> Pratinjau Opsi Siswa:</span>
                        <div id="preview-opts-{{ $i }}" class="flex flex-wrap items-center gap-x-5 gap-y-2 leading-loose math-live-preview">
                            @foreach(['A','B','C','D','E'] as $ok)
                                @if(!empty($item['options'][$ok]))
                                    <span><b>{{ $ok }}.</b> {!! \App\Services\PdfQuestionExtractor::renderSafeMathHtml($item['options'][$ok], false) !!}</span>
                                @endif
                            @endforeach
                        </div>
                    </div>
                </div>

                <!-- Explanation -->
                <div class="space-y-2">
                    <label class="block text-xs font-bold text-[#1F366A] uppercase tracking-wider flex items-center">
                        <i class="fa-solid fa-lightbulb text-amber-500 mr-1.5"></i> Pembahasan Lengkap & Rumus:
                    </label>
                    <textarea name="questions[{{ $i }}][explanation]" rows="4" oninput="refreshMathPreview({{ $i }})" class="q-explanation w-full px-4 py-3 rounded-2xl border-2 border-amber-300 bg-[#FFFDF7] text-xs sm:text-sm font-medium leading-relaxed text-slate-800 focus:ring-2 focus:ring-amber-400 focus:outline-none shadow-sm">{{ $item['explanation'] }}</textarea>
                    <div class="rounded-xl bg-amber-50/70 border border-amber-200/80 px-3.5 py-2.5 text-xs text-slate-800 leading-relaxed">
                        <span class="text-[10px] font-black uppercase tracking-wider text-amber-800 block mb-1"><i class="fa-solid fa-eye mr-1"></i> Pratinjau Rumus Pembahasan:</span>
                        <div id="preview-exp-{{ $i }}" class="math-live-preview">{!! \App\Services\PdfQuestionExtractor::renderSafeMathHtml($item['explanation'], true) !!}</div>
                    </div>
                </div>
            </div>
        @endforeach

        <div class="flex justify-between items-center pt-4">
            <button type="button" onclick="runAiRefinement()" class="px-5 py-3 rounded-xl border-2 border-purple-300 bg-purple-50 text-purple-900 font-extrabold text-xs hover:bg-purple-100 transition flex items-center">
                <i class="fa-solid fa-wand-magic-sparkles mr-2 text-purple-600"></i> AI Format Ulang Semua Pembahasan
            </button>

            <button type="submit" class="btn-cemerlang-yellow px-8 py-3.5 rounded-2xl text-sm font-black shadow-xl hover:shadow-2xl transition transform hover:-translate-y-0.5">
                <i class="fa-solid fa-cloud-arrow-down mr-2"></i> Konfirmasi & Simpan {{ count($extractedQuestions) }} Soal ke Paket
            </button>
        </div>
    </form>
</div>

@push('scripts')
<script>
    // 1. Update image preview dynamically
    function updateQuestionImage(index, url) {
        const input = document.getElementById('input-img-' + index);
        const box = document.getElementById('img-preview-box-' + index);
        input.value = url;

        if (url && url.trim() !== '') {
            box.innerHTML = `<img src="${url}" alt="Diagram Soal ${index + 1}" class="w-full h-full object-contain p-1">`;
        } else {
            box.innerHTML = `
                <div class="text-center text-slate-400 p-2">
                    <i class="fa-regular fa-image text-2xl block mb-1 opacity-40"></i>
                    <span class="text-[10px] font-semibold block">Tidak Ada</span>
                </div>
            `;
        }
    }

    function clearQuestionImage(index) {
        updateQuestionImage(index, '');
    }

    function escPreview(str) {
        return String(str ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function fmtPreviewHtml(str) {
        const placeholders = [];
        const safeProtected = String(str ?? '').replace(/\$\$[\s\S]*?\$\$|\$[^\n$]+?\$/g, (m) => {
            const key = `@@KM${placeholders.length}@@`;
            placeholders.push(escPreview(m.replace(/\s*\r?\n\s*/g, ' ')));
            return key;
        });
        let html = escPreview(safeProtected)
            .replace(/\*\*(.*?)\*\*/g, '<b>$1</b>')
            .replace(/([a-zA-Z0-9\)\]])\^\{([^{}]+)\}/g, '$1<sup>$2</sup>')
            .replace(/([a-zA-Z0-9\)\]])\^\(([^()]{1,24})\)/g, '$1<sup>$2</sup>')
            .replace(/([a-zA-Z0-9\)\]])\^(-?[a-zA-Z0-9]{1,4})(?![a-zA-Z0-9_])/g, '$1<sup>$2</sup>')
            .replace(/\r?\n/g, '<br>');
        placeholders.forEach((val, idx) => {
            html = html.replace(`@@KM${idx}@@`, val);
        });
        return html;
    }

    function renderKatexBox(el) {
        if (!el || typeof window.renderMathInElement !== 'function') return;
        window.renderMathInElement(el, {
            delimiters: [
                {left: '$$', right: '$$', display: true},
                {left: '$', right: '$', display: false},
                {left: '\\(', right: '\\)', display: false},
                {left: '\\[', right: '\\]', display: true}
            ],
            throwOnError: false
        });
    }

    function refreshMathPreview(index) {
        const row = document.querySelector(`.question-row[data-index="${index}"]`);
        if (!row) return;
        const txtEl = row.querySelector('.q-text');
        const expEl = row.querySelector('.q-explanation');
        const pTxt = document.getElementById('preview-text-' + index);
        const pExp = document.getElementById('preview-exp-' + index);
        const pOpts = document.getElementById('preview-opts-' + index);

        if (pTxt && txtEl) {
            pTxt.innerHTML = fmtPreviewHtml(txtEl.value);
            renderKatexBox(pTxt);
        }
        if (pExp && expEl) {
            pExp.innerHTML = fmtPreviewHtml(expEl.value);
            renderKatexBox(pExp);
        }
        if (pOpts) {
            const parts = [];
            [['A','.q-opt-a'],['B','.q-opt-b'],['C','.q-opt-c'],['D','.q-opt-d'],['E','.q-opt-e']].forEach(([lbl, sel]) => {
                const inp = row.querySelector(sel);
                if (inp && inp.value.trim() !== '') {
                    parts.push(`<span><b>${lbl}.</b> ${fmtPreviewHtml(inp.value)}</span>`);
                }
            });
            pOpts.innerHTML = parts.join(' ');
            renderKatexBox(pOpts);
        }
        const pMatrix = document.getElementById('preview-matrix-' + index);
        if (pMatrix) {
            const stmts = row.querySelectorAll('.q-matrix-stmt');
            const keys = row.querySelectorAll('.q-matrix-key');
            const rowsHtml = [];
            stmts.forEach((inp, mIdx) => {
                const keyVal = keys[mIdx]?.value || 'Benar';
                rowsHtml.push(`<div class="flex items-center justify-between gap-2"><span><b>${mIdx + 1}.</b> ${fmtPreviewHtml(inp.value)}</span><span class="px-2 py-0.5 rounded bg-emerald-100 text-emerald-800 font-bold text-[10px]">${escPreview(keyVal)}</span></div>`);
            });
            pMatrix.innerHTML = rowsHtml.join('');
            renderKatexBox(pMatrix);
        }
    }

    function syncTfKey(index, val) {
        const inp = document.getElementById('input-correct-' + index);
        if (inp) inp.value = (val === 'Salah') ? 'Salah' : 'Benar';
    }

    function addPreviewMatrixRow(index, initialText = '', initialKey = 'Benar') {
        const container = document.getElementById('matrix-rows-' + index);
        if (!container) return;
        const count = container.querySelectorAll('.matrix-row-item').length + 1;
        const rowDiv = document.createElement('div');
        rowDiv.className = 'matrix-row-item flex items-center gap-2';
        rowDiv.innerHTML = `
            <span class="matrix-num w-6 h-6 rounded-lg bg-slate-100 text-slate-700 font-bold text-xs flex items-center justify-center shrink-0">${count}</span>
            <input type="text" name="questions[${index}][matrix_statements][]" value="${escPreview(initialText)}" oninput="refreshMathPreview(${index})" placeholder="Tuliskan pernyataan..." class="q-matrix-stmt flex-1 px-3 py-2 rounded-xl border border-slate-300 text-xs font-medium focus:ring-2 focus:ring-[#FFBE2A]">
            <select name="questions[${index}][correct_matrix][]" onchange="refreshMathPreview(${index})" class="q-matrix-key px-2.5 py-2 rounded-xl border-2 border-emerald-400 bg-emerald-50 text-xs font-bold text-emerald-900">
                <option value="Benar" ${initialKey === 'Salah' ? '' : 'selected'}>Benar</option>
                <option value="Salah" ${initialKey === 'Salah' ? 'selected' : ''}>Salah</option>
            </select>
            <button type="button" onclick="removePreviewMatrixRow(${index}, this)" class="text-slate-400 hover:text-rose-600 text-xs px-1.5 py-1" title="Hapus baris"><i class="fa-solid fa-xmark"></i></button>
        `;
        container.appendChild(rowDiv);
        refreshMathPreview(index);
    }

    function removePreviewMatrixRow(index, btn) {
        const container = document.getElementById('matrix-rows-' + index);
        if (!container) return;
        if (container.querySelectorAll('.matrix-row-item').length <= 1) return;
        btn.closest('.matrix-row-item')?.remove();
        container.querySelectorAll('.matrix-num').forEach((el, idx) => { el.innerText = idx + 1; });
        refreshMathPreview(index);
    }

    function handleQuestionTypeChange(index, newType) {
        const row = document.querySelector(`.question-row[data-index="${index}"]`);
        if (!row) return;

        const secMatrix = document.getElementById('section-matrix-' + index);
        const secTf = document.getElementById('section-tf-' + index);
        const secOpts = document.getElementById('section-options-' + index);
        const keyTextWrap = document.getElementById('key-text-wrap-' + index);
        const keyMatrixBadge = document.getElementById('key-matrix-badge-' + index);
        const keyTfBadge = document.getElementById('key-tf-badge-' + index);
        const mcmaHint = document.getElementById('mcma-key-hint-' + index);
        const optLabel = document.getElementById('label-options-' + index);
        const correctInp = document.getElementById('input-correct-' + index);
        const tfSel = document.getElementById('tf-select-' + index);

        secMatrix?.classList.toggle('hidden', newType !== 'matrix_tf');
        secTf?.classList.toggle('hidden', newType !== 'tf');
        secOpts?.classList.toggle('hidden', newType !== 'pg' && newType !== 'mcma');
        keyTextWrap?.classList.toggle('hidden', newType !== 'pg' && newType !== 'mcma');
        keyMatrixBadge?.classList.toggle('hidden', newType !== 'matrix_tf');
        keyTfBadge?.classList.toggle('hidden', newType !== 'tf');
        mcmaHint?.classList.toggle('hidden', newType !== 'mcma');

        if (optLabel) {
            optLabel.innerText = (newType === 'mcma')
                ? 'Pilihan Jawaban Kompleks / Kotak Centang (Opsi A - E):'
                : 'Pilihan Jawaban (Opsi A - E):';
        }

        if (newType === 'matrix_tf') {
            const container = document.getElementById('matrix-rows-' + index);
            const existingStmts = Array.from(row.querySelectorAll('.q-matrix-stmt')).filter(el => el.value.trim() !== '');
            if (container && existingStmts.length === 0) {
                container.innerHTML = '';
                ['.q-opt-a', '.q-opt-b', '.q-opt-c', '.q-opt-d', '.q-opt-e'].forEach(sel => {
                    const v = row.querySelector(sel)?.value?.trim();
                    if (v) addPreviewMatrixRow(index, v, 'Benar');
                });
                if (container.querySelectorAll('.matrix-row-item').length === 0) {
                    addPreviewMatrixRow(index, '', 'Benar');
                    addPreviewMatrixRow(index, '', 'Salah');
                }
            }
        } else if (newType === 'tf') {
            if (correctInp && tfSel) {
                const isSalah = /salah|false/i.test(correctInp.value);
                tfSel.value = isSalah ? 'Salah' : 'Benar';
                correctInp.value = tfSel.value;
            }
        } else {
            const optSels = ['.q-opt-a', '.q-opt-b', '.q-opt-c', '.q-opt-d', '.q-opt-e'];
            const hasAnyOpt = optSels.some(sel => (row.querySelector(sel)?.value || '').trim() !== '');
            if (!hasAnyOpt) {
                const stmts = Array.from(row.querySelectorAll('.q-matrix-stmt')).map(el => el.value.trim()).filter(Boolean);
                stmts.slice(0, 5).forEach((st, sIdx) => {
                    const inp = row.querySelector(optSels[sIdx]);
                    if (inp) inp.value = st;
                });
            }
            if (correctInp) {
                correctInp.placeholder = (newType === 'mcma') ? 'A,C' : 'A';
                if (/^(Benar|Salah)$/i.test(correctInp.value.trim()) || correctInp.value.trim() === '') {
                    correctInp.value = (newType === 'mcma') ? 'A,B' : 'A';
                }
            }
        }
        refreshMathPreview(index);
    }

    // 2. AI Smart Refiner
    async function runAiRefinement() {
        const btn = document.getElementById('btn-ai-refine');
        const btnText = document.getElementById('btn-ai-text');
        const banner = document.getElementById('ai-status-banner');

        btn.disabled = true;
        btnText.innerText = 'AI Sedang Bekerja...';
        banner.classList.remove('hidden');

        // Collect all questions currently in form
        const rows = document.querySelectorAll('.question-row');
        const questionsPayload = [];

        rows.forEach((row, i) => {
            const text = row.querySelector('.q-text')?.value || '';
            const explanation = row.querySelector('.q-explanation')?.value || '';
            const correct = row.querySelector('.q-correct')?.value || '';
            const type = row.querySelector('.q-type')?.value || 'pg';
            const statements = Array.from(row.querySelectorAll('.q-matrix-stmt')).map(el => el.value).filter(v => v.trim() !== '');

            questionsPayload.push({
                index: i,
                type: type,
                text: text,
                explanation: explanation,
                correct_answer: correct,
                statements: statements,
                options: {
                    A: row.querySelector('.q-opt-a')?.value || '',
                    B: row.querySelector('.q-opt-b')?.value || '',
                    C: row.querySelector('.q-opt-c')?.value || '',
                    D: row.querySelector('.q-opt-d')?.value || '',
                    E: row.querySelector('.q-opt-e')?.value || '',
                }
            });
        });

        try {
            const resp = await fetch("{{ url('/admin/packages/' . $package['id'] . '/pdf/ai-refine') }}", {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': '{{ csrf_token() }}'
                },
                body: JSON.stringify({ questions: questionsPayload })
            });

            const data = await resp.json();

            if (data.success && data.questions) {
                data.questions.forEach((q, i) => {
                    const row = rows[i];
                    if (row) {
                        if (row.querySelector('.q-text')) row.querySelector('.q-text').value = q.text;
                        if (row.querySelector('.q-explanation')) row.querySelector('.q-explanation').value = q.explanation;
                        if (Array.isArray(q.statements) && q.statements.length > 0) {
                            const stmtInputs = row.querySelectorAll('.q-matrix-stmt');
                            q.statements.forEach((st, sIdx) => {
                                if (stmtInputs[sIdx]) stmtInputs[sIdx].value = st;
                            });
                        }
                        if (q.options && !Array.isArray(q.options)) {
                            if (q.options.A !== undefined && row.querySelector('.q-opt-a')) row.querySelector('.q-opt-a').value = q.options.A;
                            if (q.options.B !== undefined && row.querySelector('.q-opt-b')) row.querySelector('.q-opt-b').value = q.options.B;
                            if (q.options.C !== undefined && row.querySelector('.q-opt-c')) row.querySelector('.q-opt-c').value = q.options.C;
                            if (q.options.D !== undefined && row.querySelector('.q-opt-d')) row.querySelector('.q-opt-d').value = q.options.D;
                            if (q.options.E !== undefined && row.querySelector('.q-opt-e')) row.querySelector('.q-opt-e').value = q.options.E;
                        }
                        refreshMathPreview(i);
                    }
                });

                document.getElementById('ai-status-desc').innerText = data.message || '✨ Berhasil! Seluruh simbol rumus, matematika, dan pembahasan telah dirapikan secara otomatis.';
                setTimeout(() => {
                    banner.classList.add('hidden');
                }, 4000);
            }
        } catch (err) {
            console.error('AI Refine error:', err);
            alert('Gagal menjalankan AI Refiner: ' + err.message);
        } finally {
            btn.disabled = false;
            btnText.innerText = '✨ Rapikan dengan AI';
        }
    }
</script>
@endpush
@endsection
