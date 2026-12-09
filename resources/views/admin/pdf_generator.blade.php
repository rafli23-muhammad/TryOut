@extends('layouts.admin')

@section('title', 'Generate Soal dari PDF - Bimbel Cemerlang')
@section('header_title', 'Ekstraksi & Generate Soal dari PDF')

@section('content')
<div class="max-w-3xl mx-auto space-y-6">

    <!-- Header Card -->
    <div class="bg-white rounded-3xl p-6 sm:p-8 shadow-sm border border-slate-200">
        <div class="flex items-center space-x-3 mb-2">
            <span class="w-10 h-10 rounded-2xl bg-rose-100 text-rose-600 flex items-center justify-center text-xl font-bold">
                <i class="fa-solid fa-file-pdf"></i>
            </span>
            <div>
                <h3 class="text-xl font-black font-serif text-[#1F366A]">Ekstrak & Generate Soal dari PDF</h3>
                <span class="text-xs text-slate-500">Target Paket: <b>{{ $package['title'] }}</b></span>
            </div>
        </div>

        <p class="text-xs sm:text-sm text-slate-600 mt-2 leading-relaxed">
            Sistem otomatis membaca file PDF modul, bank soal, atau naskah ujian Anda (1 kolom, 2 kolom, maupun PDF scan jika Gemini AI aktif).
        </p>

        @php
            $aiHasKey = \App\Services\AiQuestionService::hasApiKey();
        @endphp
        <div class="mt-4 rounded-2xl border {{ $aiHasKey ? 'border-emerald-200 bg-emerald-50/70' : 'border-amber-200 bg-amber-50/70' }} p-4 text-xs">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div class="flex items-center gap-2">
                    <span class="w-2.5 h-2.5 rounded-full {{ $aiHasKey ? 'bg-emerald-500 animate-pulse' : 'bg-amber-500' }}"></span>
                    <span class="font-extrabold {{ $aiHasKey ? 'text-emerald-900' : 'text-amber-950' }}">
                        {{ $aiHasKey ? 'Gemini AI Aktif — Bisa Baca PDF Scan, Rumus & Format Bebas' : 'Mode Parser Lokal — Tambahkan Gemini API Key agar AI bisa membaca PDF scan/rumit' }}
                    </span>
                </div>
                <button type="button" onclick="document.getElementById('ai-key-box-page').classList.toggle('hidden')" class="px-3 py-1.5 rounded-lg bg-white border border-slate-300 hover:bg-slate-50 text-[11px] font-bold text-[#1F366A]">
                    <i class="fa-solid fa-key mr-1 text-amber-500"></i> {{ $aiHasKey ? 'Ubah API Key' : 'Atur API Key AI' }}
                </button>
            </div>
            <form id="ai-key-box-page" method="POST" action="{{ url('/admin/ai-settings') }}" class="hidden mt-3 pt-3 border-t border-slate-200/80 space-y-2">
                @csrf
                <label class="block text-[11px] font-bold text-slate-700">Gemini API Key (Google AI Studio):</label>
                <div class="flex items-center gap-2">
                    <input type="password" name="gemini_api_key" placeholder="{{ $aiHasKey ? '•••••••••••••••• (kosongkan lalu simpan untuk hapus)' : 'Tempel Gemini API Key (AIza...)' }}" class="flex-1 px-3 py-2 rounded-xl border border-slate-300 bg-white text-xs font-mono focus:outline-none focus:ring-2 focus:ring-[#FFBE2A]">
                    <button type="submit" class="px-4 py-2 rounded-xl bg-[#1F366A] hover:bg-[#132347] text-white text-xs font-black">
                        Simpan Key
                    </button>
                </div>
            </form>
        </div>

        <form method="POST" action="{{ url('/admin/packages/' . $package['id'] . '/pdf/parse') }}" enctype="multipart/form-data" class="space-y-6 mt-6">
            @csrf
            <input type="hidden" name="use_ai_pdf" value="{{ $aiHasKey ? '1' : '0' }}">

            <!-- PDF Upload Box -->
            <div class="border-2 border-dashed border-rose-300 bg-rose-50/40 rounded-3xl p-8 text-center hover:bg-rose-50 transition cursor-pointer">
                <i class="fa-solid fa-cloud-arrow-up text-4xl text-rose-500 mb-3 block"></i>
                <span class="font-extrabold text-sm text-[#1F366A] block mb-1">Pilih File PDF Bank Soal</span>
                <span class="text-xs text-slate-500 block mb-4">Format .pdf berbasis teks (Maks. 15MB)</span>
                <input type="file" name="pdf_file" required accept=".pdf" class="mx-auto text-xs text-slate-600 file:mr-3 file:py-2.5 file:px-4 file:rounded-xl file:border-0 file:text-xs file:font-bold file:bg-rose-600 file:text-white hover:file:bg-rose-700">
            </div>

            <!-- Guidelines -->
            <div class="bg-[#FFF7E9] p-4 rounded-2xl border border-amber-200 text-xs text-slate-700 space-y-2">
                <b class="text-[#1F366A] block"><i class="fa-solid fa-circle-info mr-1 text-[#FFBE2A]"></i>Format yang Direkomendasikan dalam PDF:</b>
                <div class="font-mono text-[11px] bg-white p-3 rounded-xl border border-amber-200 text-slate-800 space-y-1">
                    <div>1. Ibu kota negara Indonesia saat ini adalah...</div>
                    <div class="pl-4">A. Jakarta</div>
                    <div class="pl-4">B. Bandung</div>
                    <div class="pl-4">C. Surabaya</div>
                    <div class="pl-4">D. Medan</div>
                    <div>Kunci: A</div>
                    <div>Pembahasan: Berdasarkan regulasi dan sejarah, Jakarta adalah ibu kota.</div>
                </div>
            </div>

            <div class="flex items-center justify-between pt-2">
                <a href="{{ url('/admin/packages/' . $package['id'] . '/questions') }}" class="px-4 py-2.5 rounded-xl border border-slate-300 text-xs font-bold text-slate-600 hover:bg-slate-50">
                    <i class="fa-solid fa-arrow-left mr-1.5"></i> Kembali ke Soal
                </a>
                <button type="submit" class="px-6 py-3 rounded-xl bg-rose-600 hover:bg-rose-700 text-white text-xs font-black shadow flex items-center">
                    <i class="fa-solid fa-wand-magic-sparkles mr-2"></i> Ekstrak & Tinjau Soal
                </button>
            </div>
        </form>
    </div>
</div>
@endsection
