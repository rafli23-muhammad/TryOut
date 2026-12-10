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
            . "2. JANGAN lewatkan SATU NOMOR SOAL pun! Periksa urutan nomor 1, 2, 3, ... hingga nomor terakhir di halaman terakhir. Jika sebuah soal terpotong antar-kolom atau antar-halaman, gabungkan menjadi satu soal utuh.\n"
            . "3. Ekstrak SEMUA jenis soal tanpa terkecuali: pilihan ganda biasa, kotak centang (☐), maupun soal berbentuk tabel pernyataan Benar/Salah majemuk (`matrix_tf`). Jika soal memiliki tabel data (mis. Toko A/B/C/D), sertakan isi tabel secara rapi pada `text`.\n"
            . "4. Jika dokumen memuat kunci jawaban atau pembahasan terpisah, cocokkan kembali ke nomor soal masing-masing.\n"
            . "5. Penulisan simbol matematika & rumus:\n"
            . "   - Untuk himpunan, pertidaksamaan, dan simbol sederhana, GUNAKAN simbol Unicode bersih TANPA kode LaTeX mentah (contoh: `P = {x | 2 ≤ x < 8, x ∈ bilangan prima}`, opsi `{2, 5, 7}`, `∠BCD = 110°`, `sin β = 3/4` — JANGAN tulis `\\{`, `\\}`, `\\mid`, `\\le`, `\\in`, atau `\\text{...}`).\n"
            . "   - Gunakan KaTeX (`\$...\$` atau `\$\$...\$\$`) HANYA untuk pecahan bertingkat (`\$\\frac{a}{b}\$`), akar (`\$\\sqrt{7}\$`), atau sistem persamaan (`\$\\begin{cases} x+2y \\le 8 \\\\ 3x+2y \\le 12 \\end{cases}\$`), dan PASTIKAN selalu diapit tanda `\$` pembuka dan penutup.\n"
            . "6. Tuliskan pembahasan yang padat dan akurat (2-3 kalimat inti per soal) agar seluruh soal dan pembahasannya termuat lengkap.\n"
            . "7. Kembalikan HANYA JSON valid berurutan berdasarkan `number` (1, 2, 3, ...) dengan struktur:\n"
            . '{"questions":[{"number":1,"page":1,"has_diagram":false,"type":"pg","text":"...","options":{"A":"...","B":"...","C":"...","D":"...","E":"..."},"statements":[],"correct_answer":"A","explanation":"..."}]}' . "\n"
            . "Aturan field:\n"
            . "- type:\n"
            . "  * 'pg': Pilihan Ganda 1 jawaban.\n"
            . "  * 'mcma': Pilihan Ganda Kompleks >1 jawaban (correct_answer berupa array ['A','C']).\n"
            . "  * 'tf': Benar/Salah 1 pernyataan (options {'Benar':'Benar (True)','Salah':'Salah (False)'}, correct_answer 'Benar' atau 'Salah').\n"
            . "  * 'matrix_tf': Tabel Benar/Salah Majemuk dengan beberapa pernyataan (isi array `statements` dengan tiap baris pernyataan, dan `correct_answer` berupa object {'0':'Benar','1':'Salah',...}).\n"
            . "- page: nomor halaman sumber (angka, mulai 1). has_diagram: true jika soal bergantung pada gambar/grafik/diagram.\n"
            . "- Jangan sertakan awalan '1. ' pada text atau 'A. ' pada isi opsi.\n"
            . "- Pastikan seluruh soal terekstrak urut dari nomor 1 hingga nomor terakhir.";
    }

    /**
     * Normalize raw AI JSON question items into consistent application schema.
     */
    protected static function normalizeAiQuestions(array $rawQuestions): array
    {
        $normalized = [];
        foreach ($rawQuestions as $idx => $rq) {
            if (!is_array($rq) || trim((string) ($rq['text'] ?? '')) === '') {
                continue;
            }
            $type = strtolower(trim((string) ($rq['type'] ?? 'pg')));
            if (!in_array($type, ['pg', 'mcma', 'tf', 'matrix_tf'], true)) {
                $type = 'pg';
            }

            $statements = [];
            if ($type === 'matrix_tf') {
                $rawStmts = is_array($rq['statements'] ?? null) ? $rq['statements'] : [];
                if (empty($rawStmts) && is_array($rq['options'] ?? null)) {
                    $rawStmts = array_values($rq['options']);
                }
                foreach ($rawStmts as $st) {
                    $cleanSt = trim((string) $st);
                    if ($cleanSt !== '') {
                        $statements[] = $cleanSt;
                    }
                }
                if (empty($statements)) {
                    $type = 'tf';
                }
            }

            $options = is_array($rq['options'] ?? null) ? $rq['options'] : [];
            if ($type === 'tf') {
                $options = ['Benar' => 'Benar (True)', 'Salah' => 'Salah (False)'];
            } elseif ($type === 'matrix_tf') {
                $options = $statements;
            }

            $correct = $rq['correct_answer'] ?? ($type === 'tf' ? 'Benar' : 'A');
            if ($type === 'mcma' && is_string($correct)) {
                $correct = array_values(array_filter(array_map('trim', explode(',', strtoupper($correct)))));
            } elseif ($type === 'pg' && is_array($correct)) {
                $correct = strtoupper(trim((string) ($correct[0] ?? 'A')));
            } elseif ($type === 'matrix_tf') {
                $normMatrix = [];
                $arrCorrect = is_array($correct) ? array_values($correct) : [];
                foreach ($statements as $sIdx => $st) {
                    $val = $correct[(string) $sIdx] ?? ($arrCorrect[$sIdx] ?? 'Benar');
                    $normMatrix[(string) $sIdx] = (strcasecmp((string) $val, 'Salah') === 0 || strtoupper(trim((string) $val)) === 'S') ? 'Salah' : 'Benar';
                }
                $correct = $normMatrix;
            }

            $normalized[] = PdfQuestionExtractor::aiRefineQuestion([
                'number' => (int) ($rq['number'] ?? ($idx + 1)),
                'page' => isset($rq['page']) ? max(1, (int) $rq['page']) : null,
                'has_diagram' => !empty($rq['has_diagram']),
                'type' => $type,
                'text' => (string) $rq['text'],
                'image' => $rq['image'] ?? null,
                'options' => $options,
                'statements' => $statements,
                'correct_answer' => $correct,
                'explanation' => (string) ($rq['explanation'] ?? 'Pembahasan dari ekstraksi AI.'),
            ]);
        }

        // Deduplicate by question number (preferring the richer item) and sort strictly ascending
        $byNumber = [];
        foreach ($normalized as $qItem) {
            $num = (int) ($qItem['number'] ?? 0);
            if ($num <= 0) {
                $byNumber[] = $qItem;
                continue;
            }
            if (!isset($byNumber[$num])) {
                $byNumber[$num] = $qItem;
            } else {
                $existingScore = mb_strlen((string) ($byNumber[$num]['text'] ?? '')) + count($byNumber[$num]['options'] ?? []) * 20 + count($byNumber[$num]['statements'] ?? []) * 20;
                $newScore = mb_strlen((string) ($qItem['text'] ?? '')) + count($qItem['options'] ?? []) * 20 + count($qItem['statements'] ?? []) * 20;
                if ($newScore > $existingScore) {
                    $byNumber[$num] = $qItem;
                }
            }
        }

        usort($byNumber, fn($a, $b) => ((int) ($a['number'] ?? 0)) <=> ((int) ($b['number'] ?? 0)));
        return array_values($byNumber);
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
        $validImages = [];
        $totalBytes = 0;
        foreach ($imagePaths as $imgPath) {
            if (!is_string($imgPath) || !file_exists($imgPath) || !is_readable($imgPath)) {
                continue;
            }
            $size = @filesize($imgPath);
            if ($size === false || $size <= 500 || ($totalBytes + $size) > 15 * 1024 * 1024) {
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
                $validImages[] = [
                    'inline_data' => [
                        'mime_type' => $mime,
                        'data' => base64_encode($rawBytes),
                    ],
                ];
                $totalBytes += $size;
                if (count($validImages) >= 16) {
                    break;
                }
            }
        }

        if ($cleanText === '' && empty($validImages)) {
            return ['success' => false, 'error' => 'Konten teks dan gambar dokumen kosong.', 'questions' => []];
        }

        $parts = [
            ['text' => self::buildExtractionPrompt($sourceLabel, $packageTitle)],
        ];
        if ($cleanText !== '') {
            $parts[] = ['text' => "Konten teks dokumen ({$sourceLabel}):\n\n" . mb_substr($rawText, 0, 120000)];
        }
        foreach ($validImages as $imgPart) {
            $parts[] = $imgPart;
        }

        return self::executeExtractionWithRecovery($apiKey, $parts, $rawText);
    }

    /**
     * Extract structured questions directly from a PDF file (including scanned/image PDFs,
     * multi-column layouts, tables, and complex mathematical notation) via Gemini Multimodal API.
     */
    public static function extractQuestionsFromPdfWithAi(string $pdfPath, string $rawText = '', string $packageTitle = ''): array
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
        } elseif (trim($rawText) !== '') {
            $parts[] = [
                'text' => "Teks hasil ekstraksi PDF:\n" . mb_substr($rawText, 0, 120000),
            ];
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
     * Execute primary extraction call and automatically run one targeted recovery pass
     * if any numbered questions (e.g. gaps or trailing pages) were skipped or truncated.
     */
    protected static function executeExtractionWithRecovery(string $apiKey, array $parts, string $rawText = ''): array
    {
        $response = self::callGemini($apiKey, $parts, 90);
        if (!$response['success']) {
            return [
                'success' => false,
                'error' => $response['error'],
                'questions' => [],
            ];
        }

        $decoded = self::decodeJsonPayload($response['text']);
        $rawQuestions = $decoded['questions'] ?? (is_array($decoded) && isset($decoded[0]) ? $decoded : []);
        $normalized = is_array($rawQuestions) ? self::normalizeAiQuestions($rawQuestions) : [];

        if (!empty($normalized)) {
            $missingNums = self::detectMissingQuestionNumbers($normalized, $rawText);
            if (!empty($missingNums) && count($missingNums) <= 25) {
                $missingStr = implode(', ', $missingNums);
                $recoveryParts = $parts;
                $recoveryParts[] = [
                    'text' => "PEMERIKSAAN KELENGKAPAN: Ekstraksi sebelumnya belum menyertakan nomor soal berikut: {$missingStr}. "
                        . "Periksa ulang SELURUH halaman dokumen (kolom kiri, kolom kanan, tabel Benar/Salah majemuk, pilihan kotak centang, dan halaman terakhir), "
                        . "lalu ekstrak HANYA soal nomor [{$missingStr}] tersebut dalam JSON `{\"questions\":[...]}`.",
                ];
                $recRes = self::callGemini($apiKey, $recoveryParts, 75);
                if (!empty($recRes['success'])) {
                    $recDecoded = self::decodeJsonPayload($recRes['text']);
                    $recRaw = $recDecoded['questions'] ?? (is_array($recDecoded) && isset($recDecoded[0]) ? $recDecoded : []);
                    if (is_array($recRaw) && !empty($recRaw)) {
                        $normalized = self::normalizeAiQuestions(array_merge($normalized, $recRaw));
                    }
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
     * Identify missing sequential question numbers (1..N) by comparing extracted numbers against raw text & gaps.
     */
    protected static function detectMissingQuestionNumbers(array $questions, string $rawText): array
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
        if (trim($rawText) !== '' && preg_match_all('/(?:^|\n)\s*(?:Soal\s*(?:No\.?\s*)?)?(\d{1,3})[\.\)]\s+\S/mu', $rawText, $m)) {
            $candidates = array_values(array_unique(array_map('intval', $m[1])));
            sort($candidates);
            // Count contiguous sequence from 1 (allowing small gaps up to 4) to ignore years like 2024 or values like 23
            $seqMax = 0;
            foreach ($candidates as $c) {
                if ($c >= 1 && $c <= 150 && $c <= max(5, $seqMax + 5)) {
                    $seqMax = max($seqMax, $c);
                }
            }
            $textMax = $seqMax;
        }

        $targetMax = max($maxExtracted, $textMax);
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
     * Refine already extracted questions using Gemini AI (with seamless local fallback).
     */
    public static function refineQuestionsWithAi(array $questions): array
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
            $payloadItems[] = [
                'index' => $idx,
                'type' => $q['type'] ?? 'pg',
                'text' => $q['text'] ?? '',
                'options' => $q['options'] ?? [],
                'correct_answer' => $q['correct_answer'] ?? 'A',
                'explanation' => $q['explanation'] ?? '',
            ];
        }

        $prompt = "Rapikan soal ujian berikut:\n"
            . "1. Bersihkan typo OCR/PDF dan format rumus matematika dengan KaTeX (\$...\$ atau \$\$...\$\$).\n"
            . "2. Pertahankan panah '→' bila sudah ada atau format langkah pembahasan dengan rapi.\n"
            . "3. Jika explanation masih generik ('Pembahasan hasil ekstraksi berkas PDF.' atau 'Pembahasan belum tersedia.'), tuliskan pembahasan singkat yang jelas dan benar sesuai kunci jawaban.\n"
            . "Kembalikan JSON valid: {\"questions\":[{\"index\":0,\"text\":\"...\",\"options\":{\"A\":\"...\"},\"explanation\":\"...\"}]}\n\n"
            . json_encode($payloadItems, JSON_UNESCAPED_UNICODE);

        $response = self::callGemini($apiKey, [['text' => $prompt]], 60);
        if (!$response['success']) {
            return [
                'questions' => $locallyRefined,
                'used_ai' => false,
                'warning' => $response['error'],
            ];
        }

        $decoded = self::decodeJsonPayload($response['text']);
        $aiList = $decoded['questions'] ?? [];
        if (!is_array($aiList) || empty($aiList)) {
            return [
                'questions' => $locallyRefined,
                'used_ai' => false,
            ];
        }

        foreach ($aiList as $aiItem) {
            $idx = $aiItem['index'] ?? null;
            if ($idx !== null && isset($locallyRefined[$idx])) {
                if (!empty($aiItem['text'])) {
                    $locallyRefined[$idx]['text'] = trim((string) $aiItem['text']);
                }
                if (!empty($aiItem['options']) && is_array($aiItem['options'])) {
                    $locallyRefined[$idx]['options'] = array_merge($locallyRefined[$idx]['options'], $aiItem['options']);
                }
                if (!empty($aiItem['explanation'])) {
                    $locallyRefined[$idx]['explanation'] = trim((string) $aiItem['explanation']);
                }
                $locallyRefined[$idx] = PdfQuestionExtractor::aiRefineQuestion($locallyRefined[$idx]);
            }
        }

        return [
            'questions' => $locallyRefined,
            'used_ai' => true,
        ];
    }

    /**
     * Execute HTTP POST to Gemini REST API with automatic fallback across supported models.
     */
    protected static function callGemini(string $apiKey, array $parts, int $timeoutSeconds = 60): array
    {
        $configured = trim((string) env('GEMINI_MODEL', ''));
        $models = array_values(array_unique(array_filter(array_merge(
            [$configured, self::DEFAULT_MODEL],
            self::FALLBACK_MODELS
        ))));

        $lastError = 'Gemini AI gagal merespons.';

        foreach ($models as $idx => $model) {
            $url = 'https://generativelanguage.googleapis.com/v1beta/models/' . $model . ':generateContent';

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
                    $body = $response->json();
                    $errMsg = $body['error']['message'] ?? ('HTTP ' . $response->status());
                    $lastError = 'Gemini AI error: ' . $errMsg;
                    Log::warning("Gemini API ({$model}) request failed: " . $errMsg);

                    $isModelUnavailable = $response->status() === 404
                        || preg_match('/no longer available|not found|not supported|deprecated/i', $errMsg);
                    if ($isModelUnavailable && $idx < count($models) - 1) {
                        continue;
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
                return ['success' => false, 'error' => $lastError, 'text' => ''];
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
