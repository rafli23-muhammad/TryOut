<?php

namespace App\Services;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use ZipArchive;

class DocxQuestionExtractor
{
    /**
     * Extract questions, options, answers, explanations, and diagrams from Word (.docx / .doc / .rtf / .odt) files.
     */
    public static function extract(string $wordPath, string $packageId): array
    {
        $destDir = public_path('uploads/questions');
        if (!file_exists($destDir)) {
            @mkdir($destDir, 0777, true);
        }

        if (!file_exists($wordPath) || !is_readable($wordPath)) {
            return ['questions' => [], 'images' => [], 'raw_text' => ''];
        }

        $diagrams = [];
        $textLines = [];

        $header = (string) @file_get_contents($wordPath, false, null, 0, 4096);
        $isZip = str_starts_with($header, "PK\x03\x04") || str_starts_with($header, "PK\x05\x06");

        if ($isZip) {
            $zip = new ZipArchive();
            if ($zip->open($wordPath) === true) {
                $diagrams = self::extractZipMedia($zip, $destDir);
                $textLines = self::extractZipWordText($zip, $diagrams);
                $zip->close();
            }
        } elseif (self::isRtfContent($header)) {
            $fullRaw = (string) @file_get_contents($wordPath);
            $textLines = self::splitCleanLines(self::extractRtfText($fullRaw));
        } elseif (self::isWordXmlContent($header)) {
            $fullRaw = (string) @file_get_contents($wordPath);
            $textLines = self::extractWord2003XmlText($fullRaw);
        } elseif (self::isHtmlOrMhtmlContent($header)) {
            $fullRaw = (string) @file_get_contents($wordPath);
            $textLines = self::splitCleanLines(self::extractHtmlOrMhtmlText($fullRaw));
        } elseif (str_starts_with($header, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1")) {
            $textLines = self::extractLegacyBinaryDocText($wordPath);
        } else {
            // Plain text fallback (e.g. UTF-8 / UTF-16 text saved with .doc extension)
            $fullRaw = (string) @file_get_contents($wordPath);
            $textLines = self::splitCleanLines(self::decodeTextEncoding($fullRaw));
        }

        $fullText = trim(implode("\n", $textLines));
        if ($fullText !== '') {
            $fullText = PdfQuestionExtractor::normalizeMathUnicode($fullText);
        }

        // Keep clean AI text replacing [[DOCX_IMG_ID:X]] with readable hint [Gambar image_index=X] for Gemini,
        // while extracting clean local question mapping directly from the exact XML paragraph markers.
        $rawTextForAi = preg_replace('/\[\[DOCX_IMG_ID:(\d+)\]\]/', '[Gambar image_index=$1]', $fullText);

        $questions = $fullText !== ''
            ? PdfQuestionExtractor::parseQuestionsStream($fullText, $packageId)
            : [];

        // Pass 1: Exact XML relationship assignment from [[DOCX_IMG_ID:X]] markers
        $assigned = [];
        foreach ($questions as &$q) {
            $combinedBlob = ($q['text'] ?? '') . "\n" . ($q['explanation'] ?? '') . "\n" . implode("\n", is_array($q['options'] ?? null) ? $q['options'] : []);
            if (preg_match('/\[\[DOCX_IMG_ID:(\d+)\]\]/', $combinedBlob, $m)) {
                $idx = (int) $m[1];
                if (isset($diagrams[$idx])) {
                    $q['image'] = $diagrams[$idx]['url'];
                    $q['image_index'] = $idx;
                    $q['has_diagram'] = true;
                    $assigned[$diagrams[$idx]['url']] = true;
                }
            }
            $q['text'] = trim(preg_replace('/\[\[DOCX_IMG_ID:\d+\]\]/', '', (string) ($q['text'] ?? '')));
            $q['explanation'] = trim(preg_replace('/\[\[DOCX_IMG_ID:\d+\]\]/', '', (string) ($q['explanation'] ?? '')));
            if (is_array($q['options'] ?? null)) {
                foreach ($q['options'] as $k => $v) {
                    $q['options'][$k] = trim(preg_replace('/\[\[DOCX_IMG_ID:\d+\]\]/', '', (string) $v));
                }
            }
        }
        unset($q);

        // Pass 2: Fallback visual-cue assignment ONLY for docs without inline rel markers (e.g. RTF/ODT)
        if (empty($assigned)) {
            foreach ($questions as &$q) {
                $context = strtolower(($q['text'] ?? '') . ' ' . ($q['explanation'] ?? ''));
                if (preg_match('/(?:gambar|grafik|diagram|ilustrasi|denah|desain)/i', $context)) {
                    foreach ($diagrams as $dIdx => $d) {
                        if (empty($assigned[$d['url']])) {
                            $q['image'] = $d['url'];
                            $q['image_index'] = $dIdx;
                            $q['has_diagram'] = true;
                            $assigned[$d['url']] = true;
                            break;
                        }
                    }
                }
            }
            unset($q);
        }

        return [
            'questions' => $questions,
            'images' => $diagrams,
            'raw_text' => trim((string) $rawTextForAi),
        ];
    }

    /**
     * Extract embedded images from .docx (word/media/) or .odt (Pictures/).
     */
    protected static function extractZipMedia(ZipArchive $zip, string $destDir): array
    {
        $diagrams = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entryName = $zip->getNameIndex($i);
            if (!is_string($entryName)) {
                continue;
            }
            if (str_starts_with($entryName, 'word/media/') || str_starts_with($entryName, 'Pictures/')) {
                $ext = strtolower(pathinfo($entryName, PATHINFO_EXTENSION));
                if (in_array($ext, ['png', 'jpg', 'jpeg', 'webp', 'gif'], true)) {
                    $imgData = $zip->getFromIndex($i);
                    if (is_string($imgData) && strlen($imgData) > 500) {
                        $origName = preg_replace('/[^a-zA-Z0-9._-]/', '_', basename($entryName));
                        $newFilename = 'docx_' . time() . '_' . $i . '_' . $origName;
                        $fullPath = $destDir . '/' . $newFilename;
                        @file_put_contents($fullPath, $imgData);

                        $diagrams[] = [
                            'url' => '/uploads/questions/' . $newFilename,
                            'path' => $fullPath,
                            'zip_entry' => $entryName,
                            'filename' => $newFilename,
                            'orig_name' => $origName,
                            'title' => 'Gambar Word #' . (count($diagrams) + 1) . ': ' . $origName,
                            'page' => 1,
                            'size' => strlen($imgData),
                        ];
                    }
                }
            }
        }
        return $diagrams;
    }

    /**
     * Extract structured paragraphs from DOCX (including tables, textboxes, equations, numbering.xml) or ODT.
     */
    protected static function extractZipWordText(ZipArchive $zip, array $diagrams = []): array
    {
        $lines = [];

        // OpenDocument (.odt)
        $odtXml = $zip->getFromName('content.xml');
        if ($odtXml !== false && $zip->getFromName('word/document.xml') === false) {
            return self::extractOdtXmlText($odtXml);
        }

        // Build map of relationship ID (rId5) -> index in $diagrams via word/_rels/document.xml.rels
        $relIdToDiagramIdx = [];
        $relsXml = $zip->getFromName('word/_rels/document.xml.rels');
        if (is_string($relsXml) && trim($relsXml) !== '' && !empty($diagrams)) {
            $entryToIdx = [];
            foreach ($diagrams as $dIdx => $d) {
                if (!empty($d['zip_entry'])) {
                    $entryToIdx[strtolower($d['zip_entry'])] = $dIdx;
                }
            }
            $rDom = new DOMDocument();
            libxml_use_internal_errors(true);
            $rOk = @$rDom->loadXML($relsXml, LIBXML_NOERROR | LIBXML_NOWARNING);
            libxml_clear_errors();
            if ($rOk) {
                $rXpath = new DOMXPath($rDom);
                foreach ($rXpath->query("//*[local-name()='Relationship']") as $relNode) {
                    if (!$relNode instanceof DOMElement) continue;
                    $rId = self::getAttrLocal($relNode, 'Id');
                    $target = self::getAttrLocal($relNode, 'Target');
                    if ($rId === '' || $target === '') continue;
                    $norm = ltrim(str_replace('\\', '/', $target), '/');
                    if (!str_starts_with(strtolower($norm), 'word/')) {
                        $norm = 'word/' . $norm;
                    }
                    $normLow = strtolower($norm);
                    if (isset($entryToIdx[$normLow])) {
                        $relIdToDiagramIdx[$rId] = $entryToIdx[$normLow];
                    }
                }
            }
        }

        // Load numbering definitions if present so automatic lists (1., 2., A., B.) are preserved
        $numberingMap = [];
        $numberingXml = $zip->getFromName('word/numbering.xml');
        if (is_string($numberingXml) && trim($numberingXml) !== '') {
            $numberingMap = self::parseNumberingXml($numberingXml);
        }

        foreach (['word/document.xml', 'word/footnotes.xml', 'word/endnotes.xml'] as $partName) {
            $xml = $zip->getFromName($partName);
            if (!is_string($xml) || trim($xml) === '') {
                continue;
            }
            $partRels = ($partName === 'word/document.xml') ? $relIdToDiagramIdx : [];
            $partLines = self::parseWordprocessingXmlLines($xml, $numberingMap, $partRels);
            foreach ($partLines as $l) {
                $lines[] = $l;
            }
        }

        return $lines;
    }

    /**
     * Parse DOCX numbering.xml into [numId => [ilvl => ['fmt' => 'decimal'|'upperLetter'|..., 'lvlText' => '%1.', 'start' => 1]]].
     */
    protected static function parseNumberingXml(string $xml): array
    {
        $dom = new DOMDocument();
        libxml_use_internal_errors(true);
        $ok = @$dom->loadXML($xml, LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        if (!$ok) {
            return [];
        }

        $xpath = new DOMXPath($dom);
        $abstractDefs = [];
        foreach ($xpath->query("//*[local-name()='abstractNum']") as $absNode) {
            if (!$absNode instanceof DOMElement) {
                continue;
            }
            $absId = self::getAttrLocal($absNode, 'abstractNumId');
            if ($absId === '') {
                continue;
            }
            $levels = [];
            foreach ($xpath->query("./*[local-name()='lvl']", $absNode) as $lvlNode) {
                if (!$lvlNode instanceof DOMElement) {
                    continue;
                }
                $ilvl = (int) (self::getAttrLocal($lvlNode, 'ilvl') ?: 0);
                $fmtNode = $xpath->query("./*[local-name()='numFmt']", $lvlNode)->item(0);
                $txtNode = $xpath->query("./*[local-name()='lvlText']", $lvlNode)->item(0);
                $startNode = $xpath->query("./*[local-name()='start']", $lvlNode)->item(0);

                $levels[$ilvl] = [
                    'fmt' => $fmtNode instanceof DOMElement ? (self::getAttrLocal($fmtNode, 'val') ?: 'decimal') : 'decimal',
                    'lvlText' => $txtNode instanceof DOMElement ? self::getAttrLocal($txtNode, 'val') : '',
                    'start' => $startNode instanceof DOMElement ? max(1, (int) self::getAttrLocal($startNode, 'val')) : 1,
                ];
            }
            $abstractDefs[$absId] = $levels;
        }

        $numMap = [];
        foreach ($xpath->query("//*[local-name()='num']") as $numNode) {
            if (!$numNode instanceof DOMElement) {
                continue;
            }
            $numId = self::getAttrLocal($numNode, 'numId');
            $absRef = $xpath->query("./*[local-name()='abstractNumId']", $numNode)->item(0);
            if ($numId !== '' && $absRef instanceof DOMElement) {
                $absId = self::getAttrLocal($absRef, 'val');
                if (isset($abstractDefs[$absId])) {
                    $numMap[$numId] = $abstractDefs[$absId];
                }
            }
        }

        return $numMap;
    }

    /**
     * Parse WordprocessingML XML via DOMDocument cleanly regardless of arbitrary XML namespaces.
     */
    protected static function parseWordprocessingXmlLines(string $xml, array $numberingMap = [], array $relIdToDiagramIdx = []): array
    {
        $dom = new DOMDocument();
        libxml_use_internal_errors(true);
        $ok = @$dom->loadXML($xml, LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        if (!$ok || !$dom->documentElement) {
            return [];
        }

        $lines = [];
        $counters = [];
        self::walkWordNode($dom->documentElement, $lines, $numberingMap, $counters, $relIdToDiagramIdx);
        return $lines;
    }

    protected static function walkWordNode(DOMNode $node, array &$lines, array $numberingMap, array &$counters, array $relIdToDiagramIdx = []): void
    {
        if (!$node instanceof DOMElement) {
            return;
        }

        $local = $node->localName;

        // Avoid duplicating mc:AlternateContent Choice + Fallback
        if ($local === 'AlternateContent') {
            foreach ($node->childNodes as $child) {
                if ($child instanceof DOMElement && $child->localName === 'Choice') {
                    self::walkWordNode($child, $lines, $numberingMap, $counters, $relIdToDiagramIdx);
                    return;
                }
            }
            foreach ($node->childNodes as $child) {
                if ($child instanceof DOMElement && $child->localName === 'Fallback') {
                    self::walkWordNode($child, $lines, $numberingMap, $counters, $relIdToDiagramIdx);
                    return;
                }
            }
            return;
        }

        // Skip deleted revisions and embedded field instruction metadata (keep <w:pict> for legacy VML imagedata)
        if (in_array($local, ['del', 'instrText', 'fldData', 'binData'], true)) {
            return;
        }

        // Handle tables row-by-row cleanly
        if ($local === 'tr') {
            $cellTexts = [];
            foreach ($node->childNodes as $child) {
                if ($child instanceof DOMElement && $child->localName === 'tc') {
                    $cellLines = [];
                    self::walkWordNode($child, $cellLines, $numberingMap, $counters, $relIdToDiagramIdx);
                    $joinedCell = trim(implode("\n", $cellLines));
                    if ($joinedCell !== '') {
                        $cellTexts[] = $joinedCell;
                    }
                }
            }
            if (!empty($cellTexts)) {
                $hasMulti = false;
                foreach ($cellTexts as $ct) {
                    if (str_contains($ct, "\n")) {
                        $hasMulti = true;
                        break;
                    }
                }
                if ($hasMulti) {
                    foreach ($cellTexts as $ct) {
                        foreach (explode("\n", $ct) as $sub) {
                            $sub = trim($sub);
                            if ($sub !== '') {
                                $lines[] = $sub;
                            }
                        }
                    }
                } else {
                    $lines[] = count($cellTexts) > 1 ? implode(' | ', $cellTexts) : $cellTexts[0];
                }
            }
            return;
        }

        if ($local === 'p') {
            $rawPara = self::extractParagraphText($node, $relIdToDiagramIdx);
            // Word numbering check (numPr -> numId + ilvl)
            $prefix = self::resolveParagraphNumberPrefix($node, $numberingMap, $counters);
            $paraLines = preg_split("/\r\n|\r|\n/", $rawPara);
            $first = true;
            foreach ($paraLines as $pl) {
                $clean = trim(preg_replace('/[ \t]+/', ' ', $pl));
                if ($clean === '') {
                    continue;
                }
                if ($first && $prefix !== '' && !preg_match('/^(?:\d+[\.\)]|[A-Ea-e][\.\)]|\(\d+\)|\(\s*[A-Ea-e]\s*\)|\[\[DOCX_IMG_ID:)/', $clean)) {
                    $clean = $prefix . ' ' . $clean;
                }
                $first = false;
                $lines[] = $clean;
            }
            return;
        }

        foreach ($node->childNodes as $child) {
            self::walkWordNode($child, $lines, $numberingMap, $counters, $relIdToDiagramIdx);
        }
    }

    protected static function extractParagraphText(DOMElement $pNode, array $relIdToDiagramIdx = []): string
    {
        $buf = '';
        self::collectInlineText($pNode, $buf, $relIdToDiagramIdx);
        return $buf;
    }

    protected static function collectInlineText(DOMNode $node, string &$buf, array $relIdToDiagramIdx = []): void
    {
        if (!$node instanceof DOMElement) {
            return;
        }
        $local = $node->localName;

        if (in_array($local, ['del', 'instrText', 'delText', 'pPr', 'rPr', 'sectPr', 'fldData'], true)) {
            return;
        }
        if ($local === 'AlternateContent') {
            foreach ($node->childNodes as $child) {
                if ($child instanceof DOMElement && $child->localName === 'Choice') {
                    self::collectInlineText($child, $buf, $relIdToDiagramIdx);
                    return;
                }
            }
            foreach ($node->childNodes as $child) {
                if ($child instanceof DOMElement && $child->localName === 'Fallback') {
                    self::collectInlineText($child, $buf, $relIdToDiagramIdx);
                    return;
                }
            }
            return;
        }

        // Preserve inline embedded images by relationship ID
        if ($local === 'blip' && !empty($relIdToDiagramIdx)) {
            $rId = self::getAttrLocal($node, 'embed') ?: self::getAttrLocal($node, 'link');
            if ($rId !== '' && isset($relIdToDiagramIdx[$rId])) {
                $buf .= "\n[[DOCX_IMG_ID:" . $relIdToDiagramIdx[$rId] . "]]\n";
            }
            return;
        }
        if ($local === 'imagedata' && !empty($relIdToDiagramIdx)) {
            $rId = self::getAttrLocal($node, 'id');
            if ($rId !== '' && isset($relIdToDiagramIdx[$rId])) {
                $buf .= "\n[[DOCX_IMG_ID:" . $relIdToDiagramIdx[$rId] . "]]\n";
            }
            return;
        }

        // Preserve nested textbox paragraphs on their own lines
        if ($local === 'txbxContent') {
            $buf .= "\n";
            foreach ($node->childNodes as $child) {
                if ($child instanceof DOMElement && $child->localName === 'p') {
                    $buf .= self::extractParagraphText($child, $relIdToDiagramIdx) . "\n";
                }
            }
            return;
        }

        if ($local === 't') {
            $buf .= $node->textContent;
            return;
        }
        if ($local === 'tab' || $local === 'ptab') {
            $buf .= ' ';
            return;
        }
        if ($local === 'br' || $local === 'cr') {
            $buf .= "\n";
            return;
        }
        if ($local === 'noBreakHyphen') {
            $buf .= '-';
            return;
        }

        foreach ($node->childNodes as $child) {
            self::collectInlineText($child, $buf, $relIdToDiagramIdx);
        }
    }

    protected static function resolveParagraphNumberPrefix(DOMElement $pNode, array $numberingMap, array &$counters): string
    {
        if (empty($numberingMap)) {
            return '';
        }

        $numId = '';
        $ilvl = 0;

        foreach ($pNode->childNodes as $child) {
            if ($child instanceof DOMElement && $child->localName === 'pPr') {
                foreach ($child->childNodes as $pChild) {
                    if ($pChild instanceof DOMElement && $pChild->localName === 'numPr') {
                        foreach ($pChild->childNodes as $npChild) {
                            if ($npChild instanceof DOMElement && $npChild->localName === 'numId') {
                                $numId = self::getAttrLocal($npChild, 'val');
                            } elseif ($npChild instanceof DOMElement && $npChild->localName === 'ilvl') {
                                $ilvl = (int) self::getAttrLocal($npChild, 'val');
                            }
                        }
                    }
                }
            }
        }

        if ($numId === '' || $numId === '0' || !isset($numberingMap[$numId][$ilvl])) {
            return '';
        }

        $def = $numberingMap[$numId][$ilvl];
        $fmt = $def['fmt'] ?? 'decimal';
        if ($fmt === 'bullet' || $fmt === 'none') {
            return '';
        }

        // Reset sub-levels when a parent level advances
        if (isset($counters[$numId])) {
            foreach (array_keys($counters[$numId]) as $lvlKey) {
                if ($lvlKey > $ilvl) {
                    unset($counters[$numId][$lvlKey]);
                }
            }
        }

        if (!isset($counters[$numId][$ilvl])) {
            $counters[$numId][$ilvl] = (int) ($def['start'] ?? 1);
        } else {
            $counters[$numId][$ilvl]++;
        }

        $val = $counters[$numId][$ilvl];

        return match ($fmt) {
            'upperLetter' => self::numToLetters($val, true) . '.',
            'lowerLetter' => self::numToLetters($val, false) . '.',
            'upperRoman' => self::numToRoman($val) . '.',
            'lowerRoman' => strtolower(self::numToRoman($val)) . '.',
            default => $val . '.',
        };
    }

    protected static function numToLetters(int $n, bool $upper = true): string
    {
        if ($n < 1) {
            $n = 1;
        }
        $idx = ($n - 1) % 26;
        $ch = chr(($upper ? 65 : 97) + $idx);
        return $ch;
    }

    protected static function numToRoman(int $num): string
    {
        $map = [10 => 'X', 9 => 'IX', 5 => 'V', 4 => 'IV', 1 => 'I'];
        $res = '';
        $n = max(1, min($num, 50));
        foreach ($map as $val => $sym) {
            while ($n >= $val) {
                $res .= $sym;
                $n -= $val;
            }
        }
        return $res;
    }

    protected static function getAttrLocal(DOMElement $el, string $localName): string
    {
        if ($el->hasAttribute($localName)) {
            return (string) $el->getAttribute($localName);
        }
        foreach ($el->attributes as $attr) {
            if ($attr->localName === $localName) {
                return (string) $attr->nodeValue;
            }
        }
        return '';
    }

    /**
     * Extract text from OpenDocument Text (.odt) content.xml.
     */
    protected static function extractOdtXmlText(string $xml): array
    {
        $dom = new DOMDocument();
        libxml_use_internal_errors(true);
        $ok = @$dom->loadXML($xml, LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        if (!$ok) {
            return [];
        }

        $xpath = new DOMXPath($dom);
        $lines = [];
        foreach ($xpath->query("//*[local-name()='p' or local-name()='h']") as $p) {
            $t = trim(preg_replace('/\s+/', ' ', $p->textContent));
            if ($t !== '') {
                $lines[] = $t;
            }
        }
        return $lines;
    }

    protected static function isRtfContent(string $header): bool
    {
        return str_starts_with(ltrim($header), '{\\rtf');
    }

    protected static function isWordXmlContent(string $header): bool
    {
        $low = strtolower($header);
        return str_contains($low, '<w:worddocument')
            || str_contains($low, 'progid="word.document"')
            || str_contains($low, '<pkg:package');
    }

    protected static function isHtmlOrMhtmlContent(string $header): bool
    {
        $low = strtolower(ltrim($header));
        return str_starts_with($low, '<html')
            || str_starts_with($low, '<!doctype')
            || str_starts_with($low, 'mime-version:')
            || str_contains($low, '<body')
            || str_contains($low, 'content-type: text/html');
    }

    protected static function extractWord2003XmlText(string $xml): array
    {
        return self::parseWordprocessingXmlLines($xml, []);
    }

    /**
     * Extract readable UTF-8 text from RTF (.doc files saved in Rich Text Format).
     */
    protected static function extractRtfText(string $rtf): string
    {
        $out = '';
        $len = strlen($rtf);
        $depth = 0;
        $skipDepth = -1;
        $skipDestinations = ['fonttbl', 'colortbl', 'stylesheet', 'info', 'pict', 'object', 'fldinst', 'header', 'footer', 'headerl', 'headerr', 'headerf', 'footerl', 'footerr', 'footerf', 'listtable', 'listoverridetable', 'rsidtbl', 'xmlnstbl', 'datastore', 'themedata', 'colorschememapping', 'latentstyles'];

        $i = 0;
        while ($i < $len) {
            $ch = $rtf[$i];

            if ($ch === '{') {
                $depth++;
                if ($skipDepth === -1) {
                    // Check if immediate ignorable destination \* or skipped group
                    $ahead = substr($rtf, $i + 1, 32);
                    if (str_starts_with($ahead, '\\*')) {
                        $skipDepth = $depth;
                    } elseif (preg_match('/^\\\\([a-zA-Z]+)/', $ahead, $m) && in_array($m[1], $skipDestinations, true)) {
                        $skipDepth = $depth;
                    }
                }
                $i++;
                continue;
            }

            if ($ch === '}') {
                if ($skipDepth === $depth) {
                    $skipDepth = -1;
                }
                $depth = max(0, $depth - 1);
                $i++;
                continue;
            }

            if ($skipDepth !== -1 && $depth >= $skipDepth) {
                $i++;
                continue;
            }

            if ($ch === "\r" || $ch === "\n") {
                $i++;
                continue;
            }

            if ($ch === '\\') {
                $i++;
                if ($i >= $len) {
                    break;
                }
                $next = $rtf[$i];
                if ($next === '\\' || $next === '{' || $next === '}') {
                    $out .= $next;
                    $i++;
                    continue;
                }
                if ($next === '~') {
                    $out .= ' ';
                    $i++;
                    continue;
                }
                if ($next === '-' || $next === '_') {
                    $out .= '-';
                    $i++;
                    continue;
                }
                if ($next === "'") {
                    // Hex encoded CP1252 byte \'hh
                    $hex = substr($rtf, $i + 1, 2);
                    if (ctype_xdigit($hex) && strlen($hex) === 2) {
                        $byte = chr(hexdec($hex));
                        $out .= @mb_convert_encoding($byte, 'UTF-8', 'Windows-1252') ?: $byte;
                        $i += 3;
                        continue;
                    }
                    $i++;
                    continue;
                }

                if (preg_match('/^([a-zA-Z]+)(-?\d*) ?/', substr($rtf, $i, 40), $m)) {
                    $word = $m[1];
                    $param = $m[2];
                    $i += strlen($m[0]);

                    if (in_array($word, ['par', 'line'], true)) {
                        $out .= "\n";
                    } elseif ($word === 'tab') {
                        $out .= ' ';
                    } elseif ($word === 'u' && $param !== '') {
                        $cp = (int) $param;
                        if ($cp < 0) {
                            $cp += 65536;
                        }
                        if ($cp > 0 && $cp <= 0x10FFFF) {
                            $out .= mb_chr($cp, 'UTF-8');
                        }
                        // Skip replacement fallback char right after \uN (usually '?')
                        if ($i < $len && $rtf[$i] === '?') {
                            $i++;
                        }
                    }
                    continue;
                }

                $i++;
                continue;
            }

            $out .= $ch;
            $i++;
        }

        return $out;
    }

    /**
     * Extract text from HTML or MHTML files saved with a .doc extension.
     */
    protected static function extractHtmlOrMhtmlText(string $raw): string
    {
        $content = $raw;
        if (stripos($raw, 'Content-Transfer-Encoding: quoted-printable') !== false) {
            $content = quoted_printable_decode($raw);
        }

        if (preg_match('/<body[^>]*>([\s\S]*)<\/body>/i', $content, $m)) {
            $content = $m[1];
        }

        $content = preg_replace('/<(script|style|xml|head|title)[^>]*>[\s\S]*?<\/\1>/i', ' ', $content);
        $content = preg_replace('/<br\s*\/?>/i', "\n", $content);
        $content = preg_replace('/<\/(?:p|div|tr|li|h[1-6]|blockquote)>/i', "\n", $content);
        $content = preg_replace('/<\/(?:td|th)>/i', ' ', $content);
        $text = strip_tags($content);
        return html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * Extract readable text from binary OLE2 MS Word (.doc) using OS tools if available or pure-PHP OLE2 + FIB/PieceTable parser.
     */
    protected static function extractLegacyBinaryDocText(string $docPath): array
    {
        // 1. Prefer antiword / catdoc / soffice if available on host system
        foreach (['antiword', 'catdoc'] as $bin) {
            $binPath = trim((string) @shell_exec('command -v ' . $bin . ' 2>/dev/null'));
            if ($binPath !== '') {
                $out = (string) @shell_exec(escapeshellcmd($binPath) . ' ' . escapeshellarg($docPath) . ' 2>/dev/null');
                $lines = self::splitCleanLines($out);
                if (!empty($lines)) {
                    return $lines;
                }
            }
        }

        // 2. Pure-PHP OLE2 Compound Binary File reader
        $raw = (string) @file_get_contents($docPath);
        if (strlen($raw) < 512) {
            return [];
        }

        $streams = self::readOle2Streams($raw, ['WordDocument', '1Table', '0Table']);
        $wordDoc = $streams['WordDocument'] ?? '';

        $extracted = '';
        if (strlen($wordDoc) >= 0x200) {
            // Try Piece Table (PlcPcd inside Clx in 1Table/0Table) first — handles fast-saved & edited .doc files
            $flags = unpack('v', substr($wordDoc, 0x0A, 2))[1] ?? 0;
            $useTable1 = ($flags & 0x0200) !== 0;
            $tableStream = $useTable1 ? ($streams['1Table'] ?? '') : ($streams['0Table'] ?? '');

            $fcClx = unpack('V', substr($wordDoc, 0x1A2, 4))[1] ?? 0;
            $lcbClx = unpack('V', substr($wordDoc, 0x1A6, 4))[1] ?? 0;

            if ($tableStream !== '' && $lcbClx > 0 && ($fcClx + $lcbClx) <= strlen($tableStream)) {
                $clx = substr($tableStream, $fcClx, $lcbClx);
                $extracted = self::extractTextFromClx($wordDoc, $clx);
            }

            // Fallback to FibBase fcMin..fcMac contiguous text block
            if (trim($extracted) === '') {
                $fcMin = unpack('V', substr($wordDoc, 0x18, 4))[1] ?? 0;
                $fcMac = unpack('V', substr($wordDoc, 0x1C, 4))[1] ?? 0;
                if ($fcMin > 0 && $fcMac > $fcMin && $fcMac <= strlen($wordDoc)) {
                    $slice = substr($wordDoc, $fcMin, $fcMac - $fcMin);
                    $extracted = self::decodeWordBinarySlice($slice);
                }
            }
        }

        // Last resort for corrupted/unusual .doc binary layouts: scan clean UTF-16LE or ASCII text runs
        if (trim($extracted) === '') {
            $extracted = self::scanBinaryReadableText($raw);
        }

        return self::splitCleanLines(self::cleanWordBinaryControlChars($extracted));
    }

    /**
     * Minimal pure-PHP OLE2 Compound File reader for specific named streams.
     */
    protected static function readOle2Streams(string $data, array $targetNames): array
    {
        if (strlen($data) < 512 || substr($data, 0, 8) !== "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1") {
            return [];
        }

        $sectorShift = unpack('v', substr($data, 0x1E, 2))[1] ?? 9;
        $miniSectorShift = unpack('v', substr($data, 0x20, 2))[1] ?? 6;
        $sectorSize = 1 << max(9, min(12, $sectorShift));
        $miniSectorSize = 1 << max(6, min(9, $miniSectorShift));

        $firstDirSector = unpack('V', substr($data, 0x30, 4))[1] ?? 0;
        $miniCutoff = unpack('V', substr($data, 0x38, 4))[1] ?? 4096;
        $firstMiniFatSector = unpack('V', substr($data, 0x3C, 4))[1] ?? 0xFFFFFFFE;
        $numMiniFatSectors = unpack('V', substr($data, 0x40, 4))[1] ?? 0;
        $firstDifatSector = unpack('V', substr($data, 0x44, 4))[1] ?? 0xFFFFFFFE;
        $numDifatSectors = unpack('V', substr($data, 0x48, 4))[1] ?? 0;

        $readSector = static function (int $secId) use (&$data, $sectorSize): string {
            $offset = ($secId + 1) * $sectorSize;
            if ($offset < 0 || $offset >= strlen($data)) {
                return '';
            }
            return substr($data, $offset, $sectorSize);
        };

        // Collect FAT sector IDs from header DIFAT (109 entries at 0x4C) + DIFAT chain
        $fatSectorIds = [];
        for ($i = 0; $i < 109; $i++) {
            $sid = unpack('V', substr($data, 0x4C + ($i * 4), 4))[1] ?? 0xFFFFFFFF;
            if ($sid >= 0xFFFFFFFC) {
                break;
            }
            $fatSectorIds[] = $sid;
        }

        $difatSec = $firstDifatSector;
        $difatSteps = 0;
        while ($difatSec < 0xFFFFFFFC && $difatSteps < $numDifatSectors && $difatSteps < 64) {
            $buf = $readSector($difatSec);
            if (strlen($buf) < $sectorSize) {
                break;
            }
            $entries = (int) (($sectorSize / 4) - 1);
            for ($i = 0; $i < $entries; $i++) {
                $sid = unpack('V', substr($buf, $i * 4, 4))[1] ?? 0xFFFFFFFF;
                if ($sid < 0xFFFFFFFC) {
                    $fatSectorIds[] = $sid;
                }
            }
            $difatSec = unpack('V', substr($buf, $entries * 4, 4))[1] ?? 0xFFFFFFFF;
            $difatSteps++;
        }

        // Build FAT
        $fat = [];
        foreach ($fatSectorIds as $fsid) {
            $buf = $readSector($fsid);
            if ($buf === '') {
                continue;
            }
            $cnt = intdiv(strlen($buf), 4);
            for ($i = 0; $i < $cnt; $i++) {
                $fat[] = unpack('V', substr($buf, $i * 4, 4))[1];
            }
        }

        $readChain = static function (int $startSec, int $limitBytes = 0) use (&$fat, $readSector): string {
            $out = '';
            $sec = $startSec;
            $visited = [];
            while ($sec < 0xFFFFFFFC && !isset($visited[$sec]) && count($visited) < 100000) {
                $visited[$sec] = true;
                $out .= $readSector($sec);
                if ($limitBytes > 0 && strlen($out) >= $limitBytes) {
                    return substr($out, 0, $limitBytes);
                }
                $sec = $fat[$sec] ?? 0xFFFFFFFF;
            }
            return $out;
        };

        $dirData = $readChain($firstDirSector);
        $numEntries = intdiv(strlen($dirData), 128);

        $rootMiniContainer = '';
        $miniFat = [];
        $result = [];

        for ($idx = 0; $idx < $numEntries; $idx++) {
            $entry = substr($dirData, $idx * 128, 128);
            $nameLen = unpack('v', substr($entry, 0x40, 2))[1] ?? 0;
            $objType = ord($entry[0x42] ?? "\x00");
            if ($nameLen < 2 || $nameLen > 64) {
                continue;
            }
            $nameUtf16 = substr($entry, 0, $nameLen - 2);
            $name = @mb_convert_encoding($nameUtf16, 'UTF-8', 'UTF-16LE');
            $startSec = unpack('V', substr($entry, 0x74, 4))[1] ?? 0xFFFFFFFF;
            $streamSize = unpack('V', substr($entry, 0x78, 4))[1] ?? 0;

            if ($objType === 5 && $idx === 0 && $startSec < 0xFFFFFFFC) {
                $rootMiniContainer = $readChain($startSec, $streamSize);
                if ($firstMiniFatSector < 0xFFFFFFFC && $numMiniFatSectors > 0) {
                    $miniFatRaw = $readChain($firstMiniFatSector);
                    $cnt = intdiv(strlen($miniFatRaw), 4);
                    for ($m = 0; $m < $cnt; $m++) {
                        $miniFat[] = unpack('V', substr($miniFatRaw, $m * 4, 4))[1];
                    }
                }
                continue;
            }

            if ($objType === 2 && in_array($name, $targetNames, true)) {
                if ($streamSize < $miniCutoff && $rootMiniContainer !== '' && !empty($miniFat)) {
                    $miniOut = '';
                    $msec = $startSec;
                    $mVisited = [];
                    while ($msec < 0xFFFFFFFC && !isset($mVisited[$msec]) && strlen($miniOut) < $streamSize) {
                        $mVisited[$msec] = true;
                        $miniOut .= substr($rootMiniContainer, $msec * $miniSectorSize, $miniSectorSize);
                        $msec = $miniFat[$msec] ?? 0xFFFFFFFF;
                    }
                    $result[$name] = substr($miniOut, 0, $streamSize);
                } else {
                    $result[$name] = $readChain($startSec, $streamSize);
                }
            }
        }

        return $result;
    }

    /**
     * Parse MS-DOC Clx Pcdt (Piece Table PlcPcd) to reconstruct exact document text in logical order.
     */
    protected static function extractTextFromClx(string $wordDoc, string $clx): string
    {
        $pos = 0;
        $clxLen = strlen($clx);

        // Skip any leading Prc records (clxt == 0x01)
        while ($pos < $clxLen && ord($clx[$pos]) === 0x01) {
            if ($pos + 3 > $clxLen) {
                return '';
            }
            $cbGrpprl = unpack('v', substr($clx, $pos + 1, 2))[1] ?? 0;
            $pos += 3 + $cbGrpprl;
        }

        if ($pos + 5 > $clxLen || ord($clx[$pos]) !== 0x02) {
            return '';
        }

        $lcb = unpack('V', substr($clx, $pos + 1, 4))[1] ?? 0;
        $plcPcd = substr($clx, $pos + 5, $lcb);
        if (strlen($plcPcd) < 12) {
            return '';
        }

        // PlcPcd has (n+1) 4-byte CPs followed by n 8-byte PCD structures -> n = (len - 4) / 12
        $n = intdiv(strlen($plcPcd) - 4, 12);
        if ($n <= 0) {
            return '';
        }

        $cpBase = 0;
        $pcdBase = ($n + 1) * 4;
        $out = '';

        for ($i = 0; $i < $n; $i++) {
            $cpStart = unpack('V', substr($plcPcd, $cpBase + ($i * 4), 4))[1] ?? 0;
            $cpEnd = unpack('V', substr($plcPcd, $cpBase + (($i + 1) * 4), 4))[1] ?? 0;
            $charCount = $cpEnd - $cpStart;
            if ($charCount <= 0 || $charCount > 2000000) {
                continue;
            }

            $pcdOffset = $pcdBase + ($i * 8);
            $fcRaw = unpack('V', substr($plcPcd, $pcdOffset + 2, 4))[1] ?? 0;
            $isCompressedCp1252 = ($fcRaw & 0x40000000) !== 0;

            if ($isCompressedCp1252) {
                $offset = (int) (($fcRaw & 0x3FFFFFFF) / 2);
                if ($offset >= 0 && ($offset + $charCount) <= strlen($wordDoc)) {
                    $chunk = substr($wordDoc, $offset, $charCount);
                    $out .= @mb_convert_encoding($chunk, 'UTF-8', 'Windows-1252') ?: $chunk;
                }
            } else {
                $offset = $fcRaw & 0x3FFFFFFF;
                $byteCount = $charCount * 2;
                if ($offset >= 0 && ($offset + $byteCount) <= strlen($wordDoc)) {
                    $chunk = substr($wordDoc, $offset, $byteCount);
                    $out .= @mb_convert_encoding($chunk, 'UTF-8', 'UTF-16LE') ?: '';
                }
            }
        }

        return $out;
    }

    protected static function decodeWordBinarySlice(string $slice): string
    {
        $len = strlen($slice);
        if ($len === 0) {
            return '';
        }
        $zeroOdd = 0;
        $sample = min($len, 512);
        for ($i = 1; $i < $sample; $i += 2) {
            if ($slice[$i] === "\x00") {
                $zeroOdd++;
            }
        }
        if ($zeroOdd > ($sample / 6)) {
            return (string) @mb_convert_encoding($slice, 'UTF-8', 'UTF-16LE');
        }
        return (string) @mb_convert_encoding($slice, 'UTF-8', 'Windows-1252');
    }

    protected static function cleanWordBinaryControlChars(string $text): string
    {
        // Strip MS Word inline field instructions (\x13 ... \x14 visible \x15 end) keeping visible result if present
        $text = preg_replace('/\x13[^\x14\x15]*\x14([^\x15]*)\x15/', '$1', $text);
        $text = preg_replace('/\x13[^\x15]*\x15/', ' ', $text);
        // Word paragraph break (\r) and table cell/row markers (\x07, \x0B)
        $text = str_replace(["\r\n", "\r", "\x0B"], "\n", $text);
        $text = str_replace("\x07", ' ', $text);
        // Strip remaining ASCII control chars except \n and \t
        $text = preg_replace('/[\x00-\x08\x0C\x0E-\x1F\x7F]/', '', $text);
        return $text;
    }

    protected static function scanBinaryReadableText(string $raw): string
    {
        $parts = [];
        // Scan UTF-16LE printable sequences of >= 12 chars
        if (preg_match_all('/(?:[\x20-\x7E]\x00|\r\x00|\n\x00){12,}/', $raw, $m16)) {
            foreach ($m16[0] as $seq) {
                $decoded = trim((string) @mb_convert_encoding($seq, 'UTF-8', 'UTF-16LE'));
                if ($decoded !== '') {
                    $parts[] = $decoded;
                }
            }
        }
        if (empty($parts) && preg_match_all('/[\x20-\x7E\r\n\t]{16,}/', $raw, $m8)) {
            foreach ($m8[0] as $seq) {
                $t = trim($seq);
                if ($t !== '' && !preg_match('/^(?:Root Entry|WordDocument|1Table|0Table|SummaryInformation|DocumentSummaryInformation|Microsoft Word|Normal\.dotm?|Times New Roman|Calibri|Cambria|Arial)$/i', $t)) {
                    $parts[] = $t;
                }
            }
        }
        return implode("\n", $parts);
    }

    protected static function decodeTextEncoding(string $raw): string
    {
        if (str_starts_with($raw, "\xFF\xFE")) {
            return (string) @mb_convert_encoding(substr($raw, 2), 'UTF-8', 'UTF-16LE');
        }
        if (str_starts_with($raw, "\xFE\xFF")) {
            return (string) @mb_convert_encoding(substr($raw, 2), 'UTF-8', 'UTF-16BE');
        }
        if (mb_check_encoding($raw, 'UTF-8')) {
            return $raw;
        }
        return (string) @mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
    }

    protected static function splitCleanLines(string $text): array
    {
        $lines = [];
        foreach (preg_split("/\r\n|\r|\n/", $text) as $rawLine) {
            $stripped = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $rawLine);
            $clean = trim(preg_replace('/[ \t]+/', ' ', (string) $stripped));
            if ($clean !== '') {
                $lines[] = $clean;
            }
        }
        return $lines;
    }
}
