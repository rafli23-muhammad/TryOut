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
            . "Tugas Anda:\n"
            . "1. Baca seluruh isi dokumen secara teliti (termasuk scan gambar, tabel, multi-kolom, penomoran otomatis, diagram, maupun rumus matematika).\n"
            . "2. Ekstrak SEMUA butir soal yang ada beserta opsi jawaban, kunci jawaban, dan pembahasannya.\n"
            . "3. Jika dokumen memuat kunci jawaban atau pembahasan di bagian akhir terpisah atau kolom tabel acak, cocokkan kembali ke nomor soal masing-masing.\n"
            . "4. Penulisan simbol matematika & rumus:\n"
            . "   - Untuk himpunan, pertidaksamaan, dan simbol sederhana, GUNAKAN simbol Unicode yang bersih TANPA kode LaTeX mentah (contoh: tulis `P = {x | 2 ≤ x < 8, x ∈ bilangan prima}`, opsi `{2, 5, 7}`, `∠BCD = 110°`, `sin β = 3/4` — JANGAN tulis `\\{`, `\\}`, `\\mid`, `\\le`, `\\in`, atau `\\text{...}`).\n"
            . "   - Gunakan KaTeX (`\$...\$` atau `\$\$...\$\$`) HANYA untuk pecahan bertingkat (`\$\\frac{a}{b}\$`), akar (`\$\\sqrt{7}\$`), atau sistem persamaan (`\$\\begin{cases} x+2y \\le 8 \\\\ 3x+2y \\le 12 \\end{cases}\$`), dan PASTIKAN selalu diapit tanda `\$` pembuka dan penutup.\n"
            . "5. Jika suatu soal memiliki tabel data (mis. Toko A/B/C/D), sertakan isi tabel secara rapi pada `text` soal.\n"
            . "6. Jika suatu soal belum memiliki kunci jawaban atau pembahasan di sumber, tetap ekstrak soal & opsinya dan lengkapi kunci jawaban + pembahasan singkat yang akurat.\n"
            . "7. Kembalikan HANYA JSON valid dengan struktur:\n"
            . '{"questions":[{"number":1,"page":1,"has_diagram":false,"type":"pg","text":"...","options":{"A":"...","B":"...","C":"...","D":"...","E":"..."},"statements":[],"correct_answer":"A","explanation":"..."}]}' . "\n"
            . "Aturan field:\n"
            . "- type:\n"
            . "  * 'pg': Pilihan Ganda 1 jawaban.\n"
            . "  * 'mcma': Pilihan Ganda Kompleks >1 jawaban (correct_answer berupa array ['A','C']).\n"
            . "  * 'tf': Benar/Salah 1 pernyataan (options {'Benar':'Benar (True)','Salah':'Salah (False)'}, correct_answer 'Benar' atau 'Salah').\n"
            . "  * 'matrix_tf': Tabel Benar/Salah Majemuk dengan beberapa pernyataan (isi array `statements` dengan tiap baris pernyataan, dan `correct_answer` berupa object {'0':'Benar','1':'Salah',...}).\n"
            . "- page: nomor halaman sumber (angka, mulai 1). has_diagram: true jika soal bergantung pada gambar/grafik/diagram.\n"
            . "- Jangan sertakan awalan '1. ' pada text atau 'A. ' pada isi opsi.\n"
            . "- Pastikan seluruh soal terekstrak urut.";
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

        return $normalized;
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

        $response = self::callGemini($apiKey, $parts, 90);
        if (!$response['success']) {
            return ['success' => false, 'error' => $response['error'], 'questions' => []];
        }

        $decoded = self::decodeJsonPayload($response['text']);
        $rawQuestions = $decoded['questions'] ?? (is_array($decoded) && isset($decoded[0]) ? $decoded : []);
        $normalized = is_array($rawQuestions) ? self::normalizeAiQuestions($rawQuestions) : [];

        return [
            'success' => !empty($normalized),
            'error' => empty($normalized) ? 'AI tidak menemukan soal yang valid pada dokumen.' : null,
            'questions' => $normalized,
        ];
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

        return [
            'success' => !empty($normalized),
            'error' => empty($normalized) ? 'AI tidak menemukan soal yang valid.' : null,
            'questions' => $normalized,
        ];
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
                $text = $json['candidates'][0]['content']['parts'][0]['text'] ?? '';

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

        return [];
    }
}
