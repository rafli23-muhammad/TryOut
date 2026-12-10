<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class AiQuestionService
{
    public const DEFAULT_MODEL = 'gemini-3.5-flash-lite';

    public const FALLBACK_MODELS = [
        'gemini-3.5-flash-lite',
        'gemini-2.5-flash-lite',
        'gemini-3-flash',
        'gemini-2.5-flash',
    ];

    /**
     * Resolve Gemini API key from persistent TryoutDataStore settings or environment.
     */
    public static function getApiKey(): ?string
    {
        $data = TryoutDataStore::read();
        $stored = trim((string) ($data['ai_settings']['gemini_api_key'] ?? ''));
        if ($stored !== '') {
            return $stored;
        }

        $envKey = trim((string) (config('services.gemini.key') ?: env('GEMINI_API_KEY', '')));
        return $envKey !== '' ? $envKey : null;
    }

    /**
     * Save Gemini API key into persistent TryoutDataStore.
     */
    public static function saveApiKey(?string $apiKey): void
    {
        $data = TryoutDataStore::read();
        $clean = trim((string) $apiKey);
        if ($clean === '') {
            unset($data['ai_settings']['gemini_api_key']);
        } else {
            $data['ai_settings']['gemini_api_key'] = $clean;
        }
        $data['ai_settings']['updated_at'] = date('Y-m-d H:i:s');
        TryoutDataStore::write($data);
    }

    public static function hasApiKey(): bool
    {
        return self::getApiKey() !== null;
    }

    protected static function buildExtractionPrompt(string $sourceDesc, string $packageTitle = ''): string
    {
        return "Anda adalah sistem ekstraksi soal ujian Try Out Indonesia (SNBT / UTBK / TKA SD / TKA SMP / TKA SMA).\n"
            . "Sumber dokumen: {$sourceDesc}\n"
            . ($packageTitle !== '' ? "Nama Paket Target: {$packageTitle}\n" : '')
            . "Tugas WAJIB:\n"
            . "1. Baca seluruh halaman dokumen (Halaman 1, 2, 3, dst) secara lengkap. Jika tata letak 2 kolom, baca KOLOM KIRI dari atas ke bawah terlebih dahulu, lalu KOLOM KANAN dari atas ke bawah pada setiap halaman.\n"
            . "2. HANYA ekstrak butir SOAL UJIAN yang benar-benar ada! JANGAN mengarang/membuat soal palsu dari halaman sampul (cover), daftar isi, petunjuk umum pengisian, header/footer bimbel, kata pengantar, tabel rekap kunci jawaban ringkas tanpa teks soal, halaman kosong, atau paragraf bacaan pengantar yang berdiri sendiri. Jika suatu halaman/bagian tidak memuat soal nyata, kembalikan `\"questions\": []`.\n"
            . "   - Jika wacana/teks bacaan digunakan untuk beberapa soal (mis. \"Teks untuk soal nomor 1–3\"), JANGAN jadikan wacana itu soal terpisah — sertakan teks/ringkasan wacana yang relevan ke dalam `text` soal nomor tersebut.\n"
            . "   - JANGAN lewatkan nomor soal nyata yang ada! Periksa urutan nomor 1, 2, 3, ... hingga nomor terakhir pada naskah soal, dan gabungkan soal yang terpotong antar-kolom/halaman menjadi satu soal utuh.\n"
            . "3. Ekstrak SEMUA jenis soal tanpa terkecuali:\n"
            . "   - 'pg': Pilihan Ganda 1 jawaban benar (opsi A–E, termasuk soal pernyataan bernomor (1),(2),(3)/(I),(II),(III) selama opsinya berupa A–E dan hanya 1 jawaban benar).\n"
            . "   - 'mcma': Pilihan Ganda Kompleks >1 jawaban benar — ciri: kotak centang (☐/□) atau instruksi \"jawaban benar lebih dari satu\" / \"pilih semua jawaban yang benar\" / \"beri tanda centang\". Tetap petakan tiap pilihan berurutan ke key \"A\",\"B\",\"C\",\"D\",\"E\" pada `options` (tanpa menulis simbol ☐), dan isi `correct_answer` array misal [\"A\",\"C\"].\n"
            . "   - 'matrix_tf': Tabel pernyataan Majemuk berisi 2 atau lebih pernyataan yang masing-masing dinilai Benar/Salah, B/S, Ya/Tidak, Sesuai/Tidak Sesuai, Setuju/Tidak Setuju, atau Tepat/Tidak Tepat (TANPA opsi A–E). Isi array `statements` dengan tiap kalimat pernyataan, dan `correct_answer` object {\"0\":\"Benar\",\"1\":\"Salah\",...} (Ya/Sesuai/Setuju/Tepat = \"Benar\"; Tidak/Tidak Sesuai/Tidak Setuju/Tidak Tepat = \"Salah\").\n"
            . "   - 'tf': Benar/Salah TUNGGAL (HANYA jika tepat 1 pernyataan saja yang dijawab Benar atau Salah; jangan pakai 'tf' untuk tabel banyak pernyataan).\n"
            . "   - Jika soal memiliki tabel data (mis. Toko A/B/C/D), sertakan isi tabel secara rapi pada `text`.\n"
            . "4. Jika dokumen memuat kunci jawaban atau pembahasan terpisah, cocokkan kembali ke nomor soal masing-masing.\n"
            . "5. Penulisan simbol matematika & rumus:\n"
            . "   - Untuk himpunan, pertidaksamaan, dan simbol sederhana, GUNAKAN simbol Unicode bersih TANPA kode LaTeX mentah (contoh: `P = {x | 2 ≤ x < 8, x ∈ bilangan prima}`, opsi `{2, 5, 7}`, `∠BCD = 110°`, `sin β = 3/4` — JANGAN tulis `\\{`, `\\}`, `\\mid`, `\\le`, `\\in`, atau `\\text{...}`).\n"
            . "   - Gunakan KaTeX (`\$...\$` atau `\$\$...\$\$`) untuk SEMUA pecahan bertingkat (`\$\\frac{1}{2}\$`, `\$\\frac{\\sqrt{7}}{4}\$`), pecahan campuran (`\$1\\frac{1}{5}\$`, `\$1\\frac{4}{5}\$`), pangkat rumit (`\$10^{-5}\$`), logaritma/limit/integral/sigma (`\$\\log_2 8\$`, `\$\\lim_{x \\to 0}\$`, `\$\\int_0^1 x^2 dx\$`), matriks (`\$\\begin{pmatrix} a & b \\\\ c & d \\end{pmatrix}\$`), sistem persamaan (`\$\\begin{cases} x+2y \\le 8 \\\\ 3x+2y \\le 12 \\end{cases}\$`), maupun reaksi/indeks kimia (`\$H_2SO_4\$`), dan PASTIKAN selalu diapit tanda `\$` pembuka dan penutup.\n"
            . "   - PERHATIAN KHUSUS PECAHAN CAMPURAN: Bila ada angka bulat di depan pecahan bertingkat (misalnya `1` diikuti pecahan `1/5`), tulis sebagai pecahan campuran `\$1\\frac{1}{5}\$`, JANGAN pernah digabung menjadi `11/5` atau `14/5`! Sebaliknya, JANGAN menggabungkan tanda tambah `+` di depan pecahan biasa (mis. `+ \\frac{1}{2}`) menjadi `1\\frac{1}{2}`!\n"
            . "   - PENTING FORMAT JSON: Setiap backslash LaTeX di dalam string JSON WAJIB ditulis ganda (`\\\\frac`, `\\\\sqrt`, `\\\\begin`, `\\\\times`, `\\\\text`), dan untuk simbol kali/derajat/satuan lebih baik langsung tulis Unicode (`×`, `°`, `cm³`) agar tidak pernah berubah menjadi karakter tab/kontrol.\n"
            . "6. Tuliskan pembahasan yang padat dan akurat (2-3 kalimat inti per soal) agar seluruh soal dan pembahasannya termuat lengkap.\n"
            . "7. Kembalikan HANYA JSON valid berurutan berdasarkan `number` (1, 2, 3, ...) dengan struktur:\n"
            . '{"last_question_number":1,"question_numbers_found":[1],"questions":[{"number":1,"page":1,"has_diagram":false,"image_index":null,"type":"pg","text":"...","options":{"A":"...","B":"...","C":"...","D":"...","E":"..."},"statements":[],"correct_answer":"A","explanation":"..."}]}' . "\n"
            . "Aturan field:\n"
            . "- last_question_number: angka nomor soal TERAKHIR yang terlihat pada dokumen/bagian ini.\n"
            . "- question_numbers_found: daftar array angka semua nomor soal yang terlihat pada dokumen/bagian ini sebelum mengekstrak `questions`.\n"
            . "- type: WAJIB pilih persis satu dari: 'pg', 'mcma', 'tf', 'matrix_tf'.\n"
            . "  * 'pg': Pilihan Ganda 1 jawaban benar (`correct_answer`: 'A'..'E').\n"
            . "  * 'mcma': Pilihan Ganda Kompleks >1 jawaban benar / checkbox ☐ (`options`: {'A':'...','B':'...'}, `correct_answer`: ['A','C']).\n"
            . "  * 'tf': Benar/Salah 1 pernyataan tunggal (`options`: {'Benar':'Benar (True)','Salah':'Salah (False)'}, `correct_answer`: 'Benar' atau 'Salah').\n"
            . "  * 'matrix_tf': Tabel Benar/Salah Majemuk dengan >=2 pernyataan (`statements`: ['...','...'], `options`: [], `correct_answer`: {'0':'Benar','1':'Salah',...}).\n"
            . "- page: nomor halaman sumber (angka, mulai 1).\n"
            . "- has_diagram: true HANYA jika soal tersebut benar-benar disertai gambar/diagram/foto ilustrasi pada halaman (JANGAN set true untuk soal teks biasa atau sekadar tabel angka/teks).\n"
            . "- image_index: jika daftar [Kandidat Gambar image_index=X] dilampirkan atau ada penanda `[Gambar image_index=X]` di naskah Word, isi dengan angka integer ID gambar yang benar-benar cocok dengan soal tersebut; abaikan logo/watermark; isi null bila soal tidak memiliki gambar. JANGAN menyertakan teks `[Gambar image_index=...]` ke dalam `text`.\n"
            . "- Jangan sertakan awalan '1. ' pada text atau 'A. ' pada isi opsi.\n"
            . "- Pastikan seluruh soal terekstrak urut dari nomor 1 hingga nomor terakhir.";
    }

    protected static function normalizeQuestionTypeAlias(string $rawType): string
    {
        $t = strtolower(trim($rawType));
        $t = preg_replace('/[\s\-]+/', '_', $t) ?? $t;
        if (in_array($t, ['mcma', 'pgk', 'pg_kompleks', 'pilihan_ganda_kompleks', 'multi', 'multi_choice', 'multiple_answer', 'multiple_answers', 'complex', 'complex_pg', 'checkbox'], true)) {
            return 'mcma';
        }
        if (in_array($t, ['matrix_tf', 'matrix', 'tabel_benar_salah', 'benar_salah_majemuk', 'bs_majemuk', 'table_tf', 'tf_matrix', 'benar_salah_tabel'], true)) {
            return 'matrix_tf';
        }
        if (in_array($t, ['tf', 'benar_salah', 'benar/salah', 'true_false', 'bs'], true)) {
            return 'tf';
        }
        return 'pg';
    }

    protected static function normalizeBinaryTfValue(mixed $val, string $default = 'Benar'): string
    {
        $v = strtolower(trim((string) $val));
        if ($v === '') {
            return $default;
        }
        if (in_array($v, ['salah', 's', 'false', 'f', 'tidak', 'tidak sesuai', 'tidak tepat', 'tidak setuju', 'tdk', '0', 'no'], true)
            || str_contains($v, 'salah')
            || str_starts_with($v, 'tidak')) {
            return 'Salah';
        }
        if (in_array($v, ['benar', 'b', 'true', 't', 'ya', 'sesuai', 'tepat', 'setuju', '1', 'yes'], true)
            || str_contains($v, 'benar')) {
            return 'Benar';
        }
        return $default;
    }

    protected static function extractMcmaLetters(mixed $rawCorrect, array $validKeys = ['A', 'B', 'C', 'D', 'E']): array
    {
        $items = [];
        if (is_array($rawCorrect)) {
            foreach ($rawCorrect as $k => $v) {
                if (is_string($k) && preg_match('/^[A-Ea-e]$/', $k) && ($v === true || $v === 1 || $v === '1' || strcasecmp((string) $v, 'Benar') === 0)) {
                    $items[] = strtoupper($k);
                } else {
                    $items[] = (string) $v;
                }
            }
        } else {
            $str = trim((string) $rawCorrect);
            // Compact letter string e.g. "AC" or "ABC"
            if (preg_match('/^[A-Ea-e]{2,5}$/', $str)) {
                $items = str_split(strtoupper($str));
            } else {
                $parts = preg_split('/\s*(?:,|;|&|\bdan\b|\batau\b)\s*/i', $str) ?: [];
                $items = $parts;
            }
        }

        $letters = [];
        foreach ($items as $it) {
            $trimmed = strtoupper(trim((string) $it));
            $let = null;
            if (preg_match('/^\(?([A-E])\)?(?:[\.\)\s]|$)/', $trimmed, $m)) {
                $let = $m[1];
            } elseif (preg_match('/^\(?([1-5])\)?(?:[\.\)\s]|$)/', $trimmed, $m)) {
                // Support Indonesian MCMA numeric keys e.g. "(2) dan (3)" -> ['B', 'C']
                $let = chr(64 + (int) $m[1]);
            }
            if ($let !== null && (empty($validKeys) || in_array($let, $validKeys, true)) && !in_array($let, $letters, true)) {
                $letters[] = $let;
            }
        }
        return $letters;
    }

    /**
     * Detect phantom items generated from covers, instructions, table-of-contents, headers, or key tables.
     */
    protected static function isNonQuestionNoise(string $rawTextVal, array $cleanOptions, array $statements, ?int $imageIndex): bool
    {
        if (!empty($statements) || count($cleanOptions) >= 2) {
            return false;
        }

        $low = mb_strtolower(trim($rawTextVal));
        if ($low === '') {
            return true;
        }

        $noisePattern = '/^(?:'
            . 'daftar\s+isi|kata\s+pengantar|petunjuk(?:\s+umum)?(?:\s+(?:pengerjaan|pengisian))?(?:\s+(?:soal|ujian))?|'
            . 'selamat\s+mengerjakan|lembar\s+jawaban|halaman\s+kosong|'
            . 'kunci\s+jawaban(?:\s+dan\s+pembahasan)?|kunci\s+&\s+pembahasan|'
            . 'bimbingan\s+belajar\s+\w+|bimbel\s+cemerlang|'
            . 'bacalah\s+(?:teks|bacaan|wacana)\s+berikut(?:\s+untuk\s+(?:menjawab\s+)?soal\s+nomor\s+[\d\s\-s\.d,]+)?'
            . ')[\.\:\s]*$/iu';

        if ($imageIndex === null && empty($cleanOptions) && preg_match($noisePattern, $low)) {
            return true;
        }

        return false;
    }

    /**
     * Normalize raw AI JSON question items into consistent application schema.
     */
    protected static function normalizeAiQuestions(array $rawQuestions): array
    {
        $normalized = [];
        foreach ($rawQuestions as $idx => $rq) {
            if (!is_array($rq)) {
                continue;
            }
            $rawTextVal = trim((string) ($rq['text'] ?? $rq['question'] ?? $rq['pertanyaan'] ?? $rq['soal'] ?? ''));
            $hasVisualOrBody = (isset($rq['image_index']) && is_numeric($rq['image_index']))
                || !empty($rq['image'])
                || !empty($rq['statements'])
                || (!empty($rq['options']) && is_array($rq['options']));
            if ($rawTextVal === '') {
                if (!$hasVisualOrBody) {
                    continue;
                }
                $rawTextVal = 'Perhatikan gambar dan pernyataan berikut ini.';
            }

            $type = self::normalizeQuestionTypeAlias((string) ($rq['type'] ?? 'pg'));

            // Extract statements safely even if AI put them under 'tf' or passed statement objects
            $statements = [];
            $extractedStmtAnswers = [];
            $rawStmts = is_array($rq['statements'] ?? null) ? $rq['statements'] : [];
            foreach ($rawStmts as $sIdx => $st) {
                if (is_array($st)) {
                    $stText = trim((string) ($st['statement'] ?? $st['pernyataan'] ?? $st['text'] ?? $st['label'] ?? ''));
                    if ($stText !== '') {
                        $statements[] = $stText;
                        $ansCandidate = $st['answer'] ?? $st['correct_answer'] ?? $st['kunci'] ?? $st['key'] ?? null;
                        if ($ansCandidate !== null) {
                            $extractedStmtAnswers[count($statements) - 1] = $ansCandidate;
                        }
                    }
                } else {
                    $cleanSt = trim((string) $st);
                    if ($cleanSt !== '') {
                        $statements[] = $cleanSt;
                    }
                }
            }

            // Detect checkbox glyphs or multi-select instructions & normalize options keys
            $rawOptions = is_array($rq['options'] ?? null) ? $rq['options'] : [];
            $hasCheckboxCue = (bool) preg_match('/(?:☐|□|▢|\x{F0A0}|\x{F0FE}|\x{2610}|\x{25A1}|jawaban\s+benar\s+lebih\s+dari\s+satu|pilih(?:lah)?\s+lebih\s+dari\s+satu|lebih\s+dari\s+satu\s+jawaban|beri\s+tanda\s+centang|pilihan\s+ganda\s+kompleks)/iu', $rawTextVal);

            $cleanOptions = [];
            $seqIdx = 0;
            foreach ($rawOptions as $k => $v) {
                if (is_array($v)) {
                    $vStr = trim((string) ($v['text'] ?? $v['label'] ?? $v['value'] ?? ''));
                } else {
                    $vStr = trim((string) $v);
                }
                if (preg_match('/^(?:☐|□|▢|\x{F0A0}|\x{F0FE}|\x{2610}|\x{25A1})\s+/u', $vStr)) {
                    $hasCheckboxCue = true;
                    $vStr = trim((string) preg_replace('/^(?:☐|□|▢|\x{F0A0}|\x{F0FE}|\x{2610}|\x{25A1})+\s*/u', '', $vStr));
                }
                if ($vStr === '') {
                    $seqIdx++;
                    continue;
                }
                $keyStr = is_string($k) ? trim($k) : '';
                if (preg_match('/^[A-Za-z]$/', $keyStr)) {
                    $cleanOptions[strtoupper($keyStr)] = $vStr;
                } elseif (strcasecmp($keyStr, 'Benar') === 0 || strcasecmp($keyStr, 'Salah') === 0) {
                    $cleanOptions[ucfirst(strtolower($keyStr))] = $vStr;
                } else {
                    $letter = $seqIdx < 26 ? chr(65 + $seqIdx) : (string) $seqIdx;
                    $cleanOptions[$letter] = $vStr;
                }
                $seqIdx++;
            }

            $rawCorrect = $rq['correct_answer'] ?? null;

            // Detect Benar/Salah-only option pairs accidentally tagged as 'pg'
            $optValsLower = array_map(fn($x) => strtolower(trim((string) $x)), array_values($cleanOptions));
            $isPureTfPair = count($cleanOptions) === 2
                && ((in_array('benar', $optValsLower, true) && in_array('salah', $optValsLower, true))
                    || (in_array('benar (true)', $optValsLower, true) && in_array('salah (false)', $optValsLower, true))
                    || (isset($cleanOptions['Benar']) && isset($cleanOptions['Salah'])));

            // Check if correct_answer looks like a matrix of Benar/Salah entries
            $looksLikeMatrixCorrect = false;
            if (is_array($rawCorrect) && !empty($rawCorrect)) {
                $tfHits = 0;
                foreach ($rawCorrect as $cv) {
                    $lowCv = strtolower(trim((string) $cv));
                    if (in_array($lowCv, ['benar', 'salah', 'b', 's', 'ya', 'tidak', 'sesuai', 'tidak sesuai', 'tepat', 'tidak tepat', 'setuju', 'tidak setuju'], true)) {
                        $tfHits++;
                    }
                }
                if ($tfHits >= 2 && $tfHits === count($rawCorrect)) {
                    $looksLikeMatrixCorrect = true;
                }
            }

            // Promote to matrix_tf when >=2 statements exist or AI tagged matrix data as tf/pg
            if (count($statements) >= 2 && ($type === 'tf' || $type === 'matrix_tf' || empty($cleanOptions) || $isPureTfPair)) {
                $type = 'matrix_tf';
            } elseif (($type === 'tf' || $type === 'matrix_tf') && empty($statements) && !$isPureTfPair && count($cleanOptions) >= 2 && ($type === 'matrix_tf' || $looksLikeMatrixCorrect)) {
                $statements = array_values($cleanOptions);
                $type = 'matrix_tf';
            } elseif ($type === 'pg' && empty($statements) && $looksLikeMatrixCorrect && count($cleanOptions) >= 2 && !$isPureTfPair) {
                $statements = array_values($cleanOptions);
                $type = 'matrix_tf';
            } elseif ($type === 'matrix_tf' && count($statements) === 1 && empty($cleanOptions)) {
                // Single statement table -> keep as matrix_tf only if explicitly array answer, else tf
                $type = is_array($rawCorrect) ? 'matrix_tf' : 'tf';
            } elseif ($type === 'matrix_tf' && empty($statements)) {
                $type = 'tf';
            }

            if ($type === 'pg' && $isPureTfPair && empty($statements)) {
                $type = 'tf';
            }

            // Promote pg -> mcma when multiple answer letters exist or explicit checkbox/PGK cue is present
            $validKeys = array_keys($cleanOptions);
            $mcmaLetters = ($type === 'pg' || $type === 'mcma') ? self::extractMcmaLetters($rawCorrect, !empty($validKeys) ? $validKeys : ['A', 'B', 'C', 'D', 'E']) : [];
            if ($type === 'pg' && (count($mcmaLetters) >= 2 || ($hasCheckboxCue && count($cleanOptions) >= 2))) {
                $type = 'mcma';
            }

            if ($type === 'tf') {
                $options = ['Benar' => 'Benar (True)', 'Salah' => 'Salah (False)'];
                $correct = self::normalizeBinaryTfValue($rawCorrect ?? ($extractedStmtAnswers[0] ?? 'Benar'), 'Benar');
            } elseif ($type === 'matrix_tf') {
                $options = $statements;
                $normMatrix = [];
                $arrCorrect = [];
                $letterMap = [];
                if (is_array($rawCorrect)) {
                    foreach ($rawCorrect as $rk => $rv) {
                        if (is_string($rk) && preg_match('/^\(?([A-Za-z])\)?$/', trim($rk), $lm)) {
                            $letterMap[strtoupper($lm[1])] = $rv;
                        }
                    }
                    $arrCorrect = array_values($rawCorrect);
                } elseif (is_string($rawCorrect) && trim($rawCorrect) !== '') {
                    $strRaw = trim($rawCorrect);
                    if (preg_match_all('/\(([A-Za-z])\)\s*(Benar|Salah|Ya|Tidak|Sesuai|Tidak\s+Sesuai|B|S)/i', $strRaw, $lmAll, PREG_SET_ORDER)) {
                        foreach ($lmAll as $lMatch) {
                            $letterMap[strtoupper($lMatch[1])] = $lMatch[2];
                        }
                    } else {
                        $arrCorrect = preg_split('/\s*[,;]\s*/', $strRaw) ?: [];
                    }
                }
                foreach ($statements as $sIdx => $st) {
                    $colLet = chr(65 + $sIdx);
                    $val = $extractedStmtAnswers[$sIdx]
                        ?? ($rawCorrect[(string) $sIdx] ?? ($rawCorrect[$sIdx] ?? ($letterMap[$colLet] ?? ($arrCorrect[$sIdx] ?? 'Benar'))));
                    $normMatrix[(string) $sIdx] = self::normalizeBinaryTfValue($val, 'Benar');
                }
                $correct = $normMatrix;
            } elseif ($type === 'mcma') {
                $options = $cleanOptions;
                $correct = !empty($mcmaLetters) ? $mcmaLetters : ['A'];
            } else {
                $options = $cleanOptions;
                $firstKey = !empty($validKeys) ? $validKeys[0] : 'A';
                if (is_array($rawCorrect)) {
                    $single = strtoupper(trim((string) ($rawCorrect[0] ?? $firstKey)));
                } else {
                    $single = strtoupper(trim((string) ($rawCorrect ?? $firstKey)));
                }
                if (preg_match('/^([A-E])(?:[\.\)\s]|$)/', $single, $lm)) {
                    $single = $lm[1];
                } elseif (!in_array($single, $validKeys, true)) {
                    $single = $firstKey;
                }
                $correct = $single;
            }

            $imageIndex = (isset($rq['image_index']) && is_numeric($rq['image_index'])) ? (int) $rq['image_index'] : null;

            if (self::isNonQuestionNoise($rawTextVal, $cleanOptions, $statements, $imageIndex)) {
                continue;
            }

            $qNumber = isset($rq['number']) && is_numeric($rq['number']) ? (int) $rq['number'] : 0;
            if (preg_match('/^\s*(?:Soal\s*(?:No\.?\s*)?)?(\d{1,3})[\.\)]\s+\S/iu', $rawTextVal, $numPrefixMatch)) {
                $explicitNum = (int) $numPrefixMatch[1];
                if ($explicitNum >= 1 && $explicitNum <= 150 && ($qNumber <= 0 || $explicitNum !== $qNumber)) {
                    $qNumber = $explicitNum;
                }
            }
            if ($qNumber <= 0) {
                $qNumber = $idx + 1;
            }

            $refinedItem = PdfQuestionExtractor::aiRefineQuestion([
                'number' => $qNumber,
                'page' => isset($rq['page']) ? max(1, (int) $rq['page']) : null,
                'has_diagram' => !empty($rq['has_diagram']) || $imageIndex !== null,
                'image_index' => $imageIndex,
                'used_ai' => true,
                'type' => $type,
                'text' => $rawTextVal,
                'image' => $rq['image'] ?? null,
                'options' => $options,
                'statements' => $statements,
                'correct_answer' => $correct,
                'explanation' => (string) ($rq['explanation'] ?? 'Pembahasan dari ekstraksi AI.'),
            ]);
            $refinedItem['_doc_order'] = $idx;
            $normalized[] = $refinedItem;
        }

        // Deduplicate true overlapping chunk duplicates (never dropping distinct multi-section questions)
        $deduped = [];
        $makeSig = static fn(array $q): string => preg_replace('/[^a-z0-9]/', '', mb_strtolower(mb_substr((string) ($q['text'] ?? ''), 0, 100))) ?? '';
        $itemRichness = static fn(array $q): int => mb_strlen((string) ($q['text'] ?? ''))
            + count($q['options'] ?? []) * 20
            + count($q['statements'] ?? []) * 20
            + (isset($q['image_index']) ? 10 : 0);

        foreach ($normalized as $qItem) {
            $num = (int) ($qItem['number'] ?? 0);
            $sig = $makeSig($qItem);
            $merged = false;

            if ($num > 0) {
                foreach ($deduped as $dIdx => $existing) {
                    if ((int) ($existing['number'] ?? 0) !== $num) {
                        continue;
                    }
                    $eSig = $makeSig($existing);
                    $isSameQuestion = ($sig !== '' && $eSig !== '' && ($sig === $eSig || str_starts_with($sig, substr($eSig, 0, 28)) || str_starts_with($eSig, substr($sig, 0, 28))))
                        || ($sig === '' && $eSig === '');
                    if (!$isSameQuestion && $sig !== '' && $eSig !== '') {
                        similar_text(substr($sig, 0, 80), substr($eSig, 0, 80), $pct);
                        $pA = $qItem['page'] ?? null;
                        $pB = $existing['page'] ?? null;
                        $adjacentPage = ($pA === null || $pB === null || abs((int) $pA - (int) $pB) <= 1);
                        if ($pct >= 88.0 || ($adjacentPage && $pct >= 55.0)) {
                            $isSameQuestion = true;
                        } elseif ($adjacentPage) {
                            // Cross-page overlapping cut can leave identical options while first sentence differs
                            $optsA = array_filter(array_map('trim', (array) ($qItem['options'] ?? [])), fn($v) => $v !== '');
                            $optsB = array_filter(array_map('trim', (array) ($existing['options'] ?? [])), fn($v) => $v !== '');
                            if (count($optsA) >= 2 && count(array_intersect($optsA, $optsB)) >= 2) {
                                $isSameQuestion = true;
                            }
                        }
                    }

                    if ($isSameQuestion) {
                        if ($itemRichness($qItem) > $itemRichness($existing)) {
                            if (!isset($qItem['image_index']) && isset($existing['image_index'])) {
                                $qItem['image_index'] = $existing['image_index'];
                                $qItem['has_diagram'] = true;
                            }
                            $qItem['_doc_order'] = min((int) ($existing['_doc_order'] ?? 0), (int) ($qItem['_doc_order'] ?? 0));
                            $deduped[$dIdx] = $qItem;
                        }
                        $merged = true;
                        break;
                    }
                }
            }

            if (!$merged) {
                $deduped[] = $qItem;
            }
        }

        // Always sort deterministically so questions never appear scrambled after chunks/recovery
        $nums = array_filter(array_column($deduped, 'number'), fn($n) => (int) $n > 0);
        $dupCount = count($nums) - count(array_unique($nums));
        $hasPages = count(array_filter($deduped, fn($q) => !empty($q['page']))) >= (int) ceil(count($deduped) / 2);

        if ($dupCount >= 3) {
            // Multi-section exam with restarted numbering (e.g. 1..15 + 1..15)
            if ($hasPages) {
                usort($deduped, static function ($a, $b) {
                    $cmp = ((int) ($a['page'] ?? 999999)) <=> ((int) ($b['page'] ?? 999999));
                    if ($cmp !== 0) return $cmp;
                    $na = (int) ($a['number'] ?? 0);
                    $nb = (int) ($b['number'] ?? 0);
                    $cmp = ($na > 0 ? $na : 999999) <=> ($nb > 0 ? $nb : 999999);
                    if ($cmp !== 0) return $cmp;
                    return ((int) ($a['_doc_order'] ?? 0)) <=> ((int) ($b['_doc_order'] ?? 0));
                });
            } else {
                // Assign section groups monotonically by natural order so sections don't interleave
                $secIdx = 0;
                $seenInSec = [];
                $prevMaxInSec = 0;
                foreach ($deduped as &$q) {
                    $n = (int) ($q['number'] ?? 0);
                    if ($n > 0 && ($n <= 3 && $prevMaxInSec >= 5 || isset($seenInSec[$n]))) {
                        $secIdx++;
                        $seenInSec = [];
                        $prevMaxInSec = 0;
                    }
                    $q['_sec_group'] = $secIdx;
                    if ($n > 0) {
                        $seenInSec[$n] = true;
                        $prevMaxInSec = max($prevMaxInSec, $n);
                    }
                }
                unset($q);
                usort($deduped, static function ($a, $b) {
                    $cmp = ((int) ($a['_sec_group'] ?? 0)) <=> ((int) ($b['_sec_group'] ?? 0));
                    if ($cmp !== 0) return $cmp;
                    $na = (int) ($a['number'] ?? 0);
                    $nb = (int) ($b['number'] ?? 0);
                    $cmp = ($na > 0 ? $na : 999999) <=> ($nb > 0 ? $nb : 999999);
                    if ($cmp !== 0) return $cmp;
                    return ((int) ($a['_doc_order'] ?? 0)) <=> ((int) ($b['_doc_order'] ?? 0));
                });
            }
        } else {
            // Single sequential exam: always sort strictly ascending by question number
            usort($deduped, static function ($a, $b) {
                $na = (int) ($a['number'] ?? 0);
                $nb = (int) ($b['number'] ?? 0);
                $cmp = ($na > 0 ? $na : 999999) <=> ($nb > 0 ? $nb : 999999);
                if ($cmp !== 0) return $cmp;
                $cmp = ((int) ($a['page'] ?? 999999)) <=> ((int) ($b['page'] ?? 999999));
                if ($cmp !== 0) return $cmp;
                return ((int) ($a['_doc_order'] ?? 0)) <=> ((int) ($b['_doc_order'] ?? 0));
            });
        }

        foreach ($deduped as &$q) {
            unset($q['_doc_order'], $q['_sec_group']);
        }
        unset($q);

        return array_values($deduped);
    }

    /**
     * Extract structured questions from raw Word / Excel / CSV text via Gemini AI.
     */
    public static function extractQuestionsFromTextWithAi(string $rawText, string $sourceLabel = 'Dokumen', string $packageTitle = ''): array
    {
        return self::extractQuestionsFromDocumentWithAi($rawText, [], $sourceLabel, $packageTitle);
    }

    /**
     * Extract structured questions from Word / Excel / document text and/or embedded question images via Gemini AI.
     */
    public static function extractQuestionsFromDocumentWithAi(string $rawText, array $imagePaths = [], string $sourceLabel = 'Dokumen', string $packageTitle = ''): array
    {
        $apiKey = self::getApiKey();
        if (!$apiKey) {
            return ['success' => false, 'error' => 'Gemini API Key belum diatur.', 'questions' => []];
        }

        $cleanText = trim($rawText);
        $validImageInfos = [];
        foreach ($imagePaths as $imgPath) {
            if (!is_string($imgPath) || !file_exists($imgPath) || !is_readable($imgPath)) {
                continue;
            }
            $size = @filesize($imgPath);
            if ($size === false || $size <= 500 || $size > 15 * 1024 * 1024) {
                continue;
            }
            $ext = strtolower(pathinfo($imgPath, PATHINFO_EXTENSION));
            $mime = match ($ext) {
                'jpg', 'jpeg' => 'image/jpeg',
                'webp' => 'image/webp',
                'gif' => 'image/gif',
                default => 'image/png',
            };
            $rawBytes = @file_get_contents($imgPath);
            if (is_string($rawBytes) && $rawBytes !== '') {
                $validImageInfos[] = [
                    'size' => $size,
                    'part' => [
                        'inline_data' => [
                            'mime_type' => $mime,
                            'data' => base64_encode($rawBytes),
                        ],
                    ],
                ];
                if (count($validImageInfos) >= 60) {
                    break;
                }
            }
        }

        if ($cleanText === '' && empty($validImageInfos)) {
            return ['success' => false, 'error' => 'Konten teks dan gambar dokumen kosong.', 'questions' => []];
        }

        // Batch large image sets (> 10 images or > 14MB) in parallel chunks
        if (count($validImageInfos) > 10 || array_sum(array_column($validImageInfos, 'size')) > 14 * 1024 * 1024) {
            $imgChunks = self::chunkImageParts($validImageInfos, 10, 12 * 1024 * 1024);
            $batchPayloads = [];
            foreach ($imgChunks as $idx => $chunkParts) {
                $chunkPromptParts = [
                    ['text' => self::buildExtractionPrompt($sourceLabel, $packageTitle) . "\n(Bagian gambar " . ($idx + 1) . ' dari ' . count($imgChunks) . '. Ekstrak semua soal pada gambar-gambar ini beserta nomor aslinya.)'],
                ];
                if ($idx === 0 && $cleanText !== '') {
                    $chunkPromptParts[] = ['text' => "Konten teks dokumen ({$sourceLabel}):\n\n" . mb_substr($rawText, 0, 60000)];
                }
                foreach ($chunkParts as $ip) {
                    $chunkPromptParts[] = $ip;
                }
                $batchPayloads[] = $chunkPromptParts;
            }

            return self::executeBatchedPayloads($apiKey, $batchPayloads, $rawText);
        }

        // Batch large text documents (> 10,000 chars or > 12 detected numbered questions) into 10-question chunks
        $textChunks = self::splitLargeDocumentText($rawText, 10000, 10);
        if (count($textChunks) > 1) {
            $batchPayloads = [];
            foreach ($textChunks as $idx => $chunkStr) {
                $chunkPromptParts = [
                    ['text' => self::buildExtractionPrompt($sourceLabel, $packageTitle) . "\n(Bagian teks " . ($idx + 1) . ' dari ' . count($textChunks) . '. Ekstrak semua soal pada bagian ini beserta nomor aslinya.)'],
                    ['text' => "Konten teks dokumen ({$sourceLabel}):\n\n" . $chunkStr],
                ];
                if ($idx === 0) {
                    foreach ($validImageInfos as $info) {
                        $chunkPromptParts[] = $info['part'];
                    }
                }
                $batchPayloads[] = $chunkPromptParts;
            }

            return self::executeBatchedPayloads($apiKey, $batchPayloads, $rawText);
        }

        $parts = [
            ['text' => self::buildExtractionPrompt($sourceLabel, $packageTitle)],
        ];
        if ($cleanText !== '') {
            $parts[] = ['text' => "Konten teks dokumen ({$sourceLabel}):\n\n" . mb_substr($rawText, 0, 120000)];
        }
        foreach ($validImageInfos as $info) {
            $parts[] = $info['part'];
        }

        return self::executeExtractionWithRecovery($apiKey, $parts, $rawText);
    }

    /**
     * Extract structured questions directly from a PDF file (including scanned/image PDFs,
     * multi-column layouts, large 20-50+ question booklets, and math formulas) via Gemini Multimodal API.
     */
    public static function extractQuestionsFromPdfWithAi(string $pdfPath, string $rawText = '', string $packageTitle = '', array $extractedImages = []): array
    {
        $apiKey = self::getApiKey();
        if (!$apiKey) {
            return [
                'success' => false,
                'error' => 'Gemini API Key belum diatur.',
                'questions' => [],
            ];
        }

        if (!file_exists($pdfPath)) {
            return [
                'success' => false,
                'error' => 'Berkas PDF tidak ditemukan.',
                'questions' => [],
            ];
        }

        $fileSize = filesize($pdfPath);
        $pageCount = self::getPdfPageCount($pdfPath);

        // For dense 2-page PDFs (>=16 questions), multi-page PDFs (>= 3 pages), or > 16MB PDFs,
        // split into overlapping sub-PDFs using poppler-utils so 20, 30, 50+ questions extract without truncation.
        $denseTwoPage = ($pageCount === 2 && preg_match_all('/(?:^|\n|\s{2,})(?:Soal\s*(?:No\.?\s*)?|No\.?\s*)?(\d{1,3})[\.\)](?=\s*[^\d\s,\.]|$)/mu', $rawText, $m2) >= 16);
        if (($pageCount >= 3 || $denseTwoPage || ($fileSize !== false && $fileSize > 16 * 1024 * 1024)) && self::canSplitPdfPages()) {
            $chunkResult = self::extractLargePdfInPageChunks($apiKey, $pdfPath, max(1, $pageCount), $rawText, $packageTitle, $extractedImages);
            if ($chunkResult !== null) {
                return $chunkResult;
            }
        }

        $parts = [['text' => self::buildExtractionPrompt('PDF (.pdf)', $packageTitle)]];

        // Attach PDF bytes directly if within Gemini inline limit (~18 MB)
        if ($fileSize !== false && $fileSize > 0 && $fileSize <= 18 * 1024 * 1024) {
            $base64Pdf = base64_encode(file_get_contents($pdfPath));
            $parts[] = [
                'inline_data' => [
                    'mime_type' => 'application/pdf',
                    'data' => $base64Pdf,
                ],
            ];
            $parts = self::appendLabeledDiagramCandidates($parts, $extractedImages);
        } elseif (trim($rawText) !== '') {
            return self::extractQuestionsFromDocumentWithAi($rawText, [], 'PDF (.pdf)', $packageTitle);
        } else {
            return [
                'success' => false,
                'error' => 'Ukuran file PDF melebihi 18MB dan tidak memiliki lapisan teks.',
                'questions' => [],
            ];
        }

        return self::executeExtractionWithRecovery($apiKey, $parts, $rawText);
    }

    /**
     * Attach extracted diagram thumbnails labeled with their exact global index so Gemini can match
     * each diagram (`image_index`) directly to the exact question it appears alongside.
     */
    protected static function appendLabeledDiagramCandidates(array $parts, array $extractedImages, ?int $minPage = null, ?int $maxPage = null): array
    {
        if (empty($extractedImages)) {
            return $parts;
        }

        $candidates = [];
        $totalBytes = 0;
        foreach ($extractedImages as $origIdx => $img) {
            $p = (int) ($img['page'] ?? 1);
            if ($minPage !== null && $p < $minPage) continue;
            if ($maxPage !== null && $p > $maxPage) continue;

            $imgPath = $img['path'] ?? null;
            if (!is_string($imgPath) || !file_exists($imgPath) || !is_readable($imgPath)) {
                continue;
            }
            $size = @filesize($imgPath);
            if ($size === false || $size <= 500 || $size > 1500000 || ($totalBytes + $size) > 5 * 1024 * 1024) {
                continue;
            }
            $rawBytes = @file_get_contents($imgPath);
            if (!is_string($rawBytes) || $rawBytes === '') {
                continue;
            }
            $ext = strtolower(pathinfo($imgPath, PATHINFO_EXTENSION));
            $mime = match ($ext) {
                'jpg', 'jpeg' => 'image/jpeg',
                'webp' => 'image/webp',
                'gif' => 'image/gif',
                default => 'image/png',
            };
            $candidates[] = [
                'idx' => $origIdx,
                'page' => $p,
                'mime' => $mime,
                'b64' => base64_encode($rawBytes),
            ];
            $totalBytes += $size;
            if (count($candidates) >= 16) {
                break;
            }
        }

        if (empty($candidates)) {
            return $parts;
        }

        $parts[] = [
            'text' => "DAFTAR KANDIDAT GAMBAR TERLAMPIR (cocokkan ke `image_index` tiap soal):\n"
                . "Cocokkan gambar visual di halaman PDF ke kandidat di bawah ini dan isi `image_index` dengan angka ID-nya. "
                . "Abaikan logo header atau watermark (mis. logo bimbel), dan isi `image_index`: null untuk soal tanpa gambar:",
        ];
        foreach ($candidates as $cand) {
            $parts[] = ['text' => "[Kandidat Gambar image_index={$cand['idx']} | Halaman {$cand['page']}]"];
            $parts[] = [
                'inline_data' => [
                    'mime_type' => $cand['mime'],
                    'data' => $cand['b64'],
                ],
            ];
        }

        return $parts;
    }

    protected static function getPdfPageCount(string $pdfPath): int
    {
        $pdfinfo = trim((string) @shell_exec('command -v pdfinfo 2>/dev/null'));
        if ($pdfinfo === '') {
            return 0;
        }
        $out = (string) @shell_exec(escapeshellcmd($pdfinfo) . ' ' . escapeshellarg($pdfPath) . ' 2>/dev/null');
        if (preg_match('/Pages:\s*(\d+)/i', $out, $m)) {
            return (int) $m[1];
        }
        return 0;
    }

    protected static function canSplitPdfPages(): bool
    {
        $sep = trim((string) @shell_exec('command -v pdfseparate 2>/dev/null'));
        $uni = trim((string) @shell_exec('command -v pdfunite 2>/dev/null'));
        return $sep !== '' && $uni !== '';
    }

    /**
     * Split a large PDF into overlapping 4-page sub-PDFs and run extraction in parallel batches.
     */
    protected static function extractLargePdfInPageChunks(string $apiKey, string $pdfPath, int $totalPages, string $rawText, string $packageTitle, array $extractedImages = []): ?array
    {
        $tmpDir = sys_get_temp_dir() . '/pdf_chunks_' . uniqid();
        if (!@mkdir($tmpDir, 0777, true)) {
            return null;
        }

        try {
            @shell_exec('pdfseparate ' . escapeshellarg($pdfPath) . ' ' . escapeshellarg($tmpDir . '/p_%04d.pdf') . ' 2>/dev/null');
            $singlePages = glob($tmpDir . '/p_*.pdf') ?: [];
            sort($singlePages);
            if (count($singlePages) < 2) {
                return null;
            }

            // Detect trailing PEMBAHASAN / KUNCI JAWABAN section (e.g. Pages 8-12 of a 12-page tryout PDF)
            // so we NEVER waste vision chunks extracting answer keys as duplicate phantom questions,
            // AND we auto-attach the official keys & explanations cleanly onto the extracted questions!
            $pageTexts = self::extractTextPerPdfPage($singlePages);
            $answerKeyStart = self::detectTrailingAnswerKeyStartPage($pageTexts);
            $trailingKeys = [];
            $questionPages = $singlePages;
            $effectiveRawText = $rawText;
            $recoveryPdfPath = $pdfPath;

            if ($answerKeyStart !== null && $answerKeyStart >= 2 && $answerKeyStart <= count($singlePages)) {
                $questionPages = array_slice($singlePages, 0, $answerKeyStart - 1);
                $qTextsSlice = array_slice($pageTexts, 0, $answerKeyStart - 1);
                if (trim(implode("\n", $qTextsSlice)) !== '') {
                    $effectiveRawText = implode("\n\n", $qTextsSlice);
                }

                $pembahasanSlice = array_slice($pageTexts, $answerKeyStart - 1);
                $trailingKeys = self::parseTrailingAnswerKeysFromText(implode("\n", $pembahasanSlice));

                // Build a compact question-only PDF for recovery so it never wastes context on Pembahasan pages
                $qOnlyPath = $tmpDir . '/questions_only.pdf';
                if (count($questionPages) === 1) {
                    $recoveryPdfPath = $questionPages[0];
                } else {
                    @shell_exec('pdfunite ' . implode(' ', array_map('escapeshellarg', $questionPages)) . ' ' . escapeshellarg($qOnlyPath) . ' 2>/dev/null');
                    if (file_exists($qOnlyPath) && filesize($qOnlyPath) > 0) {
                        $recoveryPdfPath = $qOnlyPath;
                    }
                }
            }

            // Use compact 2-page windows so each PDF chunk has only ~5-10 questions (zero output truncation):
            // - <= 2 pages: 1-page slices
            // - 3-4 pages: 2-page overlapping windows (stride 1)
            // - >= 5 pages: 2-page windows (stride 2, shifted on final page if odd count) + full text/recovery failsafe
            $qPageCount = count($questionPages);
            $windowSize = $qPageCount <= 2 ? 1 : 2;
            $stride = $qPageCount <= 2 ? 1 : ($qPageCount <= 4 ? 1 : 2);
            $batchPayloads = [];
            $hasExternalPembahasan = count($trailingKeys) >= 3;

            for ($start = 0, $chunkIdx = 0; $start < $qPageCount; $start += $stride, $chunkIdx++) {
                // On trailing odd page when windowSize == 2, shift back by 1 so the last chunk also has full context of previous page
                $sliceStart = ($windowSize === 2 && ($start + $windowSize) > $qPageCount && $start > 0)
                    ? max(0, $qPageCount - $windowSize)
                    : $start;
                $slice = array_slice($questionPages, $sliceStart, $windowSize);
                if (empty($slice)) {
                    break;
                }
                $chunkPdfPath = $tmpDir . '/chunk_' . $chunkIdx . '.pdf';
                if (count($slice) === 1) {
                    $chunkFileToCheck = $slice[0];
                    $chunkData = @file_get_contents($slice[0]);
                } else {
                    $cmd = 'pdfunite ' . implode(' ', array_map('escapeshellarg', $slice)) . ' ' . escapeshellarg($chunkPdfPath) . ' 2>/dev/null';
                    @shell_exec($cmd);
                    $chunkFileToCheck = $chunkPdfPath;
                    $chunkData = file_exists($chunkPdfPath) ? @file_get_contents($chunkPdfPath) : false;
                }

                if (!is_string($chunkData) || $chunkData === '' || strlen($chunkData) > 18 * 1024 * 1024) {
                    continue;
                }

                // Skip completely blank / empty separator PDF chunks before calling AI
                if (self::isBlankPdfChunk($chunkFileToCheck)) {
                    continue;
                }

                $firstPage = $sliceStart + 1;
                $lastPage = min($qPageCount, $sliceStart + count($slice));
                $pembahasanNote = $hasExternalPembahasan
                    ? ' (CATATAN HEMAT TOKEN: Kunci jawaban dan pembahasan lengkap sudah tersedia di halaman akhir PDF; untuk field `explanation` cukup isi ringkas "" atau "Sesuai kunci PDF.", FOKUS 100% mengekstrak SEMUA nomor soal dan opsi/tabelnya secara utuh!)'
                    : '';
                $chunkPageText = '';
                if (!empty($pageTexts)) {
                    $sliceTexts = array_slice($pageTexts, $firstPage - 1, $lastPage - $firstPage + 1);
                    $joinedSlice = trim(implode("\n\n", $sliceTexts));
                    if ($joinedSlice !== '') {
                        $chunkPageText = mb_substr(PdfQuestionExtractor::normalizeMathUnicode($joinedSlice), 0, 14000);
                    }
                }
                $chunkParts = [
                    ['text' => self::buildExtractionPrompt("PDF Halaman {$firstPage}-{$lastPage} dari {$qPageCount}", $packageTitle) . "\n(Bagian halaman {$firstPage}–{$lastPage}: gunakan nomor halaman asli `page` mulai {$firstPage} dan WAJIB ekstrak SEMUA soal bernomor yang terlihat pada halaman-halaman ini secara berurutan tanpa ada yang terlewat.{$pembahasanNote})"],
                    [
                        'inline_data' => [
                            'mime_type' => 'application/pdf',
                            'data' => base64_encode($chunkData),
                        ],
                    ],
                ];
                if ($chunkPageText !== '') {
                    $chunkParts[] = ['text' => "Teks terbaca (pdftotext) Halaman {$firstPage}-{$lastPage} untuk referensi ejaan & kelengkapan nomor:\n" . $chunkPageText];
                }
                $chunkParts = self::appendLabeledDiagramCandidates($chunkParts, $extractedImages, $firstPage, $lastPage);
                $batchPayloads[] = $chunkParts;

                if ($lastPage >= $qPageCount) {
                    break;
                }
            }

            if (empty($batchPayloads)) {
                return null;
            }

            $res = self::executeBatchedPayloads($apiKey, $batchPayloads, $effectiveRawText, $recoveryPdfPath, $extractedImages);
            if (!empty($res['success']) && !empty($res['questions']) && !empty($trailingKeys)) {
                $res['questions'] = self::applyTrailingKeysToExtractedQuestions($res['questions'], $trailingKeys);
            }
            return $res;
        } finally {
            foreach (glob($tmpDir . '/*.pdf') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($tmpDir);
        }
    }

    /**
     * Extract UTF-8 text from each single-page PDF using pdftotext.
     */
    protected static function extractTextPerPdfPage(array $singlePagePaths): array
    {
        $pdftotext = trim((string) @shell_exec('command -v pdftotext 2>/dev/null'));
        if ($pdftotext === '') {
            return [];
        }
        $texts = [];
        foreach ($singlePagePaths as $pPath) {
            $texts[] = (string) @shell_exec(escapeshellcmd($pdftotext) . ' -enc UTF-8 ' . escapeshellarg($pPath) . ' - 2>/dev/null');
        }
        return $texts;
    }

    /**
     * Detect the 1-based start page (>= 2) of a trailing PEMBAHASAN / KUNCI JAWABAN section in a multi-page PDF.
     */
    public static function detectTrailingAnswerKeyStartPage(array $pageTexts): ?int
    {
        $total = count($pageTexts);
        if ($total < 2) {
            return null;
        }

        for ($idx = 1; $idx < $total; $idx++) {
            $raw = trim((string) $pageTexts[$idx]);
            if ($raw === '') {
                continue;
            }
            $lines = array_values(array_filter(array_map('trim', preg_split('/\r?\n/', $raw) ?: []), function ($l) {
                if ($l === '') return false;
                if (preg_match('/^(?:BIMBINGAN\s+BELAJAR\b|Sraten\b|WhatsApp\s*:|Instagram|Tiktok|Halaman\s*\d+\s*$|-\s*\d+\s*-\s*$)/i', $l)) {
                    return false;
                }
                return true;
            }));

            if (empty($lines)) {
                continue;
            }

            $firstLine = $lines[0];
            $hasStandaloneHeader = (bool) preg_match('/^(?:PEMBAHASAN(?:\s+SOAL|\s+DAN\s+KUNCI)?|KUNCI\s+JAWABAN(?:\s+DAN\s+PEMBAHASAN)?|KUNCI\s*&\s*PEMBAHASAN|JAWABAN\s+DAN\s+PEMBAHASAN|ANSWER\s+KEY)\s*:?$/i', $firstLine);

            // Count entries that directly begin with "N. Kunci jawaban :" without standard A-D option blocks
            $keyEntryHits = preg_match_all('/(?:^|\n)\s*\d{1,3}[\.\)]\s*(?:Kunci(?:\s*jawaban)?|Jawaban)\s*[:=]/im', $raw);
            $hasStandardQuestionOpts = preg_match_all('/(?:^|\n)\s*[A-D][\.\)]\s+\S/m', $raw) >= 3 && $keyEntryHits === 0;

            if (($hasStandaloneHeader || $keyEntryHits >= 2) && !$hasStandardQuestionOpts) {
                return $idx + 1;
            }
        }

        return null;
    }

    /**
     * Parse official answer keys and discussions from a trailing PEMBAHASAN section keyed by question number.
     */
    public static function parseTrailingAnswerKeysFromText(string $pembahasanText): array
    {
        $lines = preg_split('/\r?\n/', PdfQuestionExtractor::normalizeMathUnicode($pembahasanText)) ?: [];
        $parsed = [];
        $currentNum = null;

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                continue;
            }
            if (preg_match('/^(?:BIMBINGAN BELAJAR|Sraten,|WhatsApp\s*:|PEMBAHASAN\s*:?$|KUNCI\s+JAWABAN\s*:?$)/i', $trimmed)) {
                continue;
            }

            if (preg_match('/^(\d{1,3})[\.\)]\s*(?:Kunci(?:\s*jawaban)?|Jawaban)\s*[:=]\s*(.+)$/i', $trimmed, $m)) {
                $currentNum = (int) $m[1];
                $parsed[$currentNum] = [
                    'raw_key' => trim($m[2]),
                    'explanation_lines' => [],
                ];
                continue;
            }

            if ($currentNum !== null) {
                $parsed[$currentNum]['explanation_lines'][] = $trimmed;
            }
        }

        foreach ($parsed as $num => $entry) {
            $parsed[$num]['explanation'] = trim(implode("\n", $entry['explanation_lines']));
            unset($parsed[$num]['explanation_lines']);
        }

        return $parsed;
    }

    /**
     * Merge official trailing PEMBAHASAN answer keys and explanations onto extracted questions.
     */
    public static function applyTrailingKeysToExtractedQuestions(array $questions, array $trailingKeys): array
    {
        foreach ($questions as &$q) {
            $num = (int) ($q['number'] ?? 0);
            if ($num <= 0 || !isset($trailingKeys[$num])) {
                continue;
            }

            $entry = $trailingKeys[$num];
            $rawKey = trim((string) ($entry['raw_key'] ?? ''));
            $qType = $q['type'] ?? 'pg';

            if ($rawKey !== '') {
                if ($qType === 'matrix_tf') {
                    $stmts = (array) ($q['statements'] ?? ($q['options'] ?? []));
                    $letterMap = [];
                    if (preg_match_all('/\(([A-Za-z])\)\s*(Benar|Salah|Ya|Tidak|Sesuai|Tidak\s+Sesuai|B|S)/i', $rawKey, $lmAll, PREG_SET_ORDER)) {
                        foreach ($lmAll as $lMatch) {
                            $letterMap[strtoupper($lMatch[1])] = $lMatch[2];
                        }
                    }
                    $parts = preg_split('/\s*[,;]\s*/', $rawKey) ?: [];
                    $newMatrix = [];
                    foreach ($stmts as $sIdx => $st) {
                        $colLet = chr(65 + $sIdx);
                        $val = $letterMap[$colLet] ?? ($parts[$sIdx] ?? ($q['correct_answer'][(string) $sIdx] ?? 'Benar'));
                        $newMatrix[(string) $sIdx] = self::normalizeBinaryTfValue($val, 'Benar');
                    }
                    if (!empty($newMatrix)) {
                        $q['correct_answer'] = $newMatrix;
                    }
                } elseif ($qType === 'mcma') {
                    $validKeys = array_keys((array) ($q['options'] ?? ['A' => '', 'B' => '', 'C' => '', 'D' => '', 'E' => '']));
                    $letters = self::extractMcmaLetters($rawKey, $validKeys);
                    if (!empty($letters)) {
                        $q['correct_answer'] = $letters;
                    }
                } elseif ($qType === 'tf') {
                    $q['correct_answer'] = self::normalizeBinaryTfValue($rawKey, 'Benar');
                } else {
                    $mcmaTest = self::extractMcmaLetters($rawKey, array_keys((array) ($q['options'] ?? [])));
                    if (count($mcmaTest) >= 2 && (str_contains(strtolower($rawKey), 'dan') || str_contains($rawKey, ','))) {
                        $q['type'] = 'mcma';
                        $q['correct_answer'] = $mcmaTest;
                    } elseif (preg_match('/^([A-Ea-e])\b/', $rawKey, $km)) {
                        $q['correct_answer'] = strtoupper($km[1]);
                    }
                }
            }

            $officialExp = trim((string) ($entry['explanation'] ?? ''));
            if (mb_strlen($officialExp) >= 10) {
                $q['explanation'] = $officialExp;
                $q = PdfQuestionExtractor::aiRefineQuestion($q);
            }
        }
        unset($q);

        return $questions;
    }

    protected static function isBlankPdfChunk(string $chunkPdfPath): bool
    {
        if (!file_exists($chunkPdfPath)) {
            return false;
        }
        $pdftotext = trim((string) @shell_exec('command -v pdftotext 2>/dev/null'));
        $pdfimages = trim((string) @shell_exec('command -v pdfimages 2>/dev/null'));
        if ($pdftotext === '' || $pdfimages === '') {
            return false;
        }
        $txt = trim((string) @shell_exec(escapeshellcmd($pdftotext) . ' ' . escapeshellarg($chunkPdfPath) . ' - 2>/dev/null'));
        if (mb_strlen($txt) >= 20) {
            return false;
        }
        $imgList = trim((string) @shell_exec(escapeshellcmd($pdfimages) . ' -list ' . escapeshellarg($chunkPdfPath) . ' 2>/dev/null'));
        $lines = array_filter(explode("\n", $imgList), fn($l) => preg_match('/^\s*\d+\s+\d+\s+\w+/i', $l));
        return empty($lines);
    }

    protected static function chunkImageParts(array $imageInfos, int $maxCount, int $maxBytes): array
    {
        $chunks = [];
        $cur = [];
        $curBytes = 0;
        foreach ($imageInfos as $info) {
            if (!empty($cur) && (count($cur) >= $maxCount || ($curBytes + $info['size']) > $maxBytes)) {
                $chunks[] = $cur;
                $cur = [];
                $curBytes = 0;
            }
            $cur[] = $info['part'];
            $curBytes += $info['size'];
        }
        if (!empty($cur)) {
            $chunks[] = $cur;
        }
        return $chunks;
    }

    /**
     * Split long raw text into overlapping batches cleanly at question-number boundaries.
     */
    protected static function splitLargeDocumentText(string $rawText, int $maxChars = 10000, int $maxQuestionsPerChunk = 10): array
    {
        $trimmed = trim($rawText);
        if ($trimmed === '') {
            return [];
        }

        preg_match_all('/(?:^|\n)\s*(?:Soal\s*(?:No\.?\s*)?|No\.?\s*)?\d{1,3}[\.\)](?=\s*[^\d\s,\.]|$)/mu', $trimmed, $qMatches, PREG_OFFSET_CAPTURE);
        $offsets = array_map(fn($m) => $m[1], $qMatches[0] ?? []);

        if (mb_strlen($trimmed) <= $maxChars && count($offsets) <= ($maxQuestionsPerChunk + 2)) {
            return [$trimmed];
        }

        if (count($offsets) >= 8) {
            $chunks = [];
            $total = count($offsets);
            $step = max(5, $maxQuestionsPerChunk - 1); // 1-question overlap
            for ($i = 0; $i < $total; $i += $step) {
                $startByte = ($i === 0) ? 0 : $offsets[$i];
                $endIdx = $i + $maxQuestionsPerChunk;
                $slice = ($endIdx < $total)
                    ? substr($trimmed, $startByte, $offsets[$endIdx] - $startByte)
                    : substr($trimmed, $startByte);
                if (trim($slice) !== '') {
                    $chunks[] = trim($slice);
                }
                if ($endIdx >= $total) {
                    break;
                }
            }
            if (!empty($chunks)) {
                return $chunks;
            }
        }

        // Line-based character chunking fallback
        $lines = preg_split('/\r?\n/', $trimmed);
        $chunks = [];
        $buf = '';
        foreach ($lines as $line) {
            if ($buf !== '' && (mb_strlen($buf) + mb_strlen($line) + 1) > $maxChars) {
                $chunks[] = trim($buf);
                $buf = '';
            }
            $buf .= $line . "\n";
        }
        if (trim($buf) !== '') {
            $chunks[] = trim($buf);
        }
        return $chunks ?: [$trimmed];
    }

    /**
     * Execute multiple extraction payloads in parallel pools, retry any failed chunks, deduplicate, and recover missing numbers.
     */
    protected static function executeBatchedPayloads(string $apiKey, array $batchPayloads, string $rawText = '', ?string $fullPdfPath = null, array $extractedImages = []): array
    {
        $allRaw = [];
        $lastError = null;
        $reportedLastNum = 0;
        $failedPayloads = [];

        // Run up to 2 concurrent requests per wave so we don't trip free-tier RPM/burst rate limits
        $waves = array_chunk($batchPayloads, 2);
        foreach ($waves as $wIdx => $wave) {
            if ($wIdx > 0 && !app()->runningUnitTests()) {
                sleep(1);
            }
            $responses = self::callGeminiBatch($apiKey, $wave, 95);
            foreach ($responses as $rIdx => $res) {
                if (!empty($res['success'])) {
                    $decoded = self::decodeJsonPayload($res['text']);
                    $reportedLastNum = max($reportedLastNum, (int) ($decoded['last_question_number'] ?? 0));
                    if (!empty($decoded['question_numbers_found']) && is_array($decoded['question_numbers_found'])) {
                        $reportedLastNum = max($reportedLastNum, (int) max(array_map('intval', $decoded['question_numbers_found'])));
                    }
                    $hasValidQuestionsKey = is_array($decoded) && array_key_exists('questions', $decoded) && is_array($decoded['questions']);
                    $rawQuestions = $decoded['questions'] ?? (is_array($decoded) && isset($decoded[0]) ? $decoded : []);
                    if (is_array($rawQuestions) && !empty($rawQuestions)) {
                        foreach ($rawQuestions as $rq) {
                            $allRaw[] = $rq;
                        }
                    } elseif (!$hasValidQuestionsKey) {
                        // Retry only when JSON payload itself was malformed/truncated, NOT when chunk validly reported 0 questions
                        $failedPayloads[] = $wave[$rIdx];
                    }
                } else {
                    $lastError = $res['error'] ?? $lastError;
                    $failedPayloads[] = $wave[$rIdx];
                }
            }
        }

        // Retry any failed/malformed chunk sequentially (up to 2 attempts with backoff for 429)
        foreach ($failedPayloads as $fParts) {
            for ($rTry = 0; $rTry < 2; $rTry++) {
                if (!app()->runningUnitTests()) {
                    sleep($rTry === 0 ? 1 : 3);
                } else {
                    usleep(100000);
                }
                $retryRes = self::callGemini($apiKey, $fParts, 95);
                if (!empty($retryRes['success'])) {
                    $decoded = self::decodeJsonPayload($retryRes['text']);
                    $reportedLastNum = max($reportedLastNum, (int) ($decoded['last_question_number'] ?? 0));
                    if (!empty($decoded['question_numbers_found']) && is_array($decoded['question_numbers_found'])) {
                        $reportedLastNum = max($reportedLastNum, (int) max(array_map('intval', $decoded['question_numbers_found'])));
                    }
                    $rawQuestions = $decoded['questions'] ?? (is_array($decoded) && isset($decoded[0]) ? $decoded : []);
                    if (is_array($rawQuestions) && !empty($rawQuestions)) {
                        foreach ($rawQuestions as $rq) {
                            $allRaw[] = $rq;
                        }
                        break;
                    }
                }
            }
        }

        $normalized = self::normalizeAiQuestions($allRaw);
        if (empty($normalized)) {
            return [
                'success' => false,
                'error' => $lastError ?: 'AI tidak menemukan soal yang valid pada dokumen.',
                'questions' => [],
            ];
        }

        // Up to 2 targeted recovery rounds if any question numbers are missing across all batches
        $fullDocParts = null;
        for ($recRound = 0; $recRound < 2; $recRound++) {
            $missingNums = self::detectMissingQuestionNumbers($normalized, $rawText, $reportedLastNum);
            if (empty($missingNums)) {
                break;
            }
            if ($fullDocParts === null) {
                if ($fullPdfPath && file_exists($fullPdfPath) && filesize($fullPdfPath) <= 18 * 1024 * 1024) {
                    $fullDocParts = [
                        ['text' => "Anda mengekstrak soal ujian yang terlewat dari PDF sumber."],
                        ['inline_data' => ['mime_type' => 'application/pdf', 'data' => base64_encode((string) file_get_contents($fullPdfPath))]],
                    ];
                    if (trim($rawText) !== '') {
                        $fullDocParts[] = ['text' => "Teks PDF:\n" . mb_substr($rawText, 0, 45000)];
                    }
                } elseif (trim($rawText) !== '') {
                    $fullDocParts = [
                        ['text' => "Anda mengekstrak soal ujian yang terlewat dari dokumen teks."],
                        ['text' => "Konten teks lengkap:\n\n" . mb_substr($rawText, 0, 120000)],
                    ];
                }
            }

            $prevCount = count($normalized);
            $recoveryBase = $fullDocParts ?: end($batchPayloads);
            $recoveryPayloads = [];
            foreach (array_slice(array_chunk($missingNums, 10), 0, 5) as $missGroup) {
                $missStr = implode(', ', $missGroup);
                $recParts = $recoveryBase;
                $recParts[] = [
                    'text' => "TUGAS RECOVERY KHUSUS: Dari dokumen di atas, HANYA ekstrak soal nomor [{$missStr}] (abaikan nomor lain yang sudah terekstrak). "
                        . "Perhatikan soal yang terpotong antar halaman (mis. soal di akhir halaman dengan pilihan kotak centang ☐ atau tabel Benar/Salah di halaman berikutnya). "
                        . "Kembalikan HANYA JSON valid: {\"questions\":[{\"number\":...,\"page\":1,\"type\":\"pg|mcma|tf|matrix_tf\",\"text\":\"...\",\"options\":{\"A\":\"...\"},\"statements\":[],\"correct_answer\":\"...\",\"explanation\":\"...\"}]}. Jika suatu nomor benar-benar tidak ada di naskah, jangan mengarang.",
                ];
                $recoveryPayloads[] = $recParts;
            }
            foreach (array_chunk($recoveryPayloads, 2) as $recWave) {
                foreach (self::callGeminiBatch($apiKey, $recWave, 85) as $recRes) {
                    if (!empty($recRes['success'])) {
                        $recDecoded = self::decodeJsonPayload($recRes['text']);
                        $recRaw = $recDecoded['questions'] ?? (is_array($recDecoded) && isset($recDecoded[0]) ? $recDecoded : []);
                        if (is_array($recRaw) && !empty($recRaw)) {
                            $normalized = self::normalizeAiQuestions(array_merge($normalized, $recRaw));
                        }
                    }
                }
            }
            if (count($normalized) <= $prevCount) {
                break;
            }
        }

        // Last-resort deterministic local text failsafe: if AI still missed numbered questions that exist in rawText,
        // recover those exact missing numbers directly from pdftotext via PdfQuestionExtractor so 30/30 is never short.
        $stillMissing = self::detectMissingQuestionNumbers($normalized, $rawText, $reportedLastNum);
        if (!empty($stillMissing) && trim($rawText) !== '') {
            $localFallback = PdfQuestionExtractor::parseQuestionsStream($rawText, 'ai_recovery');
            if (!empty($localFallback)) {
                $missingLookup = array_flip($stillMissing);
                $localAdded = [];
                foreach ($localFallback as $lf) {
                    $lNum = (int) ($lf['number'] ?? 0);
                    if ($lNum > 0 && isset($missingLookup[$lNum])) {
                        $lf['used_ai'] = true;
                        $localAdded[] = $lf;
                    }
                }
                if (!empty($localAdded)) {
                    $normalized = self::normalizeAiQuestions(array_merge($normalized, $localAdded));
                }
            }
        }

        return [
            'success' => !empty($normalized),
            'error' => empty($normalized) ? 'AI tidak menemukan soal yang valid.' : null,
            'questions' => $normalized,
        ];
    }

    /**
     * Execute primary extraction call and automatically run batched targeted recovery passes
     * if any numbered questions (e.g. gaps or trailing pages) were skipped or truncated.
     */
    protected static function executeExtractionWithRecovery(string $apiKey, array $parts, string $rawText = ''): array
    {
        $response = self::callGemini($apiKey, $parts, 95);
        if (!$response['success']) {
            return [
                'success' => false,
                'error' => $response['error'],
                'questions' => [],
            ];
        }

        $decoded = self::decodeJsonPayload($response['text']);
        $reportedLastNum = (int) ($decoded['last_question_number'] ?? 0);
        if (!empty($decoded['question_numbers_found']) && is_array($decoded['question_numbers_found'])) {
            $reportedLastNum = max($reportedLastNum, (int) max(array_map('intval', $decoded['question_numbers_found'])));
        }
        $rawQuestions = $decoded['questions'] ?? (is_array($decoded) && isset($decoded[0]) ? $decoded : []);
        $normalized = is_array($rawQuestions) ? self::normalizeAiQuestions($rawQuestions) : [];

        // Up to 2 targeted recovery rounds when numbers are still missing (handles 30+ questions in single-call PDFs)
        for ($recRound = 0; $recRound < 2 && !empty($normalized); $recRound++) {
            $missingNums = self::detectMissingQuestionNumbers($normalized, $rawText, $reportedLastNum);
            if (empty($missingNums)) {
                break;
            }
            $prevCount = count($normalized);
            $recoveryPayloads = [];
            foreach (array_slice(array_chunk($missingNums, 10), 0, 5) as $missGroup) {
                $missingStr = implode(', ', $missGroup);
                $recoveryParts = $parts;
                $recoveryParts[] = [
                    'text' => "PEMERIKSAAN KELENGKAPAN: Ekstraksi sebelumnya belum menyertakan nomor soal berikut: {$missingStr}. "
                        . "Periksa ulang SELURUH halaman dokumen (kolom kiri, kolom kanan, tabel Benar/Salah majemuk, pilihan kotak centang, dan halaman terakhir), "
                        . "lalu ekstrak HANYA soal nomor [{$missingStr}] yang BENAR-BENAR ADA pada naskah dalam JSON `{\"questions\":[...]}`. Jangan mengarang soal jika nomor tersebut tidak ada.",
                ];
                $recoveryPayloads[] = $recoveryParts;
            }

            foreach (array_chunk($recoveryPayloads, 2) as $recWave) {
                foreach (self::callGeminiBatch($apiKey, $recWave, 85) as $recRes) {
                    if (!empty($recRes['success'])) {
                        $recDecoded = self::decodeJsonPayload($recRes['text']);
                        $recRaw = $recDecoded['questions'] ?? (is_array($recDecoded) && isset($recDecoded[0]) ? $recDecoded : []);
                        if (is_array($recRaw) && !empty($recRaw)) {
                            $normalized = self::normalizeAiQuestions(array_merge($normalized, $recRaw));
                        }
                    }
                }
            }
            if (count($normalized) <= $prevCount) {
                break;
            }
        }

        return [
            'success' => !empty($normalized),
            'error' => empty($normalized) ? 'AI tidak menemukan soal yang valid.' : null,
            'questions' => $normalized,
        ];
    }

    /**
     * Identify missing sequential question numbers (1..N) by comparing extracted numbers against raw text, AI last_question_number, & gaps.
     */
    protected static function detectMissingQuestionNumbers(array $questions, string $rawText, int $reportedLastNum = 0): array
    {
        $extractedNums = [];
        $maxExtracted = 0;
        foreach ($questions as $q) {
            $n = (int) ($q['number'] ?? 0);
            if ($n > 0) {
                $extractedNums[$n] = true;
                if ($n > $maxExtracted) {
                    $maxExtracted = $n;
                }
            }
        }

        // Detect sequential question numbers present in rawText (if text layer exists)
        $textMax = 0;
        if (trim($rawText) !== '' && preg_match_all('/(?:^|\n|\s{2,})(?:Soal\s*(?:No\.?\s*)?|No\.?\s*)?(\d{1,3})[\.\)](?=\s*[^\d\s,\.]|$)/mu', $rawText, $m)) {
            $candidates = array_values(array_unique(array_map('intval', $m[1])));
            sort($candidates);
            // Count contiguous sequence from 1 (allowing gaps up to 10 when many questions exist) to ignore years like 2024
            $seqMax = 0;
            $jumpAllowance = count($candidates) >= 8 ? 10 : 5;
            foreach ($candidates as $c) {
                if ($c >= 1 && $c <= 150 && $c <= max(5, $seqMax + $jumpAllowance)) {
                    $seqMax = max($seqMax, $c);
                }
            }
            $textMax = $seqMax;
        }

        $safeReported = ($reportedLastNum >= 2 && $reportedLastNum <= 150) ? $reportedLastNum : 0;
        if (count($extractedNums) <= 1 && $textMax === 0 && $safeReported === 0) {
            return [];
        }
        $targetMax = max($maxExtracted, $textMax, $safeReported);
        if ($targetMax < 2 || $targetMax > 150) {
            return [];
        }

        $missing = [];
        for ($i = 1; $i <= $targetMax; $i++) {
            if (!isset($extractedNums[$i])) {
                $missing[] = $i;
            }
        }

        return $missing;
    }

    /**
     * Check whether a parsed question genuinely needs an AI refinement call
     * (e.g. missing/generic explanation or uncleaned math/OCR artifacts).
     */
    public static function questionNeedsAiRefinement(array $q): bool
    {
        $exp = trim((string) ($q['explanation'] ?? ''));
        $lowExp = mb_strtolower($exp);
        if ($exp === ''
            || mb_strlen($exp) < 25
            || str_contains($lowExp, 'pembahasan belum tersedia')
            || str_contains($lowExp, 'pembahasan hasil ekstraksi')
            || str_contains($lowExp, 'pembahasan dari ekstraksi')
            || str_contains($lowExp, 'tidak ada pembahasan')
            || str_contains($lowExp, 'penjelasan belum')
        ) {
            return true;
        }

        $fields = [(string) ($q['text'] ?? ''), $exp];
        foreach ((array) ($q['options'] ?? []) as $opt) {
            $fields[] = (string) $opt;
        }
        foreach ((array) ($q['statements'] ?? []) as $st) {
            $fields[] = (string) $st;
        }

        foreach ($fields as $f) {
            if ($f === '') {
                continue;
            }
            // Broken replacement glyphs or PUA equation characters
            if (preg_match('/[\x{FFFD}\x{E000}-\x{F8FF}]/u', $f)) {
                return true;
            }
            // Control-char corrupted LaTeX tokens (\times -> imes, \text -> ext)
            if (preg_match('/(?<![a-zA-Z])(?:imes|ext\{|rac\{|qrt\{)/', $f)) {
                return true;
            }
            // Odd number of standalone KaTeX $ delimiters
            $plainDollarCount = substr_count(str_replace('$$', '', $f), '$');
            if ($plainDollarCount % 2 !== 0) {
                return true;
            }
            // Raw LaTeX commands without $...$ math wrapping
            $withoutMath = preg_replace('/\$\$[\s\S]*?\$\$|\$[^$\n]+\$/', '', $f) ?? $f;
            if (preg_match('/\\\\(?:frac|sqrt|times|div|le|ge|mid|in|cup|cap|begin|end)\b/', $withoutMath)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Refine already extracted questions using Gemini AI (with seamless local fallback).
     * When $onlyWhenNeeded is true, clean questions with complete explanations are skipped without calling AI.
     */
    public static function refineQuestionsWithAi(array $questions, bool $onlyWhenNeeded = false): array
    {
        // Always apply local math cleanup & arrow formatting first
        $locallyRefined = array_map(fn($q) => PdfQuestionExtractor::aiRefineQuestion($q), $questions);

        $apiKey = self::getApiKey();
        if (!$apiKey || empty($locallyRefined)) {
            return [
                'questions' => $locallyRefined,
                'used_ai' => false,
            ];
        }

        $payloadItems = [];
        foreach ($locallyRefined as $idx => $q) {
            if ($onlyWhenNeeded && !self::questionNeedsAiRefinement($q)) {
                continue;
            }
            $itemPayload = [
                'index' => $idx,
                'type' => $q['type'] ?? 'pg',
                'text' => $q['text'] ?? '',
                'options' => $q['options'] ?? [],
                'correct_answer' => $q['correct_answer'] ?? 'A',
                'explanation' => $q['explanation'] ?? '',
            ];
            if (!empty($q['statements'])) {
                $itemPayload['statements'] = $q['statements'];
            }
            $payloadItems[] = $itemPayload;
        }

        if (empty($payloadItems)) {
            return [
                'questions' => $locallyRefined,
                'used_ai' => false,
                'skipped_unnecessary' => true,
            ];
        }

        // Batch into groups of 15 so even 30-50+ questions refine without JSON truncation
        $batchPayloads = [];
        foreach (array_chunk($payloadItems, 15) as $chunk) {
            $prompt = "Rapikan soal ujian berikut tanpa mengubah format tipe soal:\n"
                . "1. Bersihkan typo OCR/PDF dan format pecahan/akar dengan KaTeX (\$...\$) sambil menjaga simbol himpunan/perbandingan dalam Unicode bersih.\n"
                . "2. Pertahankan panah '→' bila sudah ada atau format langkah pembahasan dengan rapi.\n"
                . "3. Jika explanation masih generik ('Pembahasan hasil ekstraksi berkas PDF.' atau 'Pembahasan belum tersedia.'), tuliskan pembahasan singkat yang jelas dan benar sesuai kunci jawaban.\n"
                . "4. Untuk soal bertipe 'matrix_tf', rapikan tiap pernyataan pada field `statements` tanpa menghapus barisnya.\n"
                . "Kembalikan JSON valid: {\"questions\":[{\"index\":0,\"text\":\"...\",\"options\":{\"A\":\"...\"},\"statements\":[],\"explanation\":\"...\"}]}\n\n"
                . json_encode($chunk, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            $batchPayloads[] = [['text' => $prompt]];
        }

        $usedAnyAi = false;
        $lastWarning = null;

        foreach (array_chunk($batchPayloads, 3) as $wave) {
            foreach (self::callGeminiBatch($apiKey, $wave, 75) as $response) {
                if (empty($response['success'])) {
                    $lastWarning = $response['error'] ?? $lastWarning;
                    continue;
                }
                $decoded = self::decodeJsonPayload($response['text']);
                $aiList = $decoded['questions'] ?? [];
                if (!is_array($aiList) || empty($aiList)) {
                    continue;
                }
                $usedAnyAi = true;
                foreach ($aiList as $aiItem) {
                    $idx = $aiItem['index'] ?? null;
                    if ($idx !== null && isset($locallyRefined[$idx])) {
                        if (!empty($aiItem['text'])) {
                            $locallyRefined[$idx]['text'] = trim((string) $aiItem['text']);
                        }
                        if (($locallyRefined[$idx]['type'] ?? 'pg') === 'matrix_tf' && !empty($aiItem['statements']) && is_array($aiItem['statements'])) {
                            $cleanStmts = array_values(array_filter(array_map('trim', array_map('strval', $aiItem['statements'])), fn($s) => $s !== ''));
                            if (!empty($cleanStmts)) {
                                $locallyRefined[$idx]['statements'] = $cleanStmts;
                                $locallyRefined[$idx]['options'] = $cleanStmts;
                            }
                        } elseif (!empty($aiItem['options']) && is_array($aiItem['options']) && ($locallyRefined[$idx]['type'] ?? 'pg') !== 'tf') {
                            $locallyRefined[$idx]['options'] = array_merge($locallyRefined[$idx]['options'], $aiItem['options']);
                        }
                        if (!empty($aiItem['explanation'])) {
                            $locallyRefined[$idx]['explanation'] = trim((string) $aiItem['explanation']);
                        }
                        $locallyRefined[$idx] = PdfQuestionExtractor::aiRefineQuestion($locallyRefined[$idx]);
                    }
                }
            }
        }

        $res = [
            'questions' => $locallyRefined,
            'used_ai' => $usedAnyAi,
        ];
        if (!$usedAnyAi && $lastWarning) {
            $res['warning'] = $lastWarning;
        }
        return $res;
    }

    protected static function sanitizeUtf8(string $text): string
    {
        if ($text === '') {
            return '';
        }
        $clean = @mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        if (!is_string($clean)) {
            $clean = @iconv('UTF-8', 'UTF-8//IGNORE', $text) ?: '';
        }
        return preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $clean) ?? '';
    }

    protected static function sanitizeParts(array $parts): array
    {
        foreach ($parts as &$part) {
            if (isset($part['text']) && is_string($part['text'])) {
                $part['text'] = self::sanitizeUtf8($part['text']);
            }
        }
        unset($part);
        return $parts;
    }

    /**
     * Execute multiple Gemini prompts concurrently using Http::pool, with per-item model fallback on errors.
     */
    protected static function callGeminiBatch(string $apiKey, array $partsList, int $timeoutSeconds = 90): array
    {
        if (empty($partsList)) {
            return [];
        }
        foreach ($partsList as $k => $p) {
            $partsList[$k] = self::sanitizeParts($p);
        }
        if (count($partsList) === 1) {
            return [self::callGemini($apiKey, $partsList[0], $timeoutSeconds)];
        }

        $configured = trim((string) env('GEMINI_MODEL', ''));
        $primaryModel = $configured !== '' ? $configured : self::DEFAULT_MODEL;
        $url = 'https://generativelanguage.googleapis.com/v1beta/models/' . $primaryModel . ':generateContent';

        $poolResponses = Http::pool(function ($pool) use ($apiKey, $partsList, $url, $timeoutSeconds) {
            $reqs = [];
            foreach ($partsList as $k => $parts) {
                $reqs[] = $pool->as((string) $k)
                    ->timeout($timeoutSeconds)
                    ->withHeaders([
                        'Content-Type' => 'application/json',
                        'x-goog-api-key' => $apiKey,
                    ])
                    ->post($url, [
                        'contents' => [[
                            'role' => 'user',
                            'parts' => $parts,
                        ]],
                        'generationConfig' => [
                            'temperature' => 0.1,
                            'maxOutputTokens' => 32768,
                            'responseMimeType' => 'application/json',
                        ],
                    ]);
            }
            return $reqs;
        });

        $results = [];
        foreach ($partsList as $k => $parts) {
            $resp = $poolResponses[(string) $k] ?? ($poolResponses[$k] ?? null);
            if ($resp instanceof \Illuminate\Http\Client\Response && $resp->successful()) {
                $json = $resp->json();
                $textParts = [];
                foreach (($json['candidates'][0]['content']['parts'] ?? []) as $p) {
                    if (empty($p['thought']) && isset($p['text'])) {
                        $textParts[] = $p['text'];
                    }
                }
                $text = implode('', $textParts);
                if (trim($text) !== '') {
                    $results[] = ['success' => true, 'error' => null, 'text' => $text];
                    continue;
                }
            }

            // Fallback to full sequential callGemini (model fallback + retry) for any failed pool item
            $results[] = self::callGemini($apiKey, $parts, $timeoutSeconds);
        }

        return $results;
    }

    /**
     * Execute HTTP POST to Gemini REST API with automatic fallback across supported models and transient retry.
     */
    protected static function callGemini(string $apiKey, array $parts, int $timeoutSeconds = 60): array
    {
        $parts = self::sanitizeParts($parts);
        $configured = trim((string) env('GEMINI_MODEL', ''));
        $models = array_values(array_unique(array_filter(array_merge(
            [$configured, self::DEFAULT_MODEL],
            self::FALLBACK_MODELS
        ))));

        $lastError = 'Gemini AI gagal merespons.';

        foreach ($models as $idx => $model) {
            $url = 'https://generativelanguage.googleapis.com/v1beta/models/' . $model . ':generateContent';

            for ($attempt = 0; $attempt < 2; $attempt++) {
                try {
                    $response = Http::timeout($timeoutSeconds)
                        ->withHeaders([
                            'Content-Type' => 'application/json',
                            'x-goog-api-key' => $apiKey,
                        ])
                        ->post($url, [
                            'contents' => [
                                [
                                    'role' => 'user',
                                    'parts' => $parts,
                                ],
                            ],
                            'generationConfig' => [
                                'temperature' => 0.1,
                                'maxOutputTokens' => 32768,
                                'responseMimeType' => 'application/json',
                            ],
                        ]);

                    if (!$response->successful()) {
                        $status = $response->status();
                        $body = $response->json();
                        $errMsg = $body['error']['message'] ?? ('HTTP ' . $status);
                        $lastError = 'Gemini AI error: ' . $errMsg;
                        Log::warning("Gemini API ({$model}) request failed: " . $errMsg);

                        if (in_array($status, [429, 500, 502, 503, 504], true)) {
                            if ($attempt === 0) {
                                sleep(2);
                                continue;
                            }
                            if ($idx < count($models) - 1) {
                                break; // try next model
                            }
                        }

                        $isModelUnavailable = $status === 404
                            || preg_match('/no longer available|not found|not supported|deprecated/i', $errMsg);
                        if ($isModelUnavailable && $idx < count($models) - 1) {
                            break; // try next model
                        }

                        return ['success' => false, 'error' => $lastError, 'text' => ''];
                    }

                    $json = $response->json();
                    $textParts = [];
                    foreach (($json['candidates'][0]['content']['parts'] ?? []) as $p) {
                        if (empty($p['thought']) && isset($p['text'])) {
                            $textParts[] = $p['text'];
                        }
                    }
                    $text = implode('', $textParts);

                    if (trim($text) === '') {
                        return ['success' => false, 'error' => 'Respons AI kosong.', 'text' => ''];
                    }

                    return ['success' => true, 'error' => null, 'text' => $text];
                } catch (\Throwable $e) {
                    $lastError = 'Koneksi ke Gemini AI gagal: ' . $e->getMessage();
                    Log::warning("Gemini API ({$model}) exception: " . $e->getMessage());
                    if ($attempt === 0) {
                        sleep(1);
                        continue;
                    }
                    if ($idx < count($models) - 1) {
                        break;
                    }
                    return ['success' => false, 'error' => $lastError, 'text' => ''];
                }
            }
        }

        return ['success' => false, 'error' => $lastError, 'text' => ''];
    }

    /**
     * Extract JSON payload even if wrapped in markdown code fences.
     */
    protected static function decodeJsonPayload(string $rawText): array
    {
        $cleaned = trim($rawText);
        if (preg_match('/```(?:json)?\s*([\s\S]*?)```/i', $cleaned, $m)) {
            $cleaned = trim($m[1]);
        }

        // Repair single-backslash LaTeX commands inside JSON strings (\times, \text, \frac, \binom, \begin, \right, \neq)
        // so json_decode() never turns \t -> Tab ("imes"/"ext{}"), \f -> FormFeed ("rac{}"), \b -> Backspace ("inom"/"egin").
        $cleaned = (string) preg_replace(
            '/(?<!\\\\)\\\\(times|text|textbf|textrm|mathrm|tfrac|tan|theta|triangle|frac|forall|binom|begin|beta|right|rho|neq|notin)(?![a-zA-Z])/',
            '\\\\\\\\$1',
            $cleaned
        );

        $decoded = json_decode($cleaned, true);
        if (is_array($decoded)) {
            return $decoded;
        }

        // Attempt substring from first { to last }
        $firstBrace = strpos($cleaned, '{');
        $lastBrace = strrpos($cleaned, '}');
        if ($firstBrace !== false && $lastBrace !== false && $lastBrace > $firstBrace) {
            $sub = substr($cleaned, $firstBrace, $lastBrace - $firstBrace + 1);
            $decoded = json_decode($sub, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        // Recover complete question objects even if JSON output was truncated mid-stream
        $arrPos = strpos($cleaned, '"questions"');
        if ($arrPos !== false) {
            $bracketPos = strpos($cleaned, '[', $arrPos);
            if ($bracketPos !== false) {
                $recovered = self::extractCompleteJsonObjects(substr($cleaned, $bracketPos + 1));
                if (!empty($recovered)) {
                    return ['questions' => $recovered];
                }
            }
        }

        return [];
    }

    /**
     * Extract individual complete JSON objects from a potentially truncated JSON array slice.
     */
    protected static function extractCompleteJsonObjects(string $slice): array
    {
        $items = [];
        $len = strlen($slice);
        $depth = 0;
        $inString = false;
        $escape = false;
        $objStart = -1;

        for ($i = 0; $i < $len; $i++) {
            $ch = $slice[$i];
            if ($inString) {
                if ($escape) {
                    $escape = false;
                } elseif ($ch === '\\') {
                    $escape = true;
                } elseif ($ch === '"') {
                    $inString = false;
                }
                continue;
            }
            if ($ch === '"') {
                $inString = true;
                continue;
            }
            if ($ch === '{') {
                if ($depth === 0) {
                    $objStart = $i;
                }
                $depth++;
            } elseif ($ch === '}') {
                $depth--;
                if ($depth === 0 && $objStart !== -1) {
                    $objJson = substr($slice, $objStart, $i - $objStart + 1);
                    $parsed = json_decode($objJson, true);
                    if (is_array($parsed)) {
                        $items[] = $parsed;
                    }
                    $objStart = -1;
                } elseif ($depth < 0) {
                    break;
                }
            }
        }

        return $items;
    }
}
