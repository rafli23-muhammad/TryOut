<?php

namespace App\Services;

use ZipArchive;

class DocxQuestionExtractor
{
    /**
     * Extract questions, options, answers, explanations, and diagrams from Word (.docx) file.
     */
    public static function extract(string $docxPath, string $packageId): array
    {
        $destDir = public_path('uploads/questions');
        if (!file_exists($destDir)) {
            @mkdir($destDir, 0777, true);
        }

        $diagrams = [];
        $textLines = [];

        $zip = new ZipArchive();
        if ($zip->open($docxPath) === true) {
            // 1. Extract embedded media/images from word/media/
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entryName = $zip->getNameIndex($i);
                if (str_starts_with($entryName, 'word/media/')) {
                    $ext = strtolower(pathinfo($entryName, PATHINFO_EXTENSION));
                    if (in_array($ext, ['png', 'jpg', 'jpeg', 'webp', 'gif'])) {
                        $imgData = $zip->getFromIndex($i);
                        if (strlen($imgData) > 500) {
                            $origName = basename($entryName);
                            $newFilename = 'docx_' . time() . '_' . $origName;
                            @file_put_contents($destDir . '/' . $newFilename, $imgData);

                            $diagrams[] = [
                                'url' => '/uploads/questions/' . $newFilename,
                                'filename' => $newFilename,
                                'orig_name' => $origName,
                                'title' => 'Gambar Word: ' . $origName,
                                'page' => 1,
                                'size' => strlen($imgData),
                            ];
                        }
                    }
                }
            }

            // 2. Extract paragraphs from word/document.xml (preserving Office Math <m:t> and Word <w:t> text)
            $xml = $zip->getFromName('word/document.xml');
            if ($xml) {
                // Strip w: and m: namespace prefixes so SimpleXML reads both normal text and Word Equation text
                $cleanXml = preg_replace('/<(\/?)(?:w|m):/', '<$1', $xml);
                $cleanXml = preg_replace('/\sxmlns:[^=]+="[^"]+"/', '', $cleanXml);
                $cleanXml = preg_replace('/\sxmlns="[^"]+"/', '', $cleanXml);
                libxml_use_internal_errors(true);
                $doc = @simplexml_load_string($cleanXml);
                libxml_clear_errors();

                if ($doc) {
                    foreach ($doc->xpath('//p') as $p) {
                        $pTexts = [];
                        foreach ($p->xpath('.//t') as $t) {
                            $pTexts[] = (string) $t;
                        }
                        $line = trim(implode('', $pTexts));
                        if ($line !== '') {
                            $textLines[] = $line;
                        }
                    }
                }
            }

            $zip->close();
        }

        if (empty($textLines)) {
            return [
                'questions' => [],
                'images' => $diagrams,
                'raw_text' => '',
            ];
        }

        $fullText = implode("\n", $textLines);
        $fullText = PdfQuestionExtractor::normalizeMathUnicode($fullText);

        // Reuse the enhanced shared stream parser (supports inline options, flexible numbers, trailing keys)
        $questions = PdfQuestionExtractor::parseQuestionsStream($fullText, $packageId);

        // Assign diagrams to questions
        $assigned = [];
        foreach ($questions as &$q) {
            $context = strtolower($q['text'] . ' ' . $q['explanation']);
            if (preg_match('/(?:gambar|grafik|diagram|ilustrasi|tabel|denah|desain)/i', $context)) {
                foreach ($diagrams as $d) {
                    if (!in_array($d['url'], $assigned)) {
                        $q['image'] = $d['url'];
                        $assigned[] = $d['url'];
                        break;
                    }
                }
            }
        }
        unset($q);

        return [
            'questions' => $questions,
            'images' => $diagrams,
            'raw_text' => $fullText,
        ];
    }
}
