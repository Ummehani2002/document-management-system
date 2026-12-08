<?php

namespace App\Services;

use Smalot\PdfParser\Parser as SmalotPdfParser;
use Spatie\PdfToText\Pdf;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Extract searchable / classification text from PDFs.
 * Prefers pdftotext; falls back to PHP PdfParser, then local OCR
 * (Tesseract binary or Node tesseract.js) for image-only pages.
 */
class PdfFirstPageOcrService
{
    public const SEARCH_MAX_CHARS = 500000;

    /** Pages for Smalot fallback (pdftotext uses the whole document when available). */
    public const SEARCH_MAX_PAGES = 80;

    /** Skip Smalot above this size — it loads the whole PDF and can OOM on Cloud. */
    public const SMALOT_MAX_BYTES = 5_000_000;

    /**
     * Broader extraction for keyword search (full doc + OCR when the text layer is thin).
     */
    public function extractTextForSearch(string $pdfPath): string
    {
        $layer = $this->mergeText(
            $this->extractEmbeddedText($pdfPath),
            $this->extractAcroFormText($pdfPath)
        );

        $needsOcr = $this->shouldSupplementWithOcr($layer)
            || ($this->looksLikeSubjectForm($layer) && ! $this->textYieldsFormSubject($layer));
        if ($this->isUsableText($layer) && ! $needsOcr) {
            return $this->limitText($layer);
        }

        $ocrPages = ($this->looksLikeSubjectForm($layer) && ! $this->textYieldsFormSubject($layer))
            ? 1
            : max(1, (int) config('ocr.search_pages', 10));
        $ocr = $this->extractWithLocalOcr($pdfPath, $ocrPages);

        return $this->limitText($this->mergeText($layer, $ocr));
    }

    /**
     * Fast first-page text for Auto Upload folder choice. Does not run Tesseract.
     */
    public function extractFastText(string $pdfPath): string
    {
        $text = $this->extractWithPdftotextPageRange($pdfPath, 1, 2);
        if (trim($text) !== '') {
            return $text;
        }

        $text = $this->extractWithPdftotextPageRange($pdfPath, 1, 3);

        return trim($text);
    }

    /**
     * Text extraction used for classification:
     * first page attempts, then a broader whole-document parser fallback.
     */
    public function extractTextForClassification(string $pdfPath): string
    {
        $text = $this->extractWithPdftotextPageRange($pdfPath, 1, 2);
        if (trim($text) === '') {
            $text = $this->extractWithPdftotextPageRange($pdfPath, 1, 3);
        }
        if (trim($text) === '') {
            $smalot = $this->extractWithSmalot($pdfPath, 3);
            if (trim($smalot) !== '') {
                $text = $smalot;
            }
        }

        $text = $this->mergeText($text, $this->extractAcroFormText($pdfPath));

        if (
            ! $this->textYieldsFormSubject($text)
            && ($this->shouldSupplementWithOcr($text) || $this->looksLikeSubjectForm($text) || trim($text) === '')
        ) {
            // Page 2 often holds Subject / Submittal Ref on Consultant Review sheets.
            $ocr = $this->extractWithLocalOcr($pdfPath, 2);
            $text = $this->mergeText($text, $ocr);
        }

        if (trim($text) !== '') {
            return $this->limitText($text, 20000);
        }

        return $this->limitText($this->extractFirstPageText($pdfPath), 20000);
    }

    /**
     * Render page 1 to a PNG/JPEG payload for vision extraction.
     *
     * @return array{base64:string, mime:string}|null
     */
    public function firstPageImageBase64(string $pdfPath): ?array
    {
        return $this->pageImageBase64($pdfPath, 1);
    }

    /**
     * Render a specific PDF page for vision extraction (1-based).
     * Used when Consultant Review / stamp sheets put Subject on page 2.
     *
     * @return array{base64:string, mime:string}|null
     */
    public function pageImageBase64(string $pdfPath, int $page = 1): ?array
    {
        if (! is_file($pdfPath)) {
            return null;
        }

        $page = max(1, min(5, $page));
        $tempDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'dms_page_'.bin2hex(random_bytes(4));
        if (! @mkdir($tempDir) && ! is_dir($tempDir)) {
            return null;
        }

        try {
            $imageBase = $tempDir.DIRECTORY_SEPARATOR.'page'.$page;
            // Balanced DPI for Cloud memory while keeping Title/Subject readable for AI.
            $png = $this->renderPageToPng($pdfPath, $tempDir, $imageBase, $page, 130);
            if ($png === null || ! is_file($png)) {
                $jpegs = $this->extractEmbeddedJpegs($pdfPath, $tempDir, $page);
                $png = $jpegs[$page - 1] ?? null;
            }
            if ($png === null || ! is_file($png)) {
                return null;
            }

            $compressed = $this->compressImageForVision($png, $tempDir.DIRECTORY_SEPARATOR.'vision.jpg');
            $path = $compressed ?? $png;
            $bytes = file_get_contents($path);
            if ($bytes === false || $bytes === '') {
                return null;
            }

            $mime = str_ends_with(strtolower($path), '.jpg') || str_ends_with(strtolower($path), '.jpeg')
                ? 'image/jpeg'
                : 'image/png';

            return [
                'base64' => base64_encode($bytes),
                'mime' => $mime,
            ];
        } catch (\Throwable $e) {
            \Log::debug('PdfOcr: pageImageBase64 failed', ['page' => $page, 'error' => $e->getMessage()]);

            return null;
        } finally {
            foreach (glob($tempDir.DIRECTORY_SEPARATOR.'*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($tempDir);
        }
    }

    /**
     * Downscale/JPEG-compress a page image so vision payloads fit small Cloud instances.
     */
    protected function compressImageForVision(string $sourcePath, string $destJpeg): ?string
    {
        $maxEdge = 1280;
        $quality = 72;

        if (class_exists(\Imagick::class)) {
            try {
                $im = new \Imagick($sourcePath);
                $im->setImageBackgroundColor('white');
                if (method_exists($im, 'mergeImageLayers')) {
                    $im = $im->mergeImageLayers(\Imagick::LAYERMETHOD_FLATTEN);
                }
                $w = $im->getImageWidth();
                $h = $im->getImageHeight();
                if ($w > $maxEdge || $h > $maxEdge) {
                    $im->thumbnailImage($maxEdge, $maxEdge, true);
                }
                $im->setImageFormat('jpeg');
                $im->setImageCompressionQuality($quality);
                $im->writeImage($destJpeg);
                $im->clear();
                $im->destroy();

                return is_file($destJpeg) ? $destJpeg : null;
            } catch (\Throwable $e) {
                \Log::debug('PdfOcr: vision compress Imagick failed', ['error' => $e->getMessage()]);
            }
        }

        if (function_exists('imagecreatefromstring')) {
            $raw = @file_get_contents($sourcePath);
            if ($raw === false || $raw === '') {
                return null;
            }
            $src = @imagecreatefromstring($raw);
            if ($src === false) {
                return null;
            }
            $w = imagesx($src);
            $h = imagesy($src);
            $scale = min(1, $maxEdge / max($w, $h, 1));
            $nw = max(1, (int) round($w * $scale));
            $nh = max(1, (int) round($h * $scale));
            $dst = imagecreatetruecolor($nw, $nh);
            $white = imagecolorallocate($dst, 255, 255, 255);
            imagefilledrectangle($dst, 0, 0, $nw, $nh, $white);
            imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
            $ok = imagejpeg($dst, $destJpeg, $quality);
            imagedestroy($src);
            imagedestroy($dst);

            return $ok && is_file($destJpeg) ? $destJpeg : null;
        }

        return null;
    }

    public function extractFirstPageText(string $pdfPath): string
    {
        $text = $this->extractWithPdftotext($pdfPath);

        if (trim($text) !== '') {
            return $text;
        }

        return $this->extractWithLocalOcr($pdfPath, 1);
    }

    /**
     * True when a thin/junk text layer should not block real OCR of the scan.
     */
    public function shouldSupplementWithOcr(string $text): bool
    {
        $trimmed = trim($text);
        if ($trimmed === '') {
            return true;
        }

        $minChars = max(50, (int) config('ocr.min_text_layer_chars', 400));
        $compact = preg_replace('/\s+/', '', $trimmed) ?? '';
        if (mb_strlen($compact) < $minChars) {
            return true;
        }

        preg_match_all('/[A-Za-z]{3,}/u', $trimmed, $words);

        return count($words[0] ?? []) < 12;
    }

    /**
     * @return array{pdftotext: bool, pdftoppm: bool, tesseract: bool, node: bool, tesseract_js: bool, imagick: bool}
     */
    public function toolStatus(): array
    {
        return [
            'pdftotext' => $this->binary('pdftotext', 'OCR_PDFTOTEXT_BINARY', 'pdftotext_binary') !== null,
            'pdftoppm' => $this->binary('pdftoppm', 'OCR_PDFTOPPM_BINARY', 'pdftoppm_binary') !== null,
            'tesseract' => $this->tesseractBinary() !== null,
            'node' => $this->nodeBinary() !== null,
            'tesseract_js' => is_file(base_path('node_modules/tesseract.js/package.json')),
            'imagick' => class_exists(\Imagick::class),
        ];
    }

    public function canOcrImages(): bool
    {
        if ($this->tesseractBinary() !== null) {
            return true;
        }

        return $this->nodeBinary() !== null
            && is_file(base_path('node_modules/tesseract.js/package.json'));
    }

    protected function extractEmbeddedText(string $pdfPath): string
    {
        $text = $this->extractWithPdftotextAll($pdfPath);
        if ($this->isUsableText($text) && ! $this->shouldSupplementWithOcr($text)) {
            return $text;
        }

        $range = $this->extractWithPdftotextPageRange($pdfPath, 1, self::SEARCH_MAX_PAGES);
        if ($this->isUsableText($range) && mb_strlen($range) > mb_strlen($text)) {
            $text = $range;
        }

        $smalot = $this->extractWithSmalot($pdfPath);
        if ($this->isUsableText($smalot) && mb_strlen($smalot) > mb_strlen($text)) {
            $text = $smalot;
        }

        return $text;
    }

    protected function extractWithLocalOcr(string $pdfPath, int $maxPages): string
    {
        if (! $this->canOcrImages()) {
            \Log::info('PdfOcr: no local OCR engine (install tesseract or npm tesseract.js)');

            return '';
        }

        $tempDir = sys_get_temp_dir().'/dms_ocr_'.substr(md5($pdfPath.microtime(true)), 0, 10);
        if (! @mkdir($tempDir, 0700, true) && ! is_dir($tempDir)) {
            return '';
        }

        $cleanup = function () use ($tempDir) {
            if (! is_dir($tempDir)) {
                return;
            }
            foreach (glob($tempDir.'/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($tempDir);
        };

        try {
            $pages = max(1, min(20, $maxPages));
            $chunks = [];

            for ($page = 1; $page <= $pages; $page++) {
                $imageBase = $tempDir.'/page'.$page;
                $png = $this->renderPageToPng($pdfPath, $tempDir, $imageBase, $page);
                if (! $png) {
                    break;
                }
                $text = $this->ocrImage($png);
                if (trim($text) !== '') {
                    $chunks[] = $text;
                }
            }

            if ($chunks !== []) {
                return trim(implode("\n\n", $chunks));
            }

            // Scanned PDFs often embed one JPEG per page — OCR those without pdftoppm/Ghostscript.
            foreach ($this->extractEmbeddedJpegs($pdfPath, $tempDir, $pages) as $jpeg) {
                $text = $this->ocrImage($jpeg);
                if (trim($text) !== '') {
                    $chunks[] = $text;
                }
            }

            return trim(implode("\n\n", $chunks));
        } finally {
            $cleanup();
        }
    }

    protected function ocrImage(string $imagePath): string
    {
        $tesseract = $this->tesseractBinary();
        if ($tesseract) {
            $out = $imagePath.'_out';
            $process = new Process([$tesseract, $imagePath, $out, '-l', 'eng']);
            $process->setTimeout(120);
            $process->run();
            $txtFile = $out.'.txt';
            if ($process->isSuccessful() && is_file($txtFile)) {
                $text = (string) file_get_contents($txtFile);
                @unlink($txtFile);

                return $text;
            }
        }

        $node = $this->nodeBinary();
        $script = base_path('scripts/ocr-image.mjs');
        if ($node && is_file($script) && is_file(base_path('node_modules/tesseract.js/package.json'))) {
            $process = new Process([$node, $script, $imagePath], base_path());
            $process->setTimeout(180);
            $process->run();
            if ($process->isSuccessful()) {
                return $process->getOutput();
            }
            \Log::debug('PdfOcr: tesseract.js failed', ['err' => $process->getErrorOutput()]);
        }

        return '';
    }

    /**
     * GAJ/Tanseeq/Arada inspection and submittal forms that store the subject in a labeled box.
     */
    public function looksLikeSubjectForm(string $text): bool
    {
        return (bool) preg_match(
            '/TITLE.{0,20}(?:DESCRIPTION|SUBJECT)|DESCRIPTION OF ITEM|DESCRIPTION OF MATERIAL|MATERIAL INSPECTION REQUEST|WORK INSPECTION REQUEST|MATERIAL (?:APPROVAL\s+)?SUBMITTAL|TECHNICAL SUBMISSION|MATERIAL APPROVAL REQUEST/i',
            $text
        );
    }

    /**
     * True when page text already contains a form subject (Title & Description, etc).
     * Uses a dummy filename so a title in the file name does not count.
     */
    public function textYieldsFormSubject(string $text): bool
    {
        if (trim($text) === '') {
            return false;
        }

        try {
            $meta = DocumentFilenameParser::extractReferenceAndSubject($text, 'document.pdf');

            return isset($meta['subject']) && $meta['subject'] !== '' && $meta['subject'] !== '—';
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Filled PDF form values often live in AcroForm widgets, not the text layer.
     */
    protected function extractAcroFormText(string $pdfPath): string
    {
        $size = is_file($pdfPath) ? (int) filesize($pdfPath) : 0;
        if ($size <= 0 || $size > 15_000_000) {
            return '';
        }

        $raw = @file_get_contents($pdfPath);
        if (! is_string($raw) || $raw === '') {
            return '';
        }

        $values = [];
        if (preg_match_all('/\/V\s*\(((?:\\\\.|[^\\\\)]){8,800})\)/', $raw, $matches)) {
            foreach ($matches[1] as $value) {
                $decoded = stripcslashes((string) $value);
                $decoded = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]+/', ' ', $decoded) ?? $decoded);
                if (strlen($decoded) < 8 || ! preg_match('/[A-Za-z]{3,}/', $decoded)) {
                    continue;
                }
                $values[] = $decoded;
            }
        }

        return trim(implode("\n", array_slice(array_unique($values), 0, 40)));
    }

    protected function extractWithPdftotextPageRange(string $pdfPath, int $fromPage, int $toPage): string
    {
        $from = max(1, $fromPage);
        $to = max($from, $toPage);
        foreach ([['-layout', '-f '.$from, '-l '.$to], ['-f '.$from, '-l '.$to]] as $options) {
            try {
                $text = $this->makePdfToText()
                    ->setPdf($pdfPath)
                    ->setOptions($options)
                    ->text();
                if (trim((string) $text) !== '') {
                    return (string) $text;
                }
            } catch (\Throwable $e) {
                \Log::debug('PdfFirstPageOcr: page-range pdftotext failed', [
                    'path' => $pdfPath,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return '';
    }

    protected function extractWithPdftotextAll(string $pdfPath): string
    {
        try {
            return $this->makePdfToText()->setPdf($pdfPath)->text();
        } catch (\Throwable $e) {
            \Log::debug('PdfFirstPageOcr: full pdftotext failed', ['path' => $pdfPath, 'error' => $e->getMessage()]);

            return '';
        }
    }

    protected function makePdfToText(): Pdf
    {
        $binary = $this->binary('pdftotext', 'OCR_PDFTOTEXT_BINARY', 'pdftotext_binary');

        return $binary ? new Pdf($binary) : new Pdf();
    }

    protected function extractWithPdftotext(string $pdfPath): string
    {
        try {
            return (new Pdf())
                ->setPdf($pdfPath)
                ->setOptions(['-f 1', '-l 1'])
                ->text();
        } catch (\Throwable $e) {
            \Log::debug('PdfFirstPageOcr: pdftotext failed', ['path' => $pdfPath, 'error' => $e->getMessage()]);

            return '';
        }
    }

    /**
     * Pure-PHP fallback (works when pdftotext/poppler is not installed on the host).
     * Skips large files to avoid exhausting memory on Laravel Cloud.
     */
    protected function extractWithSmalot(string $pdfPath, ?int $maxPages = null): string
    {
        $size = is_file($pdfPath) ? (int) filesize($pdfPath) : 0;
        if ($size <= 0 || $size > self::SMALOT_MAX_BYTES) {
            \Log::debug('PdfFirstPageOcr: skipping smalot (file too large or missing)', [
                'path' => $pdfPath,
                'size' => $size,
            ]);

            return '';
        }

        $memoryLimit = ini_get('memory_limit');
        try {
            @ini_set('memory_limit', '512M');

            $parser = new SmalotPdfParser();
            $pdf = $parser->parseFile($pdfPath);
            $pages = $pdf->getPages();
            if ($pages === []) {
                return '';
            }

            $limit = $maxPages ?? self::SEARCH_MAX_PAGES;
            $chunks = [];
            foreach (array_slice($pages, 0, max(1, $limit)) as $page) {
                $chunks[] = (string) $page->getText();
            }

            return trim(implode("\n", $chunks));
        } catch (\Throwable $e) {
            \Log::debug('PdfFirstPageOcr: smalot pdfparser failed', [
                'path' => $pdfPath,
                'error' => $e->getMessage(),
            ]);

            return '';
        } finally {
            if (is_string($memoryLimit) && $memoryLimit !== '') {
                @ini_set('memory_limit', $memoryLimit);
            }
            gc_collect_cycles();
        }
    }

    protected function isUsableText(string $text): bool
    {
        $trimmed = trim($text);
        if ($trimmed === '') {
            return false;
        }

        return mb_strlen(preg_replace('/\s+/', '', $trimmed) ?? '') >= 12;
    }

    protected function mergeText(string $layer, string $ocr): string
    {
        $layer = trim($layer);
        $ocr = trim($ocr);
        if ($layer === '') {
            return $ocr;
        }
        if ($ocr === '') {
            return $layer;
        }
        if (mb_stripos($ocr, $layer) !== false) {
            return $ocr;
        }

        return $layer."\n\n".$ocr;
    }

    protected function limitText(string $text, int $max = self::SEARCH_MAX_CHARS): string
    {
        $text = trim($text);
        if ($text === '') {
            return '';
        }

        if (mb_strlen($text) <= $max) {
            return $text;
        }

        return mb_substr($text, 0, $max);
    }

    protected function renderPageToPng(string $pdfPath, string $tempDir, string $imagePath, int $page, int $dpi = 160): ?string
    {
        $page = max(1, $page);
        $dpi = max(72, min(200, $dpi));

        $pdftoppm = $this->binary('pdftoppm', 'OCR_PDFTOPPM_BINARY', 'pdftoppm_binary');
        if ($pdftoppm) {
            $process = new Process([
                $pdftoppm, '-jpeg', '-f', (string) $page, '-l', (string) $page, '-r', (string) $dpi,
                $pdfPath, $imagePath,
            ]);
            $process->setTimeout(60);
            $process->run();
            if ($process->isSuccessful()) {
                foreach ([
                    $imagePath.'-'.$page.'.jpg',
                    $imagePath.'-'.sprintf('%02d', $page).'.jpg',
                    $imagePath.'-'.$page.'.jpeg',
                    $imagePath.'-'.$page.'.png',
                    $imagePath.'-'.sprintf('%02d', $page).'.png',
                ] as $png) {
                    if (is_file($png)) {
                        return $png;
                    }
                }
                $found = array_merge(glob($tempDir.'/*.jpg') ?: [], glob($tempDir.'/*.png') ?: []);
                if (! empty($found[0])) {
                    return $found[0];
                }
            }
        }

        if (class_exists(\Imagick::class)) {
            try {
                $png = $tempDir.'/imagick-'.$page.'.jpg';
                $im = new \Imagick();
                $im->setResolution($dpi, $dpi);
                $im->readImage($pdfPath.'['.($page - 1).']');
                $im->setImageBackgroundColor('white');
                if (method_exists($im, 'mergeImageLayers')) {
                    $im = $im->mergeImageLayers(\Imagick::LAYERMETHOD_FLATTEN);
                }
                $im->setImageFormat('jpeg');
                $im->setImageCompressionQuality(75);
                $im->writeImage($png);
                $im->clear();
                $im->destroy();
                if (is_file($png)) {
                    return $png;
                }
            } catch (\Throwable $e) {
                \Log::debug('PdfOcr: Imagick render failed', ['page' => $page, 'error' => $e->getMessage()]);
            }
        }

        foreach (['magick', 'convert'] as $magickCmd) {
            $bin = $this->findOnPath($magickCmd);
            if (! $bin) {
                continue;
            }
            $png = $tempDir.'/magick-'.$page.'.jpg';
            $process = new Process([
                $bin, $pdfPath.'['.($page - 1).']',
                '-density', (string) $dpi,
                '-quality', '75',
                $png,
            ]);
            $process->setTimeout(60);
            $process->run();
            if ($process->isSuccessful() && is_file($png)) {
                return $png;
            }
        }

        return null;
    }

    /**
     * Pull page images from scanned PDFs (raw JPEG or FlateDecode+DCTDecode Sharp scans).
     *
     * @return list<string>
     */
    protected function extractEmbeddedJpegs(string $pdfPath, string $tempDir, int $max): array
    {
        $size = is_file($pdfPath) ? (int) filesize($pdfPath) : 0;
        if ($size <= 0 || $size > 40 * 1024 * 1024) {
            return [];
        }

        $binary = file_get_contents($pdfPath);
        if (! is_string($binary) || $binary === '') {
            return [];
        }

        $paths = $this->extractRawJpegMarkers($binary, $tempDir, $max);
        if ($paths !== []) {
            return $paths;
        }

        return $this->extractFlateDctJpegs($binary, $tempDir, $max);
    }

    /**
     * @return list<string>
     */
    protected function extractRawJpegMarkers(string $binary, string $tempDir, int $max): array
    {
        $paths = [];
        $offset = 0;
        $length = strlen($binary);
        while (count($paths) < $max && $offset < $length) {
            $start = strpos($binary, "\xFF\xD8\xFF", $offset);
            if ($start === false) {
                break;
            }
            $end = strpos($binary, "\xFF\xD9", $start + 3);
            if ($end === false) {
                break;
            }
            $jpeg = substr($binary, $start, $end - $start + 2);
            $offset = $end + 2;
            if (strlen($jpeg) < 20000) {
                continue;
            }
            $path = $tempDir.'/embed-'.count($paths).'.jpg';
            file_put_contents($path, $jpeg);
            $paths[] = $path;
        }

        return $paths;
    }

    /**
     * Sharp/scanner PDFs often wrap JPEG pages as /Filter [/FlateDecode /DCTDecode].
     *
     * @return list<string>
     */
    protected function extractFlateDctJpegs(string $binary, string $tempDir, int $max): array
    {
        $paths = [];
        $offset = 0;
        $length = strlen($binary);

        while (count($paths) < $max && $offset < $length) {
            $streamPos = strpos($binary, 'stream', $offset);
            if ($streamPos === false) {
                break;
            }

            $dictStart = strrpos(substr($binary, max(0, $streamPos - 800), min(800, $streamPos)), '<<');
            if ($dictStart === false) {
                $offset = $streamPos + 6;

                continue;
            }
            $dictStart = max(0, $streamPos - 800) + $dictStart;
            $dict = substr($binary, $dictStart, $streamPos - $dictStart);
            $offset = $streamPos + 6;

            if (
                stripos($dict, '/DCTDecode') === false
                && ! (stripos($dict, '/Subtype') !== false && stripos($dict, '/Image') !== false && stripos($dict, '/FlateDecode') !== false)
            ) {
                continue;
            }

            $dataStart = $streamPos + 6;
            if (isset($binary[$dataStart]) && $binary[$dataStart] === "\r") {
                $dataStart++;
            }
            if (isset($binary[$dataStart]) && $binary[$dataStart] === "\n") {
                $dataStart++;
            }

            $endPos = strpos($binary, 'endstream', $dataStart);
            if ($endPos === false) {
                break;
            }

            $raw = substr($binary, $dataStart, $endPos - $dataStart);
            if (str_ends_with($raw, "\r\n")) {
                $raw = substr($raw, 0, -2);
            } elseif (str_ends_with($raw, "\n") || str_ends_with($raw, "\r")) {
                $raw = substr($raw, 0, -1);
            }

            $jpeg = null;
            if (str_starts_with($raw, "\xFF\xD8\xFF")) {
                $jpeg = $raw;
            } elseif (stripos($dict, '/FlateDecode') !== false) {
                $inflated = $this->inflatePdfFlate($raw);
                if ($inflated !== null) {
                    $jpgStart = strpos($inflated, "\xFF\xD8\xFF");
                    if ($jpgStart !== false) {
                        $jpgEnd = strrpos($inflated, "\xFF\xD9");
                        $jpeg = $jpgEnd !== false
                            ? substr($inflated, $jpgStart, $jpgEnd - $jpgStart + 2)
                            : substr($inflated, $jpgStart);
                    }
                }
            }

            if (! is_string($jpeg) || strlen($jpeg) < 20000) {
                continue;
            }

            $path = $tempDir.'/flate-dct-'.count($paths).'.jpg';
            file_put_contents($path, $jpeg);
            $paths[] = $path;
            $offset = $endPos + 9;
        }

        return $paths;
    }

    protected function inflatePdfFlate(string $data): ?string
    {
        $try = @gzuncompress($data);
        if (is_string($try) && $try !== '') {
            return $try;
        }

        $try = @gzinflate($data);
        if (is_string($try) && $try !== '') {
            return $try;
        }

        if (strlen($data) > 2) {
            $try = @gzinflate(substr($data, 2));
            if (is_string($try) && $try !== '') {
                return $try;
            }
        }

        return null;
    }

    protected function tesseractBinary(): ?string
    {
        return $this->binary('tesseract', 'OCR_TESSERACT_BINARY', 'tesseract_binary', [
            'C:\\Program Files\\Tesseract-OCR\\tesseract.exe',
            'C:\\Program Files (x86)\\Tesseract-OCR\\tesseract.exe',
        ]);
    }

    protected function nodeBinary(): ?string
    {
        $recorded = trim((string) @file_get_contents(storage_path('app/ocr-node-path.txt')));
        if ($recorded !== '' && is_file($recorded)) {
            return $recorded;
        }

        $configured = $this->binary('node', 'OCR_NODE_BINARY', 'node_binary', [
            base_path('bin/runtime-node'),
            base_path('bin/runtime-node.exe'),
            '/usr/local/bin/node',
            '/usr/bin/node',
            '/opt/nodejs/bin/node',
        ]);
        if ($configured) {
            return $configured;
        }

        return $this->findOnPath('node') ?: $this->findOnPath('node.exe');
    }

    /**
     * @param  list<string>  $extraPaths
     */
    protected function binary(string $name, string $envKey, string $configKey, array $extraPaths = []): ?string
    {
        $configured = trim((string) (config('ocr.'.$configKey) ?: env($envKey, '')));
        if ($configured !== '' && is_file($configured)) {
            return $configured;
        }

        foreach ($extraPaths as $path) {
            if (is_file($path)) {
                return $path;
            }
        }

        return $this->findOnPath($name);
    }

    protected function findOnPath(string $name): ?string
    {
        $finder = new ExecutableFinder();

        return $finder->find($name);
    }
}
