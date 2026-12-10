<?php

namespace App\Http\Controllers;

use App\Services\TryoutDataStore;
use Illuminate\Http\Request;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Writer\Csv as CsvWriter;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Smalot\PdfParser\Parser as PdfParser;
use App\Services\PdfQuestionExtractor;
use App\Services\DocxQuestionExtractor;
use App\Services\AiQuestionService;

class AdminController extends Controller
{
    protected function checkAdminAuth()
    {
        if (!session('admin_id')) {
            return redirect('/admin/login')->with('error', 'Silakan login sebagai administrator.');
        }
        return null;
    }

    public function dashboard()
    {
        if ($redirect = $this->checkAdminAuth()) return $redirect;

        $data = TryoutDataStore::read();

        $totalPackages = count($data['packages'] ?? []);
        $totalQuestions = count($data['questions'] ?? []);
        $totalStudents = count(array_filter($data['users'] ?? [], fn($u) => ($u['role'] ?? '') === 'student'));
        $totalOrders = count($data['orders'] ?? []);
        $pendingOrders = count(array_filter($data['orders'] ?? [], fn($o) => ($o['status'] ?? '') === 'pending'));
        $activeSessions = count(array_filter($data['exam_sessions'] ?? [], fn($s) => ($s['status'] ?? '') === 'in_progress'));
        $totalViolations = count($data['violation_logs'] ?? []);

        $recentOrders = collect($data['orders'] ?? [])->sortByDesc('created_at')->take(5)->values();
        $recentSessions = collect($data['exam_sessions'] ?? [])->sortByDesc('started_at')->take(5)->values();

        // Score Analytics for Admin Dashboard Charts
        $submittedSessions = collect($data['exam_sessions'] ?? [])->where('status', 'submitted')->values();
        $packagesMap = collect($data['packages'] ?? [])->keyBy('id');

        $categoryScores = [
            'SNBT' => [],
            'TKA SD' => [],
            'TKA SMP' => [],
            'TKA SMA' => [],
        ];
        foreach ($submittedSessions as $sess) {
            $pkg = $packagesMap->get($sess['package_id'] ?? '');
            $cat = TryoutDataStore::normalizeCategory($pkg['category'] ?? '', $sess['package_title'] ?? ($pkg['title'] ?? ''));
            $categoryScores[$cat][] = (float) ($sess['score'] ?? 0);
        }

        $chartCategoryLabels = array_keys($categoryScores);
        $chartCategoryAvg = array_map(fn($scores) => count($scores) > 0 ? round(array_sum($scores) / count($scores), 1) : 0, array_values($categoryScores));
        $chartCategoryCounts = array_map(fn($scores) => count($scores), array_values($categoryScores));

        $passedCount = $submittedSessions->filter(fn($s) => !empty($s['is_passed']))->count();
        $failedCount = $submittedSessions->count() - $passedCount;

        return view('admin.dashboard', compact(
            'totalPackages',
            'totalQuestions',
            'totalStudents',
            'totalOrders',
            'pendingOrders',
            'activeSessions',
            'totalViolations',
            'recentOrders',
            'recentSessions',
            'chartCategoryLabels',
            'chartCategoryAvg',
            'chartCategoryCounts',
            'passedCount',
            'failedCount'
        ));
    }

    // --- MANAJEMEN PAKET TRY OUT ---
    public function packages()
    {
        if ($redirect = $this->checkAdminAuth()) return $redirect;

        $data = TryoutDataStore::read();
        $packages = collect($data['packages'] ?? [])->sortByDesc('created_at')->values();
        $questionsCount = collect($data['questions'] ?? [])->groupBy('package_id')->map->count();

        return view('admin.packages', compact('packages', 'questionsCount'));
    }

    public function storePackage(Request $request)
    {
        if ($redirect = $this->checkAdminAuth()) return $redirect;

        $request->validate([
            'title' => 'required|string|max:150',
            'category' => 'required|string|max:80',
            'description' => 'required|string',
            'duration_minutes' => 'required|integer|min:5|max:360',
            'passing_grade' => 'required|numeric|min:0|max:1000',
            'price' => 'required|integer|min:0',
            'max_violations' => 'required|integer|min:1|max:10',
            'max_attempts' => 'nullable|integer|min:1|max:10',
        ]);

        $data = TryoutDataStore::read();
        $newPackage = [
            'id' => 'pkg_' . strtolower(substr(preg_replace('/[^a-zA-Z0-9]/', '', $request->input('title')), 0, 10)) . '_' . substr(uniqid(), -4),
            'title' => trim($request->input('title')),
            'category' => trim($request->input('category')),
            'description' => trim($request->input('description')),
            'duration_minutes' => (int) $request->input('duration_minutes'),
            'passing_grade' => (float) $request->input('passing_grade'),
            'price' => (int) $request->input('price'),
            'max_violations' => (int) $request->input('max_violations'),
            'max_attempts' => (int) ($request->input('max_attempts') ?: 2),
            'is_active' => $request->boolean('is_active', true),
            'created_at' => date('Y-m-d H:i:s'),
        ];

        $data['packages'][] = $newPackage;
        TryoutDataStore::write($data);

        return redirect('/admin/packages')->with('success', 'Paket try out "' . $newPackage['title'] . '" berhasil dibuat!');
    }

    public function updatePackage(Request $request, $id)
    {
        if ($redirect = $this->checkAdminAuth()) return $redirect;

        $request->validate([
            'title' => 'required|string|max:150',
            'category' => 'required|string|max:80',
            'description' => 'required|string',
            'duration_minutes' => 'required|integer|min:5|max:360',
            'passing_grade' => 'required|numeric|min:0|max:1000',
            'price' => 'required|integer|min:0',
            'max_violations' => 'required|integer|min:1|max:10',
            'max_attempts' => 'nullable|integer|min:1|max:10',
        ]);

        $data = TryoutDataStore::read();
        $found = false;

        foreach ($data['packages'] as &$pkg) {
            if ($pkg['id'] === $id) {
                $pkg['title'] = trim($request->input('title'));
                $pkg['category'] = trim($request->input('category'));
                $pkg['description'] = trim($request->input('description'));
                $pkg['duration_minutes'] = (int) $request->input('duration_minutes');
                $pkg['passing_grade'] = (float) $request->input('passing_grade');
                $pkg['price'] = (int) $request->input('price');
                $pkg['max_violations'] = (int) $request->input('max_violations');
                $pkg['max_attempts'] = (int) ($request->input('max_attempts') ?: ($pkg['max_attempts'] ?? 2));
                $pkg['is_active'] = $request->boolean('is_active');
                $found = true;
                break;
            }
        }
        unset($pkg);

        if (!$found) {
            return redirect('/admin/packages')->with('error', 'Paket tidak ditemukan.');
        }

        TryoutDataStore::write($data);
        return redirect('/admin/packages')->with('success', 'Paket try out berhasil diperbarui!');
    }

    public function deletePackage($id)
    {
        if ($redirect = $this->checkAdminAuth()) return $redirect;

        $data = TryoutDataStore::read();
        $data['packages'] = array_values(array_filter($data['packages'] ?? [], fn($p) => $p['id'] !== $id));
        $data['questions'] = array_values(array_filter($data['questions'] ?? [], fn($q) => $q['package_id'] !== $id));

        TryoutDataStore::write($data);
        return redirect('/admin/packages')->with('success', 'Paket try out dan seluruh soalnya berhasil dihapus.');
    }

    // --- MANAJEMEN SOAL ---
    public function questions(Request $request, $packageId)
    {
        if ($redirect = $this->checkAdminAuth()) return $redirect;

        $data = TryoutDataStore::read();
        $package = collect($data['packages'] ?? [])->firstWhere('id', $packageId);

        if (!$package) {
            return redirect('/admin/packages')->with('error', 'Paket tidak ditemukan.');
        }

        $allPackages = collect($data['packages'] ?? [])->values();
        $questions = collect($data['questions'] ?? [])
            ->where('package_id', $packageId)
            ->sortBy('number')
            ->values();

        return view('admin.questions', compact('package', 'allPackages', 'questions'));
    }

    public function storeQuestion(Request $request, $packageId)
    {
        if ($redirect = $this->checkAdminAuth()) return $redirect;

        $request->validate([
            'type' => 'required|in:pg,mcma,tf,matrix_tf',
            'text' => 'required|string',
            'explanation' => 'nullable|string',
        ]);

        $data = TryoutDataStore::read();
        $type = $request->input('type');

        $options = [];
        $correctAnswer = null;
        $statements = null;

        if ($type === 'pg') {
            $options = [
                'A' => trim($request->input('option_a', '')),
                'B' => trim($request->input('option_b', '')),
                'C' => trim($request->input('option_c', '')),
                'D' => trim($request->input('option_d', '')),
                'E' => trim($request->input('option_e', '')),
            ];
            $options = array_filter($options, fn($val) => $val !== '');
            $correctAnswer = strtoupper(trim($request->input('correct_pg', 'A')));
        } elseif ($type === 'mcma') {
            $options = [
                'A' => trim($request->input('option_mcma_a', '')),
                'B' => trim($request->input('option_mcma_b', '')),
                'C' => trim($request->input('option_mcma_c', '')),
                'D' => trim($request->input('option_mcma_d', '')),
                'E' => trim($request->input('option_mcma_e', '')),
            ];
            $options = array_filter($options, fn($val) => $val !== '');
            $correctAnswer = (array) $request->input('correct_mcma', []);
        } elseif ($type === 'tf') {
            $options = [
                'Benar' => 'Benar (True)',
                'Salah' => 'Salah (False)',
            ];
            $correctAnswer = $request->input('correct_tf', 'Benar');
        } elseif ($type === 'matrix_tf') {
            $rawStatements = (array) $request->input('matrix_statements', []);
            $statements = [];
            foreach ($rawStatements as $stmt) {
                if (trim((string)$stmt) !== '') {
                    $statements[] = trim((string)$stmt);
                }
            }
            $options = $statements;
            $correctMatrix = (array) $request->input('correct_matrix', []);
            $correctAnswer = [];
            foreach ($statements as $idx => $st) {
                $ansVal = $correctMatrix[$idx] ?? 'Benar';
                $correctAnswer[(string)$idx] = (strcasecmp($ansVal, 'Salah') === 0) ? 'Salah' : 'Benar';
            }
        }

        $difficulty = strtolower($request->input('difficulty', 'sedang'));
        if (!in_array($difficulty, ['mudah', 'sedang', 'sukar'])) {
            $difficulty = 'sedang';
        }

        $existingCount = collect($data['questions'] ?? [])->where('package_id', $packageId)->count();

        $newQ = [
            'id' => uniqid('q_' . $type . '_'),
            'package_id' => $packageId,
            'type' => $type,
            'number' => $existingCount + 1,
            'difficulty' => $difficulty,
            'text' => trim($request->input('text')),
            'options' => $options,
            'statements' => $statements,
            'correct_answer' => $correctAnswer,
            'explanation' => trim($request->input('explanation') ?: 'Tidak ada pembahasan khusus.'),
            'created_at' => date('Y-m-d H:i:s'),
        ];

        $data['questions'][] = $newQ;
        TryoutDataStore::write($data);

        return redirect('/admin/packages/' . $packageId . '/questions')->with('success', 'Soal nomor ' . $newQ['number'] . ' berhasil ditambahkan!');
    }

    public function deleteQuestion($packageId, $questionId)
    {
        if ($redirect = $this->checkAdminAuth()) return $redirect;

        $data = TryoutDataStore::read();
        $data['questions'] = array_values(array_filter($data['questions'] ?? [], fn($q) => $q['id'] !== $questionId));

        // Renumber remaining questions in package
        $num = 1;
        foreach ($data['questions'] as &$q) {
            if ($q['package_id'] === $packageId) {
                $q['number'] = $num++;
            }
        }
        unset($q);

        TryoutDataStore::write($data);
        return redirect('/admin/packages/' . $packageId . '/questions')->with('success', 'Soal berhasil dihapus.');
    }

    // --- TEMPLATE & IMPORT EXCEL ---
    public function downloadTemplateExcel()
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Template Soal');

        // Headers
        $headers = [
            'A1' => 'No',
            'B1' => 'Tipe Soal (PG/MCMA/TF)',
            'C1' => 'Pertanyaan',
            'D1' => 'Opsi A',
            'E1' => 'Opsi B',
            'F1' => 'Opsi C',
            'G1' => 'Opsi D',
            'H1' => 'Opsi E',
            'I1' => 'Kunci Jawaban',
            'J1' => 'Pembahasan',
        ];

        foreach ($headers as $cell => $val) {
            $sheet->setCellValue($cell, $val);
            $sheet->getStyle($cell)->getFont()->setBold(true);
        }

        // Example Rows
        $samples = [
            [
                1,
                'PG',
                'Berapakah hasil dari 15 x 12 + 20?',
                '180',
                '190',
                '200',
                '210',
                '220',
                'C',
                '15 x 12 = 180. Lalu 180 + 20 = 200 (Jawaban C).',
            ],
            [
                2,
                'MCMA',
                'Pilih negara-negara yang merupakan anggota pendiri ASEAN: (Pilih jawaban benar)',
                'Indonesia',
                'Malaysia',
                'Singapura',
                'Australia',
                'Filipina',
                'A,B,C,E',
                'Lima negara pendiri ASEAN adalah Indonesia, Malaysia, Filipina, Singapura, dan Thailand.',
            ],
            [
                3,
                'TF',
                'Fotosintesis pada tumbuhan menghasilkan oksigen dan glukosa dari CO2 serta air dengan bantuan cahaya matahari.',
                'Benar',
                'Salah',
                '',
                '',
                '',
                'Benar',
                'Reaksi fotosintesis: 6CO2 + 6H2O + cahaya -> C6H12O6 + 6O2.',
            ],
        ];

        $rowIdx = 2;
        foreach ($samples as $sample) {
            $colLetter = 'A';
            foreach ($sample as $value) {
                $sheet->setCellValue($colLetter . $rowIdx, $value);
                $colLetter++;
            }
            $rowIdx++;
        }

        foreach (range('A', 'J') as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }

        $writer = new Xlsx($spreadsheet);
        $filename = 'template_soal_cemerlang.xlsx';

        return response()->streamDownload(function () use ($writer) {
            $writer->save('php://output');
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    public function downloadTemplateCsv()
    {
        $headers = [
            "Content-type"        => "text/csv; charset=UTF-8",
            "Content-Disposition" => "attachment; filename=template_soal_cemerlang.csv",
        ];

        $columns = ['No', 'Tipe Soal (PG/MCMA/TF)', 'Pertanyaan', 'Opsi A', 'Opsi B', 'Opsi C', 'Opsi D', 'Opsi E', 'Kunci Jawaban', 'Pembahasan'];
        $samples = [
            [1, 'PG', 'Berapakah hasil dari 15 x 12 + 20?', '180', '190', '200', '210', '220', 'C', '15 x 12 = 180. 180 + 20 = 200.'],
            [2, 'MCMA', 'Pilih negara pendiri ASEAN:', 'Indonesia', 'Malaysia', 'Singapura', 'Australia', 'Filipina', 'A,B,C,E', 'Pendiri ASEAN: ID, MY, PH, SG, TH.'],
            [3, 'TF', 'Fotosintesis menghasilkan oksigen.', 'Benar', 'Salah', '', '', '', 'Benar', 'Fotosintesis menghasilkan O2.'],
        ];

        $callback = function () use ($columns, $samples) {
            $file = fopen('php://output', 'w');
            fprintf($file, chr(0xEF).chr(0xBB).chr(0xBF)); // UTF-8 BOM
            fputcsv($file, $columns);
            foreach ($samples as $row) {
                fputcsv($file, $row);
            }
            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }

    public function importExcel(Request $request, $packageId)
    {
        if ($redirect = $this->checkAdminAuth()) return $redirect;

        @set_time_limit(240);
        @ini_set('memory_limit', '512M');

        $request->validate([
            'excel_file' => 'required|file|max:51200',
        ]);

        $file = $request->file('excel_file');
        $extension = strtolower((string) $file->getClientOriginalExtension());
        if ($extension !== '' && !in_array($extension, ['xlsx', 'xls', 'csv', 'txt', 'ods'], true)) {
            return back()->with('error', 'Format file tidak didukung. Unggah berkas Excel (.xlsx, .xls, .ods) atau .csv.');
        }

        $data = TryoutDataStore::read();
        $package = collect($data['packages'] ?? [])->firstWhere('id', $packageId);

        $importedQuestions = [];
        $existingCount = collect($data['questions'] ?? [])->where('package_id', $packageId)->count();
        $shouldRefine = $request->boolean('ai_refine', true);
        $allRows = [];
        $allSheetsText = [];
        $aiError = null;

        try {
            $filePath = $file->getRealPath();
            $rawPeek = (string) @file_get_contents($filePath, false, null, 0, 2048);

            // Detect HTML tables saved with .xls extension (common Indonesian export format)
            if (in_array($extension, ['xls', 'csv', 'txt'], true) && preg_match('/<(?:html|table|tr|tbody|!doctype)\b/i', $rawPeek)) {
                $html = (string) @file_get_contents($filePath);
                $dom = new \DOMDocument();
                libxml_use_internal_errors(true);
                @$dom->loadHTML('<?xml encoding="utf-8" ?>' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
                libxml_clear_errors();
                foreach ($dom->getElementsByTagName('tr') as $tr) {
                    $rowCells = [];
                    foreach ($tr->childNodes as $cell) {
                        if ($cell instanceof \DOMElement && in_array(strtolower($cell->tagName), ['td', 'th'], true)) {
                            $rowCells[] = trim(preg_replace('/\s+/', ' ', $cell->textContent));
                        }
                    }
                    if (array_filter($rowCells, fn($c) => $c !== '')) {
                        $allRows[] = $rowCells;
                    }
                }
            } elseif ($extension === 'csv' || $extension === 'txt') {
                $rawContent = (string) @file_get_contents($filePath);
                // Strip UTF-8 / UTF-16 BOM and convert non-UTF-8 CSV (e.g. Windows-1252) cleanly
                if (str_starts_with($rawContent, "\xFF\xFE")) {
                    $rawContent = (string) @mb_convert_encoding(substr($rawContent, 2), 'UTF-8', 'UTF-16LE');
                } elseif (str_starts_with($rawContent, "\xFE\xFF")) {
                    $rawContent = (string) @mb_convert_encoding(substr($rawContent, 2), 'UTF-8', 'UTF-16BE');
                } else {
                    $rawContent = preg_replace('/^\xEF\xBB\xBF/', '', $rawContent);
                    if (!mb_check_encoding($rawContent, 'UTF-8')) {
                        $rawContent = (string) @mb_convert_encoding($rawContent, 'UTF-8', 'Windows-1252');
                    }
                }

                $firstLine = strtok($rawContent, "\r\n") ?: '';
                $delimiter = ',';
                if (substr_count($firstLine, ';') > substr_count($firstLine, ',')) {
                    $delimiter = ';';
                } elseif (substr_count($firstLine, "\t") > substr_count($firstLine, ',')) {
                    $delimiter = "\t";
                }

                $mem = fopen('php://temp', 'r+');
                fwrite($mem, $rawContent);
                rewind($mem);
                while (($row = fgetcsv($mem, 16384, $delimiter)) !== false) {
                    $cleanRow = array_map(fn($c) => trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $c)), $row);
                    if (array_filter($cleanRow, fn($c) => $c !== '')) {
                        $allRows[] = $cleanRow;
                    }
                }
                fclose($mem);
            } else {
            $spreadsheet = IOFactory::load($filePath);
                $allSheetRowGroups = [];
                foreach ($spreadsheet->getAllSheets() as $sIdx => $sheet) {
                    $sheetTitle = $sheet->getTitle();
                    $rawRows = $sheet->toArray(null, true, true, false);
                    $sheetNonEmpty = [];
                    foreach ($rawRows as $row) {
                        $cleanRow = array_map(fn($c) => trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $c)), $row);
                        if (array_filter($cleanRow, fn($c) => $c !== '')) {
                            $sheetNonEmpty[] = $cleanRow;
                        }
                    }
                    if (!empty($sheetNonEmpty)) {
                        $allSheetRowGroups[] = $sheetNonEmpty;
                        if (empty($allRows)) {
                            $allRows = $sheetNonEmpty;
                        }
                        $allSheetsText[] = "=== Sheet: {$sheetTitle} ===";
                        foreach ($sheetNonEmpty as $r) {
                            $allSheetsText[] = implode(' | ', $r);
                        }
                    }
                }
            }

            if (empty($allSheetRowGroups ?? null) && !empty($allRows)) {
                $allSheetRowGroups = [$allRows];
            }

            foreach (($allSheetRowGroups ?? []) as $sheetRows) {
                // Detect header row cleanly across first 5 rows (skipping decorative title rows)
                $colMap = $this->detectSpreadsheetColumnMap($sheetRows);
                $dataRows = $colMap['has_header'] ? array_slice($sheetRows, $colMap['header_row_index'] + 1) : $sheetRows;

                // Only run structured positional parsing when header was found OR row explicitly looks like template columns
                $canParseStructured = $colMap['has_header']
                    || (!empty($dataRows) && in_array(strtolower(trim((string) ($dataRows[0][1] ?? ''))), ['pg', 'mcma', 'tf', 'matrix_tf'], true));

                if ($canParseStructured) {
                    foreach ($dataRows as $row) {
                        $parsed = $this->parseMappedRowToQuestion($row, $colMap, $packageId, $existingCount + count($importedQuestions) + 1);
                        if ($parsed) {
                            $importedQuestions[] = $parsed;
                        }
                    }
                }
            }

            $usedAiExtract = false;
            // Fallback to Gemini AI whenever spreadsheet layout is custom/unstructured (or structured parse found nothing)
            if (empty($importedQuestions) && (!empty($allRows) || !empty($allSheetsText)) && AiQuestionService::hasApiKey()) {
                if (empty($allSheetsText)) {
                    foreach ($allRows as $r) {
                        $allSheetsText[] = implode(' | ', array_map(fn($v) => trim((string) $v), $r));
                    }
                }
                $aiResult = AiQuestionService::extractQuestionsFromTextWithAi(
                    implode("\n", $allSheetsText),
                    'Excel / CSV',
                    $package['title'] ?? ''
                );
                if (!empty($aiResult['success']) && !empty($aiResult['questions'])) {
                    $usedAiExtract = true;
                    foreach ($aiResult['questions'] as $aq) {
                        $qItem = [
                            'id' => uniqid('q_' . ($aq['type'] ?? 'pg') . '_'),
                            'package_id' => $packageId,
                            'type' => $aq['type'] ?? 'pg',
                            'number' => $existingCount + count($importedQuestions) + 1,
                            'text' => $aq['text'] ?? '',
                            'options' => $aq['options'] ?? [],
                            'correct_answer' => $aq['correct_answer'] ?? 'A',
                            'explanation' => $aq['explanation'] ?? 'Pembahasan dari ekstraksi AI Excel.',
                            'created_at' => date('Y-m-d H:i:s'),
                        ];
                        if (!empty($aq['statements'])) {
                            $qItem['statements'] = $aq['statements'];
                        }
                        $importedQuestions[] = $qItem;
                    }
                } else {
                    $aiError = $aiResult['error'] ?? null;
                }
            }

            if (!empty($importedQuestions) && $shouldRefine && !$usedAiExtract) {
                $refinedResult = AiQuestionService::refineQuestionsWithAi($importedQuestions, true);
                $refinedList = $refinedResult['questions'] ?? [];
                foreach ($importedQuestions as $idx => &$iq) {
                    if (isset($refinedList[$idx])) {
                        $iq['text'] = $refinedList[$idx]['text'] ?? $iq['text'];
                        $iq['options'] = !empty($refinedList[$idx]['options']) ? $refinedList[$idx]['options'] : $iq['options'];
                        $iq['explanation'] = $refinedList[$idx]['explanation'] ?? $iq['explanation'];
                        if (!empty($refinedList[$idx]['statements'])) {
                            $iq['statements'] = $refinedList[$idx]['statements'];
                        }
                    }
                }
                unset($iq);
            }
        } catch (\Throwable $e) {
            return back()->with('error', 'Gagal memproses file Excel/CSV: ' . $e->getMessage());
        }

        if (empty($importedQuestions)) {
            if ($aiError) {
                return back()->with('error', 'Gagal membaca file Excel/CSV melalui AI (' . $aiError . '). Pastikan kolom berisi soal yang jelas atau gunakan template resmi.');
            }
            return back()->with('error', 'Tidak ada soal valid yang ditemukan dalam file Excel/CSV ini.');
        }

        $data['questions'] = array_merge($data['questions'] ?? [], $importedQuestions);
        TryoutDataStore::write($data);

        return redirect('/admin/packages/' . $packageId . '/questions')
            ->with('success', 'Berhasil mengimpor ' . count($importedQuestions) . ' soal ke dalam paket try out' . ($shouldRefine ? ' (dibersihkan dengan AI)!' : '!'));
    }

    /**
     * Detect column indices dynamically across the first 5 non-empty Excel/CSV rows,
     * avoiding decorative sheet title banners while falling back to template indices.
     */
    protected function detectSpreadsheetColumnMap(array $rows): array
    {
        $defaultMap = [
            'has_header' => false,
            'header_row_index' => 0,
            'type' => 1,
            'text' => 2,
            'a' => 3,
            'b' => 4,
            'c' => 5,
            'd' => 6,
            'e' => 7,
            'key' => 8,
            'explanation' => 9,
        ];

        $scanLimit = min(5, count($rows));
        for ($rIdx = 0; $rIdx < $scanLimit; $rIdx++) {
            $candidateRow = is_array($rows[$rIdx] ?? null) ? $rows[$rIdx] : [];
            $norm = array_map(fn($h) => strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $h))), $candidateRow);
            $nonEmptyCount = count(array_filter($norm, fn($v) => $v !== ''));
            if ($nonEmptyCount < 2) {
                continue;
            }

            $tempMap = [
                'type' => null,
                'text' => null,
                'a' => null,
                'b' => null,
                'c' => null,
                'd' => null,
                'e' => null,
                'key' => null,
                'explanation' => null,
            ];

            $matchedCols = 0;
            foreach ($norm as $idx => $h) {
                if ($h === '') continue;
                if (str_contains($h, 'tipe') || str_contains($h, 'type') || str_contains($h, 'jenis')) {
                    if ($tempMap['type'] === null) { $tempMap['type'] = $idx; $matchedCols++; }
                } elseif ($h === 'soal' || $h === 'pertanyaan' || $h === 'question' || str_contains($h, 'pertanyaan') || str_contains($h, 'teks soal') || str_contains($h, 'isi soal') || preg_match('/\bsoal\b/i', $h)) {
                    if ($tempMap['text'] === null) { $tempMap['text'] = $idx; $matchedCols++; }
                } elseif ($h === 'a' || str_contains($h, 'opsi a') || str_contains($h, 'pilihan a')) {
                    if ($tempMap['a'] === null) { $tempMap['a'] = $idx; $matchedCols++; }
                } elseif ($h === 'b' || str_contains($h, 'opsi b') || str_contains($h, 'pilihan b')) {
                    if ($tempMap['b'] === null) { $tempMap['b'] = $idx; $matchedCols++; }
                } elseif ($h === 'c' || str_contains($h, 'opsi c') || str_contains($h, 'pilihan c')) {
                    if ($tempMap['c'] === null) { $tempMap['c'] = $idx; $matchedCols++; }
                } elseif ($h === 'd' || str_contains($h, 'opsi d') || str_contains($h, 'pilihan d')) {
                    if ($tempMap['d'] === null) { $tempMap['d'] = $idx; $matchedCols++; }
                } elseif ($h === 'e' || str_contains($h, 'opsi e') || str_contains($h, 'pilihan e')) {
                    if ($tempMap['e'] === null) { $tempMap['e'] = $idx; $matchedCols++; }
                } elseif (str_contains($h, 'kunci') || str_contains($h, 'jawaban') || str_contains($h, 'key')) {
                    if ($tempMap['key'] === null) { $tempMap['key'] = $idx; $matchedCols++; }
                } elseif (str_contains($h, 'pembahasan') || str_contains($h, 'penjelasan') || str_contains($h, 'solusi')) {
                    if ($tempMap['explanation'] === null) { $tempMap['explanation'] = $idx; $matchedCols++; }
                }
            }

            if ($tempMap['text'] !== null && $matchedCols >= 2) {
                $tempMap['has_header'] = true;
                $tempMap['header_row_index'] = $rIdx;
                return $tempMap;
            }
        }

        return $defaultMap;
    }

    protected function parseMappedRowToQuestion(array $row, array $colMap, string $packageId, int $number): ?array
    {
        $get = fn($k, $default = '') => ($colMap[$k] !== null && isset($row[$colMap[$k]])) ? $row[$colMap[$k]] : $default;
        $mappedRow = [
            0 => $row[0] ?? $number,
            1 => $get('type', 'pg'),
            2 => $get('text', ''),
            3 => $get('a', ''),
            4 => $get('b', ''),
            5 => $get('c', ''),
            6 => $get('d', ''),
            7 => $get('e', ''),
            8 => $get('key', ''),
            9 => $get('explanation', ''),
        ];
        return $this->parseRowToQuestion($mappedRow, $packageId, $number);
    }

    protected function normalizeExcelQuestionType(string $rawType): string
    {
        $t = strtolower(trim($rawType));
        $t = preg_replace('/[\s\-]+/', '_', $t) ?? $t;
        if (in_array($t, ['mcma', 'pgk', 'pg_kompleks', 'pilihan_ganda_kompleks', 'multi', 'multi_choice', 'checkbox'], true)) {
            return 'mcma';
        }
        if (in_array($t, ['matrix_tf', 'matrix', 'tabel_benar_salah', 'benar_salah_majemuk', 'bs_majemuk'], true)) {
            return 'matrix_tf';
        }
        if (in_array($t, ['tf', 'benar_salah', 'benar/salah', 'true_false', 'bs'], true)) {
            return 'tf';
        }
        return 'pg';
    }

    protected function parseRowToQuestion(array $row, string $packageId, int $number): ?array
    {
        $type = $this->normalizeExcelQuestionType((string) ($row[1] ?? 'pg'));

        $text = trim((string) ($row[2] ?? ''));
        if ($text === '') return null;

        $optA = trim((string) ($row[3] ?? ''));
        $optB = trim((string) ($row[4] ?? ''));
        $optC = trim((string) ($row[5] ?? ''));
        $optD = trim((string) ($row[6] ?? ''));
        $optE = trim((string) ($row[7] ?? ''));
        $rawKey = trim((string) ($row[8] ?? ''));
        $explanation = trim((string) ($row[9] ?? ''));

        // Auto-promote pg -> mcma if key explicitly lists multiple options (e.g. "A, C")
        if ($type === 'pg' && preg_match('/^[A-Ea-e](\s*,\s*[A-Ea-e])+$/', $rawKey)) {
            $type = 'mcma';
        }

        $options = [];
        $statements = [];
        $correctAnswer = null;

        if ($type === 'pg') {
            $options = array_filter([
                'A' => $optA,
                'B' => $optB,
                'C' => $optC,
                'D' => $optD,
                'E' => $optE,
            ], fn($v) => $v !== '');
            $correctAnswer = strtoupper(substr($rawKey, 0, 1)) ?: 'A';
        } elseif ($type === 'mcma') {
            $options = array_filter([
                'A' => $optA,
                'B' => $optB,
                'C' => $optC,
                'D' => $optD,
                'E' => $optE,
            ], fn($v) => $v !== '');
            $parts = preg_split('/\s*[,;]\s*/', strtoupper($rawKey)) ?: [];
            $correctAnswer = array_values(array_filter(array_map('trim', $parts)));
            if (empty($correctAnswer)) $correctAnswer = ['A'];
        } elseif ($type === 'tf') {
            $options = [
                'Benar' => 'Benar (True)',
                'Salah' => 'Salah (False)',
            ];
            $correctAnswer = (stripos($rawKey, 'salah') !== false || stripos($rawKey, 'false') !== false || strtoupper($rawKey) === 'S') ? 'Salah' : 'Benar';
        } elseif ($type === 'matrix_tf') {
            $candidates = array_values(array_filter([$optA, $optB, $optC, $optD, $optE], fn($v) => $v !== ''));
            if (count($candidates) === 1 && preg_match('/[\r\n;\|]/', $candidates[0])) {
                $candidates = array_values(array_filter(array_map('trim', preg_split('/[\r\n;\|]+/', $candidates[0]) ?: [])));
            }
            $statements = $candidates;
            $options = $statements;
            $keyParts = preg_split('/\s*[,;|]\s*/', $rawKey) ?: [];
            $correctAnswer = [];
            foreach ($statements as $sIdx => $st) {
                $kv = strtolower(trim((string) ($keyParts[$sIdx] ?? 'Benar')));
                $correctAnswer[(string) $sIdx] = (in_array($kv, ['salah', 's', 'false', 'tidak', '0'], true) || str_contains($kv, 'salah')) ? 'Salah' : 'Benar';
            }
        }

        $record = [
            'id' => uniqid('q_' . $type . '_'),
            'package_id' => $packageId,
            'type' => $type,
            'number' => $number,
            'text' => $text,
            'options' => $options,
            'correct_answer' => $correctAnswer,
            'explanation' => $explanation ?: 'Pembahasan belum tersedia.',
            'created_at' => date('Y-m-d H:i:s'),
        ];
        if (!empty($statements)) {
            $record['statements'] = $statements;
        }
        return $record;
    }

    // --- GENERATE SOAL DARI PDF & PENGATURAN AI ---
    public function saveAiSettings(Request $request)
    {
        if ($redirect = $this->checkAdminAuth()) return $redirect;

        $request->validate([
            'gemini_api_key' => 'nullable|string|max:255',
        ]);

        AiQuestionService::saveApiKey($request->input('gemini_api_key'));

        $msg = trim((string) $request->input('gemini_api_key')) !== ''
            ? 'Gemini API Key berhasil disimpan! AI siap membaca file PDF scan, rumus, dan teks.'
            : 'Gemini API Key dihapus. Sistem kembali menggunakan mode parser lokal.';

        return back()->with('success', $msg);
    }

    public function showPdfGenerator($packageId)
    {
        if ($redirect = $this->checkAdminAuth()) return $redirect;

        $data = TryoutDataStore::read();
        $package = collect($data['packages'] ?? [])->firstWhere('id', $packageId);
        if (!$package) return redirect('/admin/packages')->with('error', 'Paket tidak ditemukan.');

        return view('admin.pdf_generator', compact('package'));
    }

    public function parsePdf(Request $request, $packageId)
    {
        if ($redirect = $this->checkAdminAuth()) return $redirect;

        @set_time_limit(240);
        @ini_set('memory_limit', '512M');

        $request->validate([
            'pdf_file' => 'required|file|mimes:pdf|max:51200',
        ]);

        $file = $request->file('pdf_file');
        $pdfPath = $file->getRealPath();

        $data = TryoutDataStore::read();
        $package = collect($data['packages'] ?? [])->firstWhere('id', $packageId);

        try {
            // 1. Run local structured extraction first (handles 1-col, 2-col, inline options, images)
            $extraction = PdfQuestionExtractor::extract($pdfPath, $packageId);
            $parsedQuestions = $extraction['questions'] ?? [];
            $extractedImages = $extraction['images'] ?? [];
            $rawText = (string) ($extraction['raw_text'] ?? '');
            $isScannedLikely = (bool) ($extraction['is_scanned_likely'] ?? false);

            $usedAiPdf = false;
            $aiError = null;

            // 2. Use Gemini AI Multimodal on PDF whenever API key is configured (crucial for 2-column, 20-50+ questions, formulas, tables, & scans)
            $shouldUseAi = AiQuestionService::hasApiKey()
                && ($request->boolean('use_ai_pdf', true) || empty($parsedQuestions) || $isScannedLikely);

            if ($shouldUseAi) {
                $aiResult = AiQuestionService::extractQuestionsFromPdfWithAi($pdfPath, $rawText, $package['title'] ?? '', $extractedImages);
                if (!empty($aiResult['success']) && !empty($aiResult['questions'])) {
                    $parsedQuestions = $aiResult['questions'];
                    $usedAiPdf = true;

                    $this->assignExtractedImages($parsedQuestions, $extractedImages, true);
                } else {
                    $aiError = $aiResult['error'] ?? null;
                }
            }
        } catch (\Throwable $e) {
            return back()->with('error', 'Terjadi kendala saat memproses berkas PDF (' . $e->getMessage() . '). Pastikan file PDF tidak rusak atau terenkripsi password.');
        }

        if (empty($parsedQuestions)) {
            if ($aiError) {
                return back()->with('error', 'Gagal membaca soal dari PDF (' . $aiError . '). Pastikan file PDF jelas atau coba format Word (.docx).');
            }
            if ($isScannedLikely) {
                return back()->with('error', 'Berkas PDF ini berupa scan gambar (tanpa lapisan teks), sehingga pembacaan lokal tidak bisa mengekstrak teksnya. Silakan isi Gemini API Key di Pengaturan AI agar AI dapat membaca soal dari scan/gambar PDF secara otomatis.');
            }
            return back()->with('error', 'Sistem tidak menemukan pola soal yang terbaca di dalam PDF ini. Pastikan soal bernomor (1., 2., dst) atau aktifkan Gemini API Key pada Pengaturan AI untuk pembacaan format bebas otomatis.');
        }

        // 3. Apply AI/Math Refiner only where needed (skip redundant Gemini calls on already-clean items)
        if ($request->boolean('ai_refine', true)) {
            if ($usedAiPdf) {
                foreach ($parsedQuestions as &$q) {
                    $q = PdfQuestionExtractor::aiRefineQuestion($q);
                }
                unset($q);
            } else {
                $refined = AiQuestionService::refineQuestionsWithAi($parsedQuestions, true);
                $parsedQuestions = $refined['questions'] ?? $parsedQuestions;
            }
        }

        return view('admin.pdf_preview', [
            'package' => $package,
            'extractedQuestions' => $parsedQuestions,
            'extractedImages' => $extractedImages,
            'sourceType' => $usedAiPdf ? 'PDF via AI Gemini' : 'PDF (.pdf)',
        ]);
    }

    public function parseWord(Request $request, $packageId)
    {
        if ($redirect = $this->checkAdminAuth()) return $redirect;

        @set_time_limit(240);
        @ini_set('memory_limit', '512M');

        $request->validate([
            'word_file' => 'required|file|max:51200',
        ]);

        $file = $request->file('word_file');
        $ext = strtolower((string) $file->getClientOriginalExtension());
        if ($ext !== '' && !in_array($ext, ['doc', 'docx', 'rtf', 'odt', 'zip'], true)) {
            return back()->with('error', 'Format berkas tidak didukung. Gunakan file Microsoft Word (.docx atau .doc).');
        }

        $wordPath = $file->getRealPath();

        $data = TryoutDataStore::read();
        $package = collect($data['packages'] ?? [])->firstWhere('id', $packageId);

        try {
            $extraction = DocxQuestionExtractor::extract($wordPath, $packageId);
            $parsedQuestions = $extraction['questions'] ?? [];
            $extractedImages = $extraction['images'] ?? [];
            $rawText = (string) ($extraction['raw_text'] ?? '');
            $imagePaths = array_values(array_filter(array_column($extractedImages, 'path')));

            $usedAiWord = false;
            $aiError = null;
            $hasContent = trim($rawText) !== '' || !empty($imagePaths);

            $localQuestions = $parsedQuestions;
            $needsAiWord = $request->boolean('use_ai_word', false)
                || $this->shouldUseAiForParsedDocument($localQuestions, $rawText, $extractedImages, false);

            if (AiQuestionService::hasApiKey() && $hasContent && $needsAiWord) {
                $aiResult = AiQuestionService::extractQuestionsFromDocumentWithAi(
                    $rawText,
                    $imagePaths,
                    'Word (.' . ($ext ?: 'docx') . ')',
                    $package['title'] ?? ''
                );
                if (!empty($aiResult['success']) && !empty($aiResult['questions'])) {
                    // Preserve exact DOCX XML image mappings from local extraction when available by matching question number
                    $localImgByNum = [];
                    foreach ($localQuestions as $lq) {
                        if (!empty($lq['image'])) {
                            $localImgByNum[(int) ($lq['number'] ?? 0)] = [
                                'url' => $lq['image'],
                                'index' => $lq['image_index'] ?? null,
                            ];
                        }
                    }
                    $parsedQuestions = $aiResult['questions'];
                    $usedAiWord = true;
                    foreach ($parsedQuestions as &$pq) {
                        $qNum = (int) ($pq['number'] ?? 0);
                        if (empty($pq['image']) && $qNum > 0 && isset($localImgByNum[$qNum])) {
                            $pq['image'] = $localImgByNum[$qNum]['url'];
                            $pq['image_index'] = $localImgByNum[$qNum]['index'];
                            $pq['has_diagram'] = true;
                        }
                    }
                    unset($pq);

                    $this->assignExtractedImages($parsedQuestions, $extractedImages, true);
                } else {
                    $aiError = $aiResult['error'] ?? null;
                }
            }
        } catch (\Throwable $e) {
            return back()->with('error', 'Terjadi kendala saat memproses berkas Word (' . $e->getMessage() . '). Pastikan file .doc/.docx valid dan tidak terenkripsi.');
        }

        if (empty($parsedQuestions)) {
            if ($aiError) {
                return back()->with('error', 'Gagal membaca soal dari berkas Word (' . $aiError . '). Pastikan format file .docx / .doc jelas atau coba ekspor ulang ke PDF.');
            }
            if (!empty($imagePaths) && trim($rawText) === '' && !AiQuestionService::hasApiKey()) {
                return back()->with('error', 'Berkas Word ini hanya berisi gambar/screenshot soal tanpa teks. Aktifkan Gemini API Key agar AI dapat membaca soal dari gambar secara otomatis.');
            }
            if (trim($rawText) === '' && empty($imagePaths)) {
                return back()->with('error', 'Tidak ada teks maupun gambar yang berhasil dibaca dari berkas Word ini. Pastikan file .doc/.docx tidak terenkripsi password atau kosong.');
            }
            return back()->with('error', 'Sistem tidak menemukan pola soal yang terbaca di dalam berkas Word ini. Pastikan soal memiliki nomor dan opsi yang jelas.');
        }

        if ($request->boolean('ai_refine', true)) {
            if ($usedAiWord) {
                foreach ($parsedQuestions as &$q) {
                    $q = PdfQuestionExtractor::aiRefineQuestion($q);
                }
                unset($q);
            } else {
                $refined = AiQuestionService::refineQuestionsWithAi($parsedQuestions, true);
                $parsedQuestions = $refined['questions'] ?? $parsedQuestions;
            }
        }

        return view('admin.pdf_preview', [
            'package' => $package,
            'extractedQuestions' => $parsedQuestions,
            'extractedImages' => $extractedImages,
            'sourceType' => $usedAiWord ? 'Word via AI Gemini' : 'Word (.' . ($ext ?: 'docx') . ')',
        ]);
    }

    public function aiRefinePdfQuestions(Request $request, $packageId)
    {
        if ($redirect = $this->checkAdminAuth()) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $questions = $request->input('questions', []);
        $result = AiQuestionService::refineQuestionsWithAi($questions, true);

        return response()->json([
            'success' => true,
            'used_ai' => $result['used_ai'] ?? false,
            'skipped_unnecessary' => $result['skipped_unnecessary'] ?? false,
            'questions' => $result['questions'] ?? [],
            'message' => !empty($result['used_ai'])
                ? 'Berhasil merapikan rumus matematika dan melengkapi pembahasan menggunakan Gemini AI!'
                : (!empty($result['skipped_unnecessary'])
                    ? 'Seluruh soal dan pembahasan sudah rapi — tidak perlu generate ulang AI.'
                    : 'Berhasil merapikan simbol matematika dan struktur pembahasan!'),
        ]);
    }

    /**
     * Decide smartly whether Gemini AI extraction is truly needed for this PDF/Word document,
     * avoiding redundant AI calls on clean structured text documents with zero images/broken math.
     */
    protected function shouldUseAiForParsedDocument(array $localQuestions, string $rawText, array $extractedImages, bool $isScannedLikely = false): bool
    {
        if ($isScannedLikely || empty($localQuestions) || !empty($extractedImages)) {
            return true;
        }

        // Word/PDF tables, broken glyphs, or stacked horizontal fraction rules should go to AI
        if (str_contains($rawText, '|') || preg_match('/[\x{FFFD}\x{E000}-\x{F8FF}]/u', $rawText) || preg_match('/\n\s*[─_—]{3,}\s*\n/u', $rawText)) {
            return true;
        }

        // Verify strict contiguous 1..N numbering with zero gaps or skipped tail numbers
        $localNums = array_values(array_unique(array_filter(array_map(fn($q) => (int) ($q['number'] ?? 0), $localQuestions), fn($n) => $n > 0)));
        if (count($localNums) !== count($localQuestions) || max($localNums ?: [0]) !== count($localQuestions)) {
            return true;
        }

        if (preg_match_all('/(?:^|\n|\s{2,})(?:Soal\s*(?:No\.?\s*)?|No\.?\s*)?(\d{1,3})[\.\)](?:\s*\S)/mu', $rawText, $numMatches)) {
            $rawNums = array_unique(array_map('intval', $numMatches[1] ?? []));
            $validRawNums = array_filter($rawNums, fn($n) => $n >= 1 && $n <= 150);
            if (!empty($validRawNums) && count($localQuestions) < max($validRawNums)) {
                return true;
            }
        }

        foreach ($localQuestions as $lq) {
            $qType = $lq['type'] ?? 'pg';
            $qText = (string) ($lq['text'] ?? '');
            if (($qType === 'pg' || $qType === 'mcma') && count((array) ($lq['options'] ?? [])) < 2) {
                return true;
            }
            if ($qType === 'tf' && preg_match('/(?:setiap\s+pernyataan|pernyataan\s+berikut|benar\s+atau\s+salah\s+untuk)/i', $qText)) {
                return true;
            }
            if ($qType === 'matrix_tf' && count((array) ($lq['statements'] ?? [])) < 2) {
                return true;
            }
            if (AiQuestionService::questionNeedsAiRefinement($lq)) {
                return true;
            }
        }

        return false;
    }

    protected function assignExtractedImages(array &$parsedQuestions, array $extractedImages, bool $usedAi = false): void
    {
        if (empty($extractedImages)) {
            return;
        }

        $assignedUrls = [];

        // Pass 1: Assign exact image_index matched visually by Gemini AI or DOCX XML rels
        foreach ($parsedQuestions as &$pq) {
            if (!empty($pq['image'])) {
                $assignedUrls[$pq['image']] = true;
                continue;
            }
            if (isset($pq['image_index']) && is_numeric($pq['image_index'])) {
                $idx = (int) $pq['image_index'];
                if (isset($extractedImages[$idx])) {
                    $pq['image'] = $extractedImages[$idx]['url'];
                    $assignedUrls[$pq['image']] = true;
                }
            }
        }
        unset($pq);

        // Pass 2: Strictly same-page fallback ONLY when the question genuinely expects a diagram
        // (NEVER steal diagrams from another page, and NEVER override Gemini when has_diagram is false)
        foreach ($parsedQuestions as &$pq) {
            if (!empty($pq['image'])) {
                continue;
            }

            if ($usedAi) {
                $needsVisual = !empty($pq['has_diagram']);
            } else {
                $needsVisual = !empty($pq['has_diagram'])
                    || preg_match('/(?:gambar|grafik|diagram|ilustrasi|diarsir|trapesium|segitiga|menara|lingkaran|denah|desain)/i', (string) ($pq['text'] ?? ''));
            }

            if (!$needsVisual) {
                continue;
            }

            $targetPage = isset($pq['page']) ? (int) $pq['page'] : 1;
            foreach ($extractedImages as $img) {
                if (empty($assignedUrls[$img['url']]) && (int) ($img['page'] ?? 1) === $targetPage) {
                    $pq['image'] = $img['url'];
                    $assignedUrls[$img['url']] = true;
                    break;
                }
            }
        }
        unset($pq);
    }

    public function savePdfQuestions(Request $request, $packageId)
    {
        if ($redirect = $this->checkAdminAuth()) return $redirect;

        @set_time_limit(180);
        @ini_set('memory_limit', '512M');

        $data = TryoutDataStore::read();
        $items = $request->input('questions', []);

        if (empty($items)) {
            return redirect('/admin/packages/' . $packageId . '/questions')->with('error', 'Tidak ada soal yang dipilih untuk disimpan.');
        }

        $existingCount = collect($data['questions'] ?? [])->where('package_id', $packageId)->count();
        $newQuestions = [];

        foreach ($items as $item) {
            $qText = trim((string) ($item['text'] ?? ''));
            if ($qText === '') continue;

            $type = $this->normalizeExcelQuestionType((string) ($item['type'] ?? 'pg'));
            $options = [];
            $statements = [];
            $correct = $item['correct_answer'] ?? 'A';

            if ($type === 'pg' || $type === 'mcma') {
                $options = array_filter([
                    'A' => trim((string) ($item['option_a'] ?? '')),
                    'B' => trim((string) ($item['option_b'] ?? '')),
                    'C' => trim((string) ($item['option_c'] ?? '')),
                    'D' => trim((string) ($item['option_d'] ?? '')),
                    'E' => trim((string) ($item['option_e'] ?? '')),
                ], fn($v) => $v !== '');

                if ($type === 'mcma') {
                    if (is_string($correct)) {
                        $rawStr = trim($correct);
                        if (preg_match('/^[A-Ea-e]{2,5}$/', $rawStr)) {
                            $correct = str_split(strtoupper($rawStr));
                        } else {
                            $parts = preg_split('/\s*(?:,|;|&|\bdan\b)\s*/i', strtoupper($rawStr)) ?: [];
                            $correct = array_values(array_filter(array_map(fn($v) => preg_match('/^([A-E])/', trim($v), $m) ? $m[1] : '', $parts)));
                        }
                    } elseif (is_array($correct)) {
                        $correct = array_values(array_filter(array_map(fn($v) => strtoupper(trim((string) $v)), $correct)));
                    }
                    if (empty($correct)) {
                        $correct = ['A'];
                    }
                } else {
                    $single = is_array($correct) ? (string) ($correct[0] ?? 'A') : (string) $correct;
                    $correct = preg_match('/^([A-Ea-e])/', trim($single), $m) ? strtoupper($m[1]) : 'A';
                }
            } elseif ($type === 'tf') {
                $options = [
                    'Benar' => 'Benar (True)',
                    'Salah' => 'Salah (False)',
                ];
                $rawTf = strtolower(trim((string) (is_array($correct) ? ($correct[0] ?? 'Benar') : $correct)));
                $correct = (in_array($rawTf, ['salah', 's', 'false', 'tidak', '0'], true) || str_contains($rawTf, 'salah')) ? 'Salah' : 'Benar';
            } elseif ($type === 'matrix_tf') {
                $rawStatements = (array) ($item['matrix_statements'] ?? []);
                $rawMatrixAns = (array) ($item['correct_matrix'] ?? []);
                $correct = [];
                foreach ($rawStatements as $origIdx => $st) {
                    $cleanSt = trim((string) $st);
                    if ($cleanSt !== '') {
                        $newIdx = count($statements);
                        $statements[] = $cleanSt;
                        $val = $rawMatrixAns[$origIdx] ?? ($rawMatrixAns[$newIdx] ?? 'Benar');
                        $correct[(string) $newIdx] = (strcasecmp(trim((string) $val), 'Salah') === 0) ? 'Salah' : 'Benar';
                    }
                }
                $options = $statements;
            }

            $image = !empty($item['image']) ? trim($item['image']) : null;

            $qRecord = [
                'id' => uniqid('q_pdf_'),
                'package_id' => $packageId,
                'type' => $type,
                'number' => $existingCount + count($newQuestions) + 1,
                'text' => $qText,
                'image' => $image,
                'options' => $options,
                'correct_answer' => $correct,
                'explanation' => trim((string) ($item['explanation'] ?? 'Pembahasan dari ekstraksi PDF.')),
                'created_at' => date('Y-m-d H:i:s'),
            ];
            if (!empty($statements)) {
                $qRecord['statements'] = $statements;
            }
            $newQuestions[] = $qRecord;
        }

        $data['questions'] = array_merge($data['questions'] ?? [], $newQuestions);
        TryoutDataStore::write($data);

        return redirect('/admin/packages/' . $packageId . '/questions')
            ->with('success', 'Berhasil menyimpan ' . count($newQuestions) . ' butir soal hasil ekstraksi PDF beserta ilustrasi gambar!');
    }

    protected function extractQuestionsFromText(string $text, string $packageId): array
    {
        $lines = preg_split('/\r?\n/', $text);
        $questions = [];

        $currentQ = null;
        $currentSection = 'text';

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '') continue;

            // Detect Question start: "1. ", "1) ", "Soal 1: "
            if (preg_match('/^(?:Soal\s*)?(\d+)[\.\)]\s*(.*)$/i', $trimmed, $m)) {
                if ($currentQ && !empty($currentQ['text'])) {
                    $questions[] = $this->finalizeExtractedQuestion($currentQ, $packageId);
                }
                $currentQ = [
                    'number' => (int) $m[1],
                    'text' => $m[2],
                    'options' => [],
                    'correct_answer' => 'A',
                    'explanation' => '',
                    'type' => 'pg',
                ];
                $currentSection = 'text';
                continue;
            }

            if (!$currentQ) continue;

            // Detect Options: A. / B. / C. / D. / E.
            if (preg_match('/^([A-Ea-e])[\.\)]\s*(.*)$/', $trimmed, $optMatch)) {
                $letter = strtoupper($optMatch[1]);
                $currentQ['options'][$letter] = $optMatch[2];
                $currentSection = 'option_' . $letter;
                continue;
            }

            // Detect True/False statement
            if (preg_match('/^(?:Pernyataan|Klaim|Benar\/Salah):/i', $trimmed)) {
                $currentQ['type'] = 'tf';
            }

            // Detect Kunci Jawaban
            if (preg_match('/^(?:Kunci|Jawaban|Kunci Jawaban)[\s\:\=]+([A-Ea-e\,]+|Benar|Salah)/i', $trimmed, $keyMatch)) {
                $rawK = trim($keyMatch[1]);
                if (stripos($rawK, ',') !== false) {
                    $currentQ['type'] = 'mcma';
                    $currentQ['correct_answer'] = array_map('trim', explode(',', strtoupper($rawK)));
                } else {
                    $currentQ['correct_answer'] = strtoupper($rawK);
                }
                continue;
            }

            // Detect Pembahasan
            if (preg_match('/^(?:Pembahasan|Penjelasan)[\s\:\=]+(.*)$/i', $trimmed, $expMatch)) {
                $currentQ['explanation'] = $expMatch[1];
                $currentSection = 'explanation';
                continue;
            }

            // Append multiline text
            if ($currentSection === 'text') {
                $currentQ['text'] .= ' ' . $trimmed;
            } elseif (str_starts_with($currentSection, 'option_')) {
                $let = substr($currentSection, 7);
                $currentQ['options'][$let] .= ' ' . $trimmed;
            } elseif ($currentSection === 'explanation') {
                $currentQ['explanation'] .= ' ' . $trimmed;
            }
        }

        if ($currentQ && !empty($currentQ['text'])) {
            $questions[] = $this->finalizeExtractedQuestion($currentQ, $packageId);
        }

        return $questions;
    }

    protected function finalizeExtractedQuestion(array $q, string $packageId): array
    {
        $hasOptions = !empty($q['options']);
        $type = $q['type'] ?? ($hasOptions ? 'pg' : 'tf');

        if ($type === 'tf') {
            $options = ['Benar' => 'Benar (True)', 'Salah' => 'Salah (False)'];
            $key = $q['correct_answer'] ?: 'Benar';
        } else {
            $options = $q['options'];
            $key = $q['correct_answer'] ?: 'A';
        }

        return [
            'number' => $q['number'],
            'type' => $type,
            'text' => trim($q['text']),
            'options' => $options,
            'correct_answer' => $key,
            'explanation' => trim($q['explanation']) ?: 'Pembahasan hasil ekstraksi berkas PDF.',
        ];
    }

    // --- VERIFIKASI PEMBAYARAN ---
    public function orders(Request $request)
    {
        if ($redirect = $this->checkAdminAuth()) return $redirect;

        $data = TryoutDataStore::read();
        $statusFilter = $request->query('status', 'all');

        $orders = collect($data['orders'] ?? []);
        if ($statusFilter !== 'all') {
            $orders = $orders->where('status', $statusFilter);
        }
        $orders = $orders->sortByDesc('created_at')->values();

        return view('admin.orders', compact('orders', 'statusFilter'));
    }

    public function approveOrder($orderId)
    {
        if ($redirect = $this->checkAdminAuth()) return $redirect;

        $data = TryoutDataStore::read();
        $found = false;

        foreach ($data['orders'] as &$ord) {
            if ($ord['id'] === $orderId) {
                $ord['status'] = 'approved';
                $ord['approved_at'] = date('Y-m-d H:i:s');
                $found = true;
                break;
            }
        }
        unset($ord);

        if (!$found) return back()->with('error', 'Transaksi tidak ditemukan.');

        TryoutDataStore::write($data);
        return back()->with('success', 'Pembayaran disetujui! Akses paket try out untuk siswa telah diaktifkan.');
    }

    public function rejectOrder($orderId)
    {
        if ($redirect = $this->checkAdminAuth()) return $redirect;

        $data = TryoutDataStore::read();
        foreach ($data['orders'] as &$ord) {
            if ($ord['id'] === $orderId) {
                $ord['status'] = 'rejected';
                break;
            }
        }
        unset($ord);

        TryoutDataStore::write($data);
        return back()->with('success', 'Transaksi telah ditolak.');
    }

    // --- KELOLA METODE & REKENING PEMBAYARAN ---
    public function paymentSettings()
    {
        if ($redirect = $this->checkAdminAuth()) return $redirect;

        $data = TryoutDataStore::read();
        $settings = $data['payment_settings'] ?? TryoutDataStore::defaultPaymentSettings();

        return view('admin.payment_settings', compact('settings'));
    }

    public function updatePaymentSettings(Request $request)
    {
        if ($redirect = $this->checkAdminAuth()) return $redirect;

        $data = TryoutDataStore::read();
        $currentSettings = $data['payment_settings'] ?? TryoutDataStore::defaultPaymentSettings();

        // 1. Process Bank Accounts
        $bankNames = $request->input('bank_name', []);
        $accNumbers = $request->input('account_number', []);
        $accHolders = $request->input('account_holder', []);
        $bankActive = $request->input('bank_active', []);

        $banks = [];
        foreach ($bankNames as $i => $name) {
            $nameTrim = trim((string) $name);
            if ($nameTrim === '') continue;
            $banks[] = [
                'id' => 'bank_' . ($i + 1),
                'bank_name' => $nameTrim,
                'account_number' => trim((string) ($accNumbers[$i] ?? '')),
                'account_holder' => trim((string) ($accHolders[$i] ?? '')),
                'is_active' => isset($bankActive[$i]),
            ];
        }

        // 2. Process E-Wallets (GoPay, ShopeePay, DANA, OVO, dll)
        $ewalletProviders = $request->input('ewallet_provider', []);
        $ewalletPhones = $request->input('ewallet_phone', []);
        $ewalletHolders = $request->input('ewallet_holder', []);
        $ewalletActive = $request->input('ewallet_active', []);

        $ewallets = [];
        foreach ($ewalletProviders as $i => $provider) {
            $providerTrim = trim((string) $provider);
            if ($providerTrim === '') continue;
            $ewallets[] = [
                'id' => 'ewallet_' . ($i + 1),
                'provider' => $providerTrim,
                'phone_number' => trim((string) ($ewalletPhones[$i] ?? '')),
                'account_holder' => trim((string) ($ewalletHolders[$i] ?? '')),
                'is_active' => isset($ewalletActive[$i]),
            ];
        }

        // 3. Process QRIS (Foto QRIS, Merchant Name, Notes)
        $qrisImage = $currentSettings['qris']['image_url'] ?? null;
        if ($request->hasFile('qris_image')) {
            $file = $request->file('qris_image');
            $filename = 'qris_' . time() . '.' . $file->getClientOriginalExtension();
            $file->move(public_path('uploads/qris'), $filename);
            $qrisImage = '/uploads/qris/' . $filename;
        }

        $qris = [
            'enabled' => $request->has('qris_enabled'),
            'image_url' => $qrisImage,
            'merchant_name' => trim((string) $request->input('qris_merchant_name', 'BIMBEL CEMERLANG QRIS')),
            'notes' => trim((string) $request->input('qris_notes', '')),
        ];

        $instructions = trim((string) $request->input('instructions', ''));

        $data['payment_settings'] = [
            'bank_accounts' => $banks,
            'ewallets' => $ewallets,
            'qris' => $qris,
            'instructions' => $instructions,
        ];

        TryoutDataStore::write($data);

        return redirect('/admin/payment-settings')->with('success', 'Pengaturan rekening, e-wallet, dan QRIS pembayaran berhasil disimpan!');
    }

    // --- WEBCAM PROCTORING MONITORING ---
    public function proctoring()
    {
        if ($redirect = $this->checkAdminAuth()) return $redirect;

        $data = TryoutDataStore::read();

        $activeSessions = collect($data['exam_sessions'] ?? [])
            ->where('status', 'in_progress')
            ->values();

        $proctorings = collect($data['active_proctorings'] ?? [])->values();
        $violations = collect($data['violation_logs'] ?? [])->sortByDesc('timestamp')->take(60)->values();

        return view('admin.proctoring', compact('activeSessions', 'proctorings', 'violations'));
    }

    public function pollProctoring()
    {
        $data = TryoutDataStore::read();
        $proctorings = collect($data['active_proctorings'] ?? [])->values();
        $violations = collect($data['violation_logs'] ?? [])->sortByDesc('timestamp')->take(30)->values();

        return response()->json([
            'proctorings' => $proctorings,
            'violations' => $violations,
            'timestamp' => date('H:i:s'),
        ]);
    }

    // --- REKAPITULASI & LAPORAN NILAI ---
    public function reports(Request $request)
    {
        if ($redirect = $this->checkAdminAuth()) return $redirect;

        $data = TryoutDataStore::read();
        $packageFilter = $request->query('package_id', 'all');

        $packages = collect($data['packages'] ?? [])->values();
        $sessions = collect($data['exam_sessions'] ?? [])
            ->whereIn('status', ['submitted', 'blocked']);

        if ($packageFilter !== 'all') {
            $sessions = $sessions->where('package_id', $packageFilter);
        }
        $sessions = $sessions->sortByDesc('finished_at')->values();

        // Compute score chart statistics
        $scores = $sessions->map(fn($s) => (float) ($s['score'] ?? 0));
        $passedCount = $sessions->filter(fn($s) => !empty($s['is_passed']))->count();
        $failedCount = $sessions->count() - $passedCount;

        $distributionBuckets = [
            '< 400' => 0,
            '400 - 549' => 0,
            '550 - 649' => 0,
            '650 - 749' => 0,
            '750 - 1000' => 0,
        ];
        foreach ($scores as $sc) {
            if ($sc < 400) {
                $distributionBuckets['< 400']++;
            } elseif ($sc < 550) {
                $distributionBuckets['400 - 549']++;
            } elseif ($sc < 650) {
                $distributionBuckets['550 - 649']++;
            } elseif ($sc < 750) {
                $distributionBuckets['650 - 749']++;
            } else {
                $distributionBuckets['750 - 1000']++;
            }
        }

        $reportStats = [
            'count' => $sessions->count(),
            'avg_score' => $scores->count() > 0 ? round($scores->avg(), 1) : 0,
            'max_score' => $scores->count() > 0 ? round($scores->max(), 1) : 0,
            'min_score' => $scores->count() > 0 ? round($scores->min(), 1) : 0,
            'pass_rate' => $sessions->count() > 0 ? round(($passedCount / $sessions->count()) * 100, 1) : 0,
            'passed_count' => $passedCount,
            'failed_count' => $failedCount,
            'dist_labels' => array_keys($distributionBuckets),
            'dist_values' => array_values($distributionBuckets),
        ];

        return view('admin.reports', compact('packages', 'sessions', 'packageFilter', 'reportStats'));
    }

    public function exportReportsExcel(Request $request)
    {
        if ($redirect = $this->checkAdminAuth()) return $redirect;

        $data = TryoutDataStore::read();
        $packageFilter = $request->query('package_id', 'all');

        $sessions = collect($data['exam_sessions'] ?? [])
            ->whereIn('status', ['submitted', 'blocked']);

        if ($packageFilter !== 'all') {
            $sessions = $sessions->where('package_id', $packageFilter);
        }
        $sessions = $sessions->sortByDesc('finished_at')->values();

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Rekap Nilai');

        $headers = [
            'A1' => 'No',
            'B1' => 'Nama Siswa',
            'C1' => 'Email',
            'D1' => 'Paket Try Out',
            'E1' => 'Total Soal',
            'F1' => 'Benar',
            'G1' => 'Salah',
            'H1' => 'Kosong',
            'I1' => 'Skor Total',
            'J1' => 'Passing Grade',
            'K1' => 'Status Kelulusan',
            'L1' => 'Pelanggaran',
            'M1' => 'Waktu Selesai',
        ];

        foreach ($headers as $cell => $val) {
            $sheet->setCellValue($cell, $val);
            $sheet->getStyle($cell)->getFont()->setBold(true);
        }

        $rowIdx = 2;
        foreach ($sessions as $i => $s) {
            $sheet->setCellValue('A' . $rowIdx, $i + 1);
            $sheet->setCellValue('B' . $rowIdx, $s['student_name'] ?? '-');
            $sheet->setCellValue('C' . $rowIdx, $s['student_email'] ?? '-');
            $sheet->setCellValue('D' . $rowIdx, $s['package_title'] ?? '-');
            $sheet->setCellValue('E' . $rowIdx, $s['total_questions'] ?? 0);
            $sheet->setCellValue('F' . $rowIdx, $s['correct_count'] ?? 0);
            $sheet->setCellValue('G' . $rowIdx, $s['wrong_count'] ?? 0);
            $sheet->setCellValue('H' . $rowIdx, $s['empty_count'] ?? 0);
            $sheet->setCellValue('I' . $rowIdx, $s['score'] ?? 0);
            $sheet->setCellValue('J' . $rowIdx, ($s['passing_grade'] ?? 70) . '%');
            $sheet->setCellValue('K' . $rowIdx, !empty($s['is_passed']) ? 'LULUS' : 'BELUM LULUS');
            $sheet->setCellValue('L' . $rowIdx, $s['violation_count'] ?? 0);
            $sheet->setCellValue('M' . $rowIdx, $s['finished_at'] ?? '-');
            $rowIdx++;
        }

        foreach (range('A', 'M') as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }

        $writer = new Xlsx($spreadsheet);
        $filename = 'rekap_nilai_cemerlang_' . date('Ymd_His') . '.xlsx';

        return response()->streamDownload(function () use ($writer) {
            $writer->save('php://output');
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    public function exportReportsCsv(Request $request)
    {
        if ($redirect = $this->checkAdminAuth()) return $redirect;

        $data = TryoutDataStore::read();
        $packageFilter = $request->query('package_id', 'all');

        $sessions = collect($data['exam_sessions'] ?? [])
            ->whereIn('status', ['submitted', 'blocked']);

        if ($packageFilter !== 'all') {
            $sessions = $sessions->where('package_id', $packageFilter);
        }
        $sessions = $sessions->sortByDesc('finished_at')->values();

        $filename = 'rekap_nilai_cemerlang_' . date('Ymd_His') . '.csv';
        $columns = ['No', 'Nama Siswa', 'Email', 'Paket Try Out', 'Total Soal', 'Benar', 'Salah', 'Kosong', 'Skor', 'Passing Grade', 'Status Kelulusan', 'Pelanggaran', 'Waktu Selesai'];

        $headers = [
            "Content-type"        => "text/csv; charset=UTF-8",
            "Content-Disposition" => "attachment; filename=$filename",
        ];

        $callback = function () use ($columns, $sessions) {
            $file = fopen('php://output', 'w');
            fprintf($file, chr(0xEF).chr(0xBB).chr(0xBF));
            fputcsv($file, $columns);
            foreach ($sessions as $i => $s) {
                fputcsv($file, [
                    $i + 1,
                    $s['student_name'] ?? '-',
                    $s['student_email'] ?? '-',
                    $s['package_title'] ?? '-',
                    $s['total_questions'] ?? 0,
                    $s['correct_count'] ?? 0,
                    $s['wrong_count'] ?? 0,
                    $s['empty_count'] ?? 0,
                    $s['score'] ?? 0,
                    ($s['passing_grade'] ?? 70) . '%',
                    !empty($s['is_passed']) ? 'LULUS' : 'BELUM LULUS',
                    $s['violation_count'] ?? 0,
                    $s['finished_at'] ?? '-',
                ]);
            }
            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }

    // --- MANAJEMEN AKUN & PENGGUNA TERDAFTAR ---
    public function users(Request $request)
    {
        if ($redirect = $this->checkAdminAuth()) return $redirect;

        $data = TryoutDataStore::read();
        $q = strtolower(trim($request->query('q', '')));
        $roleFilter = $request->query('role', 'all');
        $statusFilter = $request->query('status', 'all');

        $allUsers = collect($data['users'] ?? []);
        $orders = collect($data['orders'] ?? []);
        $sessions = collect($data['exam_sessions'] ?? []);

        // Stats
        $totalUsers = $allUsers->count();
        $totalStudents = $allUsers->where('role', 'student')->count();
        $totalAdmins = $allUsers->where('role', 'admin')->count();
        $activeStudents = $allUsers->where('role', 'student')->filter(fn($u) => ($u['status'] ?? 'active') === 'active')->count();

        // Filter
        $filtered = $allUsers;
        if ($roleFilter !== 'all') {
            $filtered = $filtered->where('role', $roleFilter);
        }
        if ($statusFilter !== 'all') {
            $filtered = $filtered->filter(fn($u) => ($u['status'] ?? 'active') === $statusFilter);
        }
        if ($q !== '') {
            $filtered = $filtered->filter(function ($u) use ($q) {
                return str_contains(strtolower($u['name'] ?? ''), $q)
                    || str_contains(strtolower($u['email'] ?? ''), $q)
                    || str_contains(strtolower($u['username'] ?? ''), $q)
                    || str_contains(strtolower($u['phone'] ?? ''), $q)
                    || str_contains(strtolower($u['school'] ?? ''), $q);
            });
        }

        // Map activity counts
        $users = $filtered->map(function ($u) use ($orders, $sessions) {
            $uid = $u['id'];
            $u['enrolled_count'] = $orders->where('student_id', $uid)->where('status', 'approved')->count();
            $u['exams_count'] = $sessions->where('student_id', $uid)->where('status', 'submitted')->count();
            return $u;
        })->values();

        return view('admin.users', compact(
            'users',
            'totalUsers',
            'totalStudents',
            'totalAdmins',
            'activeStudents',
            'q',
            'roleFilter',
            'statusFilter'
        ));
    }

    public function storeUser(Request $request)
    {
        if ($redirect = $this->checkAdminAuth()) return $redirect;

        $request->validate([
            'name' => 'required|string|max:120',
            'email' => 'required|email|max:120',
            'phone' => 'required|string|max:20',
            'role' => 'required|in:student,admin',
            'student_type' => 'nullable|in:umum,bimbel',
            'password' => 'required|string|min:4',
            'school' => 'nullable|string|max:120',
        ]);

        $data = TryoutDataStore::read();
        $email = strtolower(trim($request->input('email')));

        $exists = collect($data['users'] ?? [])->first(function ($u) use ($email) {
            return strtolower($u['email'] ?? '') === $email;
        });

        if ($exists) {
            return back()->with('error', 'Email ' . $email . ' sudah digunakan oleh akun lain.')->withInput();
        }

        $role = $request->input('role');
        $id = uniqid($role === 'admin' ? 'usr_admin_' : 'usr_student_');
        $username = explode('@', $email)[0];

        $studentType = ($role === 'student') ? ($request->input('student_type') ?: 'umum') : null;

        $newUser = [
            'id' => $id,
            'username' => $username,
            'name' => trim($request->input('name')),
            'email' => $email,
            'phone' => trim($request->input('phone')),
            'school' => trim($request->input('school') ?: '-'),
            'role' => $role,
            'student_type' => $studentType,
            'password' => trim($request->input('password')),
            'status' => 'active',
            'created_at' => date('Y-m-d H:i:s'),
        ];

        // If creating a bimbel student, auto enroll in all packages
        if ($role === 'student' && $studentType === 'bimbel') {
            $now = date('Y-m-d H:i:s');
            foreach ($data['packages'] ?? [] as $pkg) {
                $data['orders'][] = [
                    'id' => 'TRX-BIMBEL-' . strtoupper(substr(md5($id . $pkg['id'] . time()), 0, 8)),
                    'student_id' => $id,
                    'student_name' => $newUser['name'],
                    'student_email' => $email,
                    'package_id' => $pkg['id'],
                    'package_title' => $pkg['title'],
                    'amount' => 0,
                    'payment_method' => 'Hak Akses Admin (Siswa Bimbel)',
                    'payment_proof' => null,
                    'status' => 'approved',
                    'created_at' => $now,
                    'approved_at' => $now,
                ];
            }
        }

        $data['users'][] = $newUser;
        TryoutDataStore::write($data);

        return redirect('/admin/users')->with('success', 'Akun ' . $newUser['name'] . ' (' . ($role === 'admin' ? 'Administrator' : 'Siswa') . ') berhasil ditambahkan!');
    }

    public function updateUser(Request $request, $id)
    {
        if ($redirect = $this->checkAdminAuth()) return $redirect;

        $request->validate([
            'name' => 'required|string|max:120',
            'email' => 'required|email|max:120',
            'phone' => 'required|string|max:20',
            'role' => 'required|in:student,admin',
            'status' => 'required|in:active,suspended',
            'student_type' => 'nullable|in:umum,bimbel',
            'school' => 'nullable|string|max:120',
            'password' => 'nullable|string|min:4',
        ]);

        $data = TryoutDataStore::read();
        $userIndex = null;
        foreach ($data['users'] as $idx => $u) {
            if ($u['id'] === $id) {
                $userIndex = $idx;
                break;
            }
        }

        if ($userIndex === null) {
            return redirect('/admin/users')->with('error', 'Akun pengguna tidak ditemukan.');
        }

        // Email uniqueness check
        $email = strtolower(trim($request->input('email')));
        $emailTaken = collect($data['users'])->contains(function ($u, $idx) use ($email, $userIndex) {
            return $idx !== $userIndex && strtolower($u['email'] ?? '') === $email;
        });

        if ($emailTaken) {
            return back()->with('error', 'Email ' . $email . ' sudah digunakan oleh pengguna lain.')->withInput();
        }

        $newName = trim($request->input('name'));
        $data['users'][$userIndex]['name'] = $newName;
        $data['users'][$userIndex]['email'] = $email;
        $data['users'][$userIndex]['phone'] = trim($request->input('phone'));
        $data['users'][$userIndex]['role'] = $request->input('role');
        $data['users'][$userIndex]['status'] = $request->input('status');
        $data['users'][$userIndex]['school'] = trim($request->input('school') ?: '-');

        if ($request->input('role') === 'student') {
            $prevType = $data['users'][$userIndex]['student_type'] ?? 'umum';
            $newType = $request->input('student_type') ?: 'umum';
            $data['users'][$userIndex]['student_type'] = $newType;

            // If upgraded to bimbel, auto enroll in all packages for free
            if ($newType === 'bimbel' && $prevType !== 'bimbel') {
                $now = date('Y-m-d H:i:s');
                foreach ($data['packages'] ?? [] as $pkg) {
                    $hasOrd = collect($data['orders'] ?? [])->contains(fn($o) => $o['student_id'] === $id && $o['package_id'] === $pkg['id'] && $o['status'] === 'approved');
                    if (!$hasOrd) {
                        $data['orders'][] = [
                            'id' => 'TRX-BIMBEL-' . strtoupper(substr(md5($id . $pkg['id'] . time()), 0, 8)),
                            'student_id' => $id,
                            'student_name' => $newName,
                            'student_email' => $email,
                            'package_id' => $pkg['id'],
                            'package_title' => $pkg['title'],
                            'amount' => 0,
                            'payment_method' => 'Hak Akses Admin (Siswa Bimbel)',
                            'payment_proof' => null,
                            'status' => 'approved',
                            'created_at' => $now,
                            'approved_at' => $now,
                        ];
                    }
                }
            }
        }

        if ($request->filled('password')) {
            $data['users'][$userIndex]['password'] = trim($request->input('password'));
        }

        // Update related orders and exam sessions
        foreach ($data['orders'] ?? [] as &$ord) {
            if (($ord['student_id'] ?? '') === $id) {
                $ord['student_name'] = $newName;
                $ord['student_email'] = $email;
            }
        }
        foreach ($data['exam_sessions'] ?? [] as &$sess) {
            if (($sess['student_id'] ?? '') === $id) {
                $sess['student_name'] = $newName;
                $sess['student_email'] = $email;
            }
        }

        TryoutDataStore::write($data);

        if ($id === session('admin_id')) {
            session([
                'admin_name' => $newName,
                'admin_username' => $data['users'][$userIndex]['username'] ?? explode('@', $email)[0],
                'admin_email' => $email,
            ]);
        }

        return redirect('/admin/users')->with('success', 'Data akun ' . $newName . ' berhasil diperbarui.');
    }

    public function toggleUserStatus($id)
    {
        if ($redirect = $this->checkAdminAuth()) return $redirect;

        if (session('admin_id') === $id) {
            return back()->with('error', 'Anda tidak dapat menonaktifkan akun Administrator Anda sendiri.');
        }

        $data = TryoutDataStore::read();
        $targetUser = null;

        foreach ($data['users'] as &$u) {
            if ($u['id'] === $id) {
                $currentStatus = $u['status'] ?? 'active';
                $u['status'] = ($currentStatus === 'active') ? 'suspended' : 'active';
                $targetUser = $u;
                break;
            }
        }
        unset($u);

        if (!$targetUser) {
            return back()->with('error', 'Akun tidak ditemukan.');
        }

        TryoutDataStore::write($data);

        $statusLabel = ($targetUser['status'] === 'active') ? 'diaktifkan kembali' : 'ditangguhkan / dinonaktifkan';
        return back()->with('success', 'Akun ' . $targetUser['name'] . ' berhasil ' . $statusLabel . '.');
    }

    public function resetUserPassword(Request $request, $id)
    {
        if ($redirect = $this->checkAdminAuth()) return $redirect;

        $request->validate([
            'password' => 'required|string|min:4',
        ]);

        $data = TryoutDataStore::read();
        $targetName = null;

        foreach ($data['users'] as &$u) {
            if ($u['id'] === $id) {
                $u['password'] = trim($request->input('password'));
                $targetName = $u['name'];
                break;
            }
        }
        unset($u);

        if (!$targetName) {
            return back()->with('error', 'Akun tidak ditemukan.');
        }

        TryoutDataStore::write($data);

        return back()->with('success', 'Password untuk akun ' . $targetName . ' berhasil direset.');
    }

    public function deleteUser($id)
    {
        if ($redirect = $this->checkAdminAuth()) return $redirect;

        if (session('admin_id') === $id) {
            return back()->with('error', 'Anda tidak dapat menghapus akun Administrator Anda sendiri yang sedang aktif.');
        }

        $data = TryoutDataStore::read();
        $initialCount = count($data['users'] ?? []);
        $data['users'] = array_values(array_filter($data['users'] ?? [], fn($u) => $u['id'] !== $id));

        if (count($data['users']) === $initialCount) {
            return back()->with('error', 'Akun tidak ditemukan atau sudah terhapus.');
        }

        TryoutDataStore::write($data);

        return redirect('/admin/users')->with('success', 'Akun pengguna berhasil dihapus dari sistem.');
    }

    // --- PROFIL & PENGATURAN KREDENSIAL ADMIN (GMAIL & PASSWORD) ---
    public function profile()
    {
        if ($redirect = $this->checkAdminAuth()) return $redirect;

        $data = TryoutDataStore::read();
        $adminId = session('admin_id');
        $admin = collect($data['users'] ?? [])->firstWhere('id', $adminId);

        if (!$admin) {
            $admin = collect($data['users'] ?? [])->firstWhere('role', 'admin') ?? [
                'id' => 'usr_admin',
                'name' => 'Administrator Bimbel Cemerlang',
                'username' => 'admin',
                'email' => 'admin@cemerlang.com',
                'phone' => '081299998888',
                'role' => 'admin',
                'status' => 'active',
                'created_at' => date('Y-m-d H:i:s'),
            ];
        }

        return view('admin.profile', compact('admin'));
    }

    public function updateProfile(Request $request)
    {
        if ($redirect = $this->checkAdminAuth()) return $redirect;

        $request->validate([
            'name' => 'required|string|max:120',
            'email' => 'required|email|max:120',
            'username' => 'required|string|max:60',
            'phone' => 'nullable|string|max:25',
            'current_password' => 'nullable|string',
            'new_password' => 'nullable|string|min:4|confirmed',
        ]);

        $adminId = session('admin_id');
        $data = TryoutDataStore::read();

        $adminIndex = null;
        foreach ($data['users'] as $idx => $u) {
            if ($u['id'] === $adminId || (($u['role'] ?? '') === 'admin' && ($u['username'] ?? '') === session('admin_username'))) {
                $adminIndex = $idx;
                $adminId = $u['id'];
                break;
            }
        }

        if ($adminIndex === null) {
            return back()->with('error', 'Akun Administrator tidak ditemukan.');
        }

        $newEmail = strtolower(trim($request->input('email')));
        $newUsername = strtolower(trim($request->input('username')));

        // Check email uniqueness across all other accounts
        $emailTaken = collect($data['users'])->contains(function ($u, $idx) use ($newEmail, $adminIndex) {
            return $idx !== $adminIndex && strtolower($u['email'] ?? '') === $newEmail;
        });

        if ($emailTaken) {
            return back()->with('error', 'Alamat email / Gmail ' . $newEmail . ' sudah dipakai oleh akun lain.')->withInput();
        }

        // If new password requested
        if ($request->filled('new_password')) {
            $currentSavedPassword = $data['users'][$adminIndex]['password'] ?? '';
            if (!empty($currentSavedPassword) && $request->filled('current_password')) {
                if ($request->input('current_password') !== $currentSavedPassword) {
                    return back()->with('error', 'Kata sandi saat ini tidak cocok. Silakan coba lagi.')->withInput();
                }
            }
            $data['users'][$adminIndex]['password'] = trim($request->input('new_password'));
        }

        $data['users'][$adminIndex]['name'] = trim($request->input('name'));
        $data['users'][$adminIndex]['email'] = $newEmail;
        $data['users'][$adminIndex]['username'] = $newUsername;
        $data['users'][$adminIndex]['phone'] = trim($request->input('phone') ?: '-');

        TryoutDataStore::write($data);

        // Update session credentials immediately
        session([
            'admin_id' => $data['users'][$adminIndex]['id'],
            'admin_name' => $data['users'][$adminIndex]['name'],
            'admin_username' => $data['users'][$adminIndex]['username'],
            'admin_email' => $data['users'][$adminIndex]['email'],
        ]);

        return redirect('/admin/profile')->with('success', 'Profil dan kredensial akun Gmail & kata sandi Administrator berhasil diperbarui!');
    }

    // --- KELOLA TOKEN KHUSUS SISWA BIMBEL ---
    public function tokens(Request $request)
    {
        if ($redirect = $this->checkAdminAuth()) return $redirect;

        $data = TryoutDataStore::read();
        $tokens = collect($data['bimbel_tokens'] ?? [])->sortByDesc('created_at')->values();

        $totalTokens = $tokens->count();
        $activeTokens = $tokens->where('is_active', true)->count();
        $totalClaims = $tokens->sum('used_count');

        $users = collect($data['users'] ?? [])->where('role', 'student');
        $bimbelStudentsCount = $users->where('student_type', 'bimbel')->count();

        return view('admin.tokens', compact('tokens', 'totalTokens', 'activeTokens', 'totalClaims', 'bimbelStudentsCount'));
    }

    public function storeToken(Request $request)
    {
        if ($redirect = $this->checkAdminAuth()) return $redirect;

        $request->validate([
            'code' => 'nullable|string|max:40',
            'label' => 'nullable|string|max:120',
            'max_uses' => 'nullable|integer|min:0',
            'expires_at' => 'nullable|date',
            'notes' => 'nullable|string|max:255',
        ]);

        $data = TryoutDataStore::read();
        $tokens = $data['bimbel_tokens'] ?? [];

        $code = strtoupper(trim((string) $request->input('code')));
        if ($code === '') {
            $code = \App\Services\BimbelTokenService::generateCode('BIMBEL');
        }

        // Check code uniqueness
        $exists = collect($tokens)->contains(fn($t) => strtoupper($t['code']) === $code);
        if ($exists) {
            return back()->with('error', 'Kode token ' . $code . ' sudah ada. Gunakan kode lain.')->withInput();
        }

        $label = trim((string) $request->input('label'));
        if ($label === '') {
            $label = trim((string) $request->input('notes')) ?: 'Token Siswa Bimbel';
        }

        $newToken = [
            'id' => uniqid('tok_'),
            'code' => $code,
            'label' => $label,
            'max_uses' => (int) ($request->input('max_uses') ?? 0),
            'used_count' => 0,
            'expires_at' => $request->input('expires_at') ?: null,
            'notes' => trim((string) ($request->input('notes') ?? '')),
            'is_active' => true,
            'claimed_users' => [],
            'created_at' => date('Y-m-d H:i:s'),
        ];

        $tokens[] = $newToken;
        $data['bimbel_tokens'] = $tokens;
        TryoutDataStore::write($data);

        return redirect('/admin/tokens')->with('success', 'Token Bimbel baru [' . $code . '] berhasil dibuat!');
    }

    public function toggleTokenStatus($id)
    {
        if ($redirect = $this->checkAdminAuth()) return $redirect;

        $data = TryoutDataStore::read();
        $tokens = $data['bimbel_tokens'] ?? [];
        $found = false;

        foreach ($tokens as &$tok) {
            if ($tok['id'] === $id) {
                $tok['is_active'] = !($tok['is_active'] ?? true);
                $found = true;
                break;
            }
        }
        unset($tok);

        if ($found) {
            $data['bimbel_tokens'] = $tokens;
            TryoutDataStore::write($data);
            return back()->with('success', 'Status keaktifan token berhasil diperbarui.');
        }

        return back()->with('error', 'Token tidak ditemukan.');
    }

    public function deleteToken($id)
    {
        if ($redirect = $this->checkAdminAuth()) return $redirect;

        $data = TryoutDataStore::read();
        $tokens = $data['bimbel_tokens'] ?? [];
        $data['bimbel_tokens'] = array_values(array_filter($tokens, fn($t) => $t['id'] !== $id));

        TryoutDataStore::write($data);
        return redirect('/admin/tokens')->with('success', 'Token bimbel berhasil dihapus.');
    }
}
