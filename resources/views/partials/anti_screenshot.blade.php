{{-- Hardened Anti-Screenshot, Anti-Copy & Dynamic Watermark Partial --}}
{{-- Supports mode="readonly" (result/answer key protection without session termination) --}}
@php
    $shieldMode = $mode ?? 'readonly';
    $wmName = session('student_name', 'Peserta Try Out');
    $wmEmail = session('student_email', '');
    $wmText = trim($wmName . ($wmEmail ? ' • ' . $wmEmail : '') . ' • Bimbel Cemerlang');
@endphp

<style>
    /* Lock text selection, callouts & image dragging on protected area */
    .anti-ss-zone, .anti-ss-zone * {
        -webkit-user-select: none !important;
        -moz-user-select: none !important;
        -ms-user-select: none !important;
        user-select: none !important;
        -webkit-touch-callout: none !important;
    }

    .anti-ss-zone img {
        pointer-events: none !important;
        -webkit-user-drag: none !important;
    }

    /* Zero-pixel blackout when triggered (prevents partial blur leak) */
    body.anti-ss-blackout .anti-ss-content-blur {
        visibility: hidden !important;
        opacity: 0 !important;
        filter: blur(40px) brightness(0) !important;
        pointer-events: none !important;
    }

    /* Full blackout on Ctrl+P / Save to PDF / Print */
    @media print {
        html, body, body * {
            display: none !important;
            visibility: hidden !important;
        }
        body::after {
            content: "Tangkapan layar dan pencetakan halaman dinonaktifkan oleh Bimbel Cemerlang." !important;
            display: block !important;
            visibility: visible !important;
        }
    }

    /* Dynamic Tiled Watermark Overlay */
    .anti-ss-watermark-grid {
        position: fixed;
        inset: 0;
        z-index: 45;
        pointer-events: none;
        user-select: none;
        overflow: hidden;
        opacity: 0.075;
        display: flex;
        flex-wrap: wrap;
        align-content: space-around;
        justify-content: space-around;
        gap: 3rem 2.2rem;
        transform: rotate(-22deg) scale(1.25);
    }

    .anti-ss-watermark-item {
        font-size: 11px;
        font-weight: 800;
        letter-spacing: 0.06em;
        color: #1F366A;
        white-space: nowrap;
        text-transform: uppercase;
    }
</style>

<!-- Dynamic Anti-Leak Watermark Overlay -->
<div class="anti-ss-watermark-grid" aria-hidden="true">
    @for($i = 0; $i < 24; $i++)
        <span class="anti-ss-watermark-item">{{ $wmText }}</span>
    @endfor
</div>

@if($shieldMode === 'readonly')
    <!-- Solid Opaque Anti-Screenshot Privacy Curtain for Readonly/Result Pages -->
    <div id="readonly-ss-curtain" class="fixed inset-0 z-[9990] hidden bg-[#050C1E] flex flex-col items-center justify-center p-6 text-center text-white select-none">
        <div class="w-20 h-20 rounded-full bg-[#FFBE2A] text-[#1F366A] flex items-center justify-center text-3xl mb-4 shadow-2xl">
            <i class="fa-solid fa-shield-halved"></i>
        </div>
        <h3 class="text-xl sm:text-2xl font-black font-serif text-[#FFBE2A] mb-2">Layar Kunci Jawaban Disembunyikan</h3>
        <p class="text-xs sm:text-sm text-slate-200 max-w-md leading-relaxed mb-5">
            Konten otomatis digelapkan ketika kursor keluar jendela, fokus berpindah, atau terdeteksi tombol tangkapan layar (Windows/Linux/macOS).
        </p>
        <button type="button" id="btn-dismiss-readonly-curtain" class="bg-[#FFBE2A] hover:bg-[#E5A817] text-[#1F366A] font-black text-xs sm:text-sm px-6 py-3 rounded-xl shadow-lg transition">
            <i class="fa-solid fa-eye mr-1.5"></i> Kembali Lihat Pembahasan
        </button>
    </div>

    <!-- Security Toast for Readonly/Result Pages -->
    <div id="readonly-ss-toast" class="fixed top-6 left-1/2 -translate-x-1/2 z-[9995] hidden bg-[#1F366A] text-white text-xs sm:text-sm font-bold px-5 py-3 rounded-xl shadow-2xl border-2 border-[#FFBE2A] flex items-center space-x-2.5 max-w-[92vw]">
        <i class="fa-solid fa-shield-halved text-[#FFBE2A] text-base"></i>
        <span id="readonly-ss-toast-msg">Fitur tangkapan layar dinonaktifkan</span>
    </div>

    <script>
        (function() {
            const curtain = document.getElementById('readonly-ss-curtain');
            const dismissBtn = document.getElementById('btn-dismiss-readonly-curtain');
            const toast = document.getElementById('readonly-ss-toast');
            const toastMsg = document.getElementById('readonly-ss-toast-msg');
            let toastTimer = null;
            let hardLocked = false;

            function showToast(msg) {
                if (!toast || !toastMsg) return;
                toastMsg.innerText = msg;
                toast.classList.remove('hidden');
                clearTimeout(toastTimer);
                toastTimer = setTimeout(() => toast.classList.add('hidden'), 3200);
            }

            function wipeClipboard() {
                try {
                    if (navigator.clipboard && navigator.clipboard.writeText) {
                        navigator.clipboard.writeText('Screenshot & salin soal dinonaktifkan - Bimbel Cemerlang');
                    }
                } catch (err) {}
            }

            function activateCurtain(reason, lockUntilClick = false) {
                if (lockUntilClick) hardLocked = true;
                document.body.classList.add('anti-ss-blackout');
                if (curtain) curtain.classList.remove('hidden');
                wipeClipboard();
                if (reason) showToast(reason);
            }

            function deactivateCurtain() {
                hardLocked = false;
                document.body.classList.remove('anti-ss-blackout');
                if (curtain) curtain.classList.add('hidden');
            }

            dismissBtn?.addEventListener('click', function() {
                window.focus();
                deactivateCurtain();
            });

            // Block Screen Sharing / Recording APIs in browser context
            if (navigator.mediaDevices && navigator.mediaDevices.getDisplayMedia) {
                try {
                    navigator.mediaDevices.getDisplayMedia = function() {
                        activateCurtain('Perekaman & tangkapan layar dinonaktifkan!', true);
                        return Promise.reject(new DOMException('Screen capture disabled', 'NotAllowedError'));
                    };
                } catch (e) {}
            }

            // Apply lock class to body
            document.body.classList.add('anti-ss-zone');

            document.addEventListener('contextmenu', function(e) {
                e.preventDefault();
                showToast('Klik kanan dinonaktifkan untuk melindungi kunci jawaban');
                return false;
            });

            ['copy', 'cut', 'paste', 'dragstart', 'selectstart'].forEach(evt => {
                document.addEventListener(evt, function(e) {
                    e.preventDefault();
                    if (evt === 'copy' || evt === 'cut') {
                        wipeClipboard();
                        showToast('Fitur salin kunci jawaban dinonaktifkan');
                    }
                    return false;
                });
            });

            const isScreenshotKey = (e) => (
                e.key === 'PrintScreen' || e.code === 'PrintScreen' || e.keyCode === 44 ||
                e.key === 'Meta' || e.key === 'OS' || e.key === 'Super' ||
                ((e.metaKey || e.ctrlKey) && e.shiftKey && ['S', 's', 'P', 'p', 'A', 'a', '3', '4', '5', '6', 'I', 'i', 'J', 'j', 'C', 'c'].includes(e.key)) ||
                (e.ctrlKey && ['p', 'P', 's', 'S', 'u', 'U', 'c', 'C'].includes(e.key)) ||
                e.key === 'F12' || e.keyCode === 123
            );

            window.addEventListener('keydown', function(e) {
                if (e.key === 'Meta' || e.key === 'OS' || e.key === 'Super' || e.metaKey) {
                    activateCurtain('Tombol sistem / tangkapan layar dinonaktifkan pada halaman ini', true);
                    return;
                }
                if (isScreenshotKey(e)) {
                    e.preventDefault();
                    activateCurtain('Screenshot, cetak, dan salin konten dinonaktifkan!', true);
                    return false;
                }
            }, true);

            window.addEventListener('keyup', function(e) {
                if (e.key === 'PrintScreen' || e.code === 'PrintScreen' || e.keyCode === 44) {
                    activateCurtain('Tangkapan layar (PrintScreen) dinonaktifkan!', true);
                }
            }, true);

            window.addEventListener('beforeprint', function() {
                activateCurtain('Pencetakan / Simpan PDF dinonaktifkan!', true);
            });

            // Instant blackout when cursor leaves browser viewport (prevents clicking taskbar/Linux/Windows snip tools)
            document.documentElement.addEventListener('mouseleave', function() {
                activateCurtain();
            });
            document.documentElement.addEventListener('mouseenter', function() {
                if (!hardLocked && document.hasFocus() && document.visibilityState === 'visible') {
                    deactivateCurtain();
                }
            });

            window.addEventListener('blur', function() {
                activateCurtain(null, true);
            });

            document.addEventListener('visibilitychange', function() {
                if (document.visibilityState === 'hidden') {
                    activateCurtain(null, true);
                }
            });

            // Mobile: block 3-finger / multi-touch swipe screenshot gestures & swipe-down quick settings
            document.addEventListener('touchstart', function(e) {
                if (e.touches && e.touches.length >= 2) {
                    activateCurtain('Gestur multi-jari / screenshot dinonaktifkan pada halaman ini!', true);
                }
            }, { passive: true, capture: true });

            document.addEventListener('touchmove', function(e) {
                if (e.touches && e.touches.length >= 2) {
                    activateCurtain('Gestur multi-jari / screenshot dinonaktifkan!', true);
                }
            }, { passive: true, capture: true });

            document.addEventListener('selectionchange', function() {
                try { window.getSelection()?.removeAllRanges(); } catch (err) {}
            });

            window.addEventListener('pagehide', function() {
                activateCurtain(null, true);
            });

            document.addEventListener('freeze', function() {
                activateCurtain(null, true);
            });

            // Continuous 80ms focus check catches Linux (Flameshot/Spectacle/GNOME) & Windows Snipping Tool focus grabs
            setTimeout(() => {
                setInterval(function() {
                    if (!document.hasFocus() || document.hidden) {
                        activateCurtain();
                    }
                }, 80);
            }, 300);
        })();
    </script>
@endif
