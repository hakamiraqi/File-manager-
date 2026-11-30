<?php

namespace App\Services\Pdf;

use App\Models\File;
use App\Services\LibreOfficeConverter;
use App\Services\Ocr\OcrEngine;
use App\Services\Office\OnlyOffice;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * PDF tools (2026-11-12, phase 2 of the WPS study): merge, split, organise, rotate, compress,
 * protect / unlock, watermark, page numbers and conversions. Every tool works on copies in a
 * temp folder with the programs the server already has — qpdf, Poppler, ImageMagick,
 * Ghostscript, LibreOffice and the office editor — on the VPS and on the offline Windows server
 * (where the programs sit next to the app). A tool whose program is missing is reported as
 * unavailable rather than failing.
 *
 * Each tool returns the files it made: [['path' => temp path, 'name' => suggested name], …].
 */
class PdfTools
{
    public const TOOLS = [
        'merge', 'split', 'organize', 'rotate', 'compress', 'protect', 'unlock',
        'watermark', 'numbers', 'to_images', 'images_to_pdf', 'office_to_pdf', 'to_word', 'to_text',
        // Phase 3 (2026-11-12)
        'header_footer', 'crop', 'redact', 'repair', 'remove_blank', 'extract_images',
        // Phase 4
        'to_excel', 'to_pptx',
    ];

    public const IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp', 'gif', 'bmp', 'tif', 'tiff', 'heic'];

    public function __construct(
        private readonly OcrEngine $ocr,
        private readonly LibreOfficeConverter $libre,
        private readonly OnlyOffice $office,
    ) {}

    // ------------------------------------------------------------------ programs

    public function qpdf(): ?string
    {
        return $this->ocr->qpdf();
    }

    public function pdftoppm(): ?string
    {
        return $this->ocr->pdftoppm();
    }

    public function magick(): ?string
    {
        // On Windows «convert» is the system's disk tool, never ImageMagick.
        return $this->ocr->magick() ?? (PHP_OS_FAMILY === 'Windows' ? null : $this->which('convert', 'convert'));
    }

    public function poppler(string $name): ?string
    {
        $ppm = $this->pdftoppm();
        if ($ppm) {
            $sibling = dirname($ppm).DIRECTORY_SEPARATOR.$name.(PHP_OS_FAMILY === 'Windows' ? '.exe' : '');
            if (is_file($sibling)) {
                return $sibling;
            }
        }

        return $this->which($name, $name);
    }

    public function ghostscript(): ?string
    {
        $configured = config('services.pdf.gs');
        if ($configured && is_file($configured)) {
            return $configured;
        }
        // The offline Windows server carries its own copy next to the app.
        foreach ([base_path('../ghostscript/bin/gswin64c.exe'), base_path('../ghostscript/bin/gswin32c.exe')] as $bundled) {
            if (is_file($bundled)) {
                return realpath($bundled) ?: $bundled;
            }
        }

        return $this->which('gs', PHP_OS_FAMILY === 'Windows' ? 'gswin64c' : 'gs');
    }

    /** Which tools this server can run. @return array<string, bool> */
    public function capabilities(): array
    {
        $qpdf = $this->qpdf() !== null;
        $magick = $this->magick() !== null;
        $officeConvert = $this->libre->available() || $this->office->enabled();

        return [
            'merge' => $qpdf,
            'split' => $qpdf,
            'organize' => $qpdf,
            'rotate' => $qpdf,
            'compress' => $qpdf,
            'protect' => $qpdf,
            'unlock' => $qpdf,
            'watermark' => $qpdf && $magick,
            'numbers' => $qpdf && $this->poppler('pdfinfo') !== null,
            'to_images' => $this->pdftoppm() !== null,
            'images_to_pdf' => $magick,
            'office_to_pdf' => $officeConvert,
            'to_word' => $this->poppler('pdftotext') !== null || $this->office->enabled(),
            'to_text' => $this->poppler('pdftotext') !== null,
            'header_footer' => $qpdf && $magick,
            'crop' => $qpdf && $this->pdftoppm() !== null && $this->poppler('pdfinfo') !== null,
            'redact' => $qpdf && $magick && $this->pdftoppm() !== null,
            'repair' => $qpdf,
            'remove_blank' => $qpdf && $this->pdftoppm() !== null,
            'extract_images' => $this->poppler('pdfimages') !== null,
            'to_excel' => $this->poppler('pdftotext') !== null,
            'to_pptx' => $this->pdftoppm() !== null,
            // Inputs other than PDF in «merge».
            'merge_images' => $magick,
            'merge_office' => $officeConvert,
        ];
    }

    // ------------------------------------------------------------------ inputs

    public static function kindOf(File $file): string
    {
        $ext = strtolower((string) $file->extension);
        if ($ext === 'pdf' || $file->mime_type === 'application/pdf') {
            return 'pdf';
        }
        if (in_array($ext, self::IMAGE_EXTENSIONS, true) || str_starts_with((string) $file->mime_type, 'image/')) {
            return 'image';
        }
        if (in_array($ext, ['doc', 'docx', 'odt', 'rtf', 'txt', 'xls', 'xlsx', 'ods', 'csv', 'ppt', 'pptx', 'odp', 'ppsx'], true)) {
            return 'office';
        }

        return 'other';
    }

    /** The PDF to work from: its searchable copy when one was made, so results stay copyable. */
    public function pdfPath(File $file): string
    {
        return $file->searchablePdf() ?? $file->disk()->path($file->path);
    }

    /** Any supported file as a PDF in $dir (images and office files are converted). */
    public function asPdf(File $file, string $dir): string
    {
        $kind = self::kindOf($file);
        if ($kind === 'pdf') {
            return $this->pdfPath($file);
        }
        $out = $dir.'/in-'.$file->id.'-'.Str::random(6).'.pdf';
        if ($kind === 'image') {
            $this->imagesToPdf([$file->disk()->path($file->path)], $out);

            return $out;
        }
        if ($kind === 'office') {
            $this->officeToPdf($file, $out);

            return $out;
        }
        throw new RuntimeException(__('«:name» is not a PDF, an image or an office document.', ['name' => $file->name]));
    }

    public function pageCount(string $pdf): int
    {
        $r = $this->run([$this->need($this->qpdf(), 'qpdf'), '--show-npages', $pdf], 60, [0, 3]);

        return max(0, (int) trim($r));
    }

    // ------------------------------------------------------------------ tools

    /** @param list<string> $pdfs */
    public function merge(array $pdfs, string $out): void
    {
        $this->run([$this->need($this->qpdf(), 'qpdf'), '--empty', '--pages', ...$pdfs, '--', $out], 900, [0, 3]);
    }

    /**
     * Pages chosen from one PDF, in the given order, each turned by 0/90/180/270.
     *
     * @param  list<array{0:int,1:int}>  $pages  [page number, rotation]
     */
    public function organize(string $pdf, array $pages, string $out): void
    {
        $qpdf = $this->need($this->qpdf(), 'qpdf');
        $list = self::compactRange(array_map(fn ($p) => (int) $p[0], $pages));
        $args = [$qpdf, '--empty', '--pages', $pdf, $list, '--'];
        $turns = [];
        foreach ($pages as $i => $p) {
            $deg = ((int) $p[1] % 360 + 360) % 360;
            if ($deg) {
                $turns[$deg][] = $i + 1;
            }
        }
        foreach ($turns as $deg => $at) {
            $args[] = '--rotate=+'.$deg.':'.self::compactRange($at);
        }
        $args[] = $out;
        $this->run($args, 900, [0, 3]);
    }

    /** One file per range: "1-3", "4", "7-z". */
    public function extract(string $pdf, string $range, string $out): void
    {
        $this->run([$this->need($this->qpdf(), 'qpdf'), '--empty', '--pages', $pdf, $range, '--', $out], 600, [0, 3]);
    }

    public function rotate(string $pdf, int $degrees, string $which, string $out): void
    {
        $range = match ($which) {
            'odd' => '1-z:odd',
            'even' => '1-z:even',
            default => '1-z',
        };
        $this->run([$this->need($this->qpdf(), 'qpdf'), $pdf, '--rotate=+'.(((int) $degrees % 360 + 360) % 360).':'.$range, '--', $out], 600, [0, 3]);
    }

    /** low: barely visible change; medium: e-book quality; high: smallest (screen). */
    public function compress(string $pdf, string $level, string $out): void
    {
        if ($gs = $this->ghostscript()) {
            $setting = ['low' => '/printer', 'medium' => '/ebook', 'high' => '/screen'][$level] ?? '/ebook';
            $this->run([
                $gs, '-q', '-dNOPAUSE', '-dBATCH', '-dSAFER', '-sDEVICE=pdfwrite', '-dCompatibilityLevel=1.6',
                '-dPDFSETTINGS='.$setting, '-dDetectDuplicateImages=true', '-dCompressFonts=true',
                '-sOutputFile='.$out, $pdf,
            ], 1800);
            if (is_file($out) && filesize($out) > 0) {
                return;
            }
        }
        // Without Ghostscript: re-pack the file's own streams (smaller, never lower quality).
        $this->run([
            $this->need($this->qpdf(), 'qpdf'), $pdf, '--object-streams=generate', '--compress-streams=y',
            '--recompress-flate', '--compression-level=9', '--remove-unreferenced-resources=yes', '--', $out,
        ], 900, [0, 3]);
    }

    /** AES-256 with the reader's password; optionally no printing, copying or changes. */
    public function protect(string $pdf, string $password, array $deny, string $out, string $dir): void
    {
        $owner = Str::random(32);
        $args = ['--encrypt', $password, $owner, '256'];
        if (in_array('print', $deny, true)) {
            $args[] = '--print=none';
        }
        if (in_array('copy', $deny, true)) {
            $args[] = '--extract=n';
        }
        if (in_array('modify', $deny, true)) {
            $args[] = '--modify=none';
        }
        $args[] = '--';
        // The password goes through a file, not the command line (other processes can read that).
        $argFile = $dir.'/args-'.Str::random(8);
        file_put_contents($argFile, implode("\n", [$pdf, ...$args, $out]));
        try {
            $this->run([$this->need($this->qpdf(), 'qpdf'), '@'.$argFile], 600, [0, 3]);
        } finally {
            @unlink($argFile);
        }
    }

    public function unlock(string $pdf, string $password, string $out, string $dir): void
    {
        $pass = $dir.'/pw-'.Str::random(8);
        file_put_contents($pass, $password);
        try {
            $r = Process::timeout(600)->run([$this->need($this->qpdf(), 'qpdf'), '--password-file='.$pass, '--decrypt', $pdf, $out]);
        } finally {
            @unlink($pass);
        }
        if (! in_array($r->exitCode(), [0, 3], true)) {
            if (str_contains($r->errorOutput(), 'password')) {
                throw new PdfToolException(__('The password is incorrect.'));
            }
            throw new PdfToolException(__('The file could not be opened: :error', ['error' => Str::limit(trim($r->errorOutput()), 200)]));
        }
    }

    public function isEncrypted(string $pdf): bool
    {
        $r = Process::timeout(60)->run([$this->need($this->qpdf(), 'qpdf'), '--is-encrypted', $pdf]);

        return $r->exitCode() === 0;
    }

    /**
     * A picture (drawn in the browser, so Arabic text is shaped correctly, or the reader's logo)
     * laid over or under every page, fitted to each page.
     */
    public function watermark(string $pdf, string $png, bool $under, string $pages, string $out, string $dir): void
    {
        $mark = $dir.'/mark.pdf';
        $this->run([$this->need($this->magick(), 'ImageMagick'), $png, $mark], 300);
        $args = [$this->need($this->qpdf(), 'qpdf'), $pdf, $under ? '--underlay' : '--overlay', $mark, '--repeat=1'];
        if ($pages === 'first') {
            $args[] = '--to=1';
        } elseif ($pages === 'odd' || $pages === 'even') {
            $args[] = '--to=1-z:'.$pages;
        }
        $args[] = '--';
        $args[] = $out;
        $this->run($args, 900, [0, 3]);
    }

    /**
     * Page numbers drawn as real text (sharp at any zoom, Helvetica), at the chosen corner.
     * $format: "n", "n / N", "- n -", "Page n of N".
     */
    public function numbers(string $pdf, array $o, string $out, string $dir): void
    {
        $sizes = $this->pageSizes($pdf);
        $total = count($sizes);
        $start = max(1, (int) ($o['start'] ?? 1));
        $from = max(1, (int) ($o['from'] ?? 1)); // first numbered page
        $font = min(36, max(6, (int) ($o['size'] ?? 11)));
        $pos = (string) ($o['position'] ?? 'bottom-center');
        $margin = 24;

        $objects = [];
        $kids = [];
        $add = function (string $body) use (&$objects) {
            $objects[] = $body;

            return count($objects);
        };
        $format = (string) ($o['format'] ?? 'n');
        $arabic = str_starts_with($format, 'ar');
        if ($arabic) {
            // Arabic-Indic digits and «صفحة … من …» need their own glyphs: a tiny font
            // (digits and the joined letter forms only) is embedded and written by glyph number.
            $ttf = (string) file_get_contents(resource_path('fonts/filenest-digits.ttf'));
            $fileId = $add('<< /Length '.strlen($ttf).' /Length1 '.strlen($ttf)." >>\nstream\n".$ttf."\nendstream");
            $descId = $add("<< /Type /FontDescriptor /FontName /FileNestDigits /Flags 4 /FontBBox [-10 -244 774 742] /ItalicAngle 0 /Ascent 928 /Descent -236 /CapHeight 729 /StemV 80 /FontFile2 {$fileId} 0 R >>");
            $w = '';
            foreach (self::DIGIT_GLYPHS as [$gid, $adv]) {
                $w .= $gid.' ['.round($adv * 1000 / 2048).'] ';
            }
            $cidId = $add("<< /Type /Font /Subtype /CIDFontType2 /BaseFont /FileNestDigits /CIDSystemInfo << /Registry (Adobe) /Ordering (Identity) /Supplement 0 >> /FontDescriptor {$descId} 0 R /CIDToGIDMap /Identity /DW 600 /W [ {$w}] >>");
            $fontId = $add("<< /Type /Font /Subtype /Type0 /BaseFont /FileNestDigits /Encoding /Identity-H /DescendantFonts [{$cidId} 0 R] >>");
        } else {
            $fontId = $add('<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>');
        }
        $pagesId = $add(''); // filled in at the end
        foreach ($sizes as $i => [$w, $h]) {
            $n = $i + 1;
            $text = '';
            if ($n >= $from) {
                $num = $start + $n - $from;
                $last = $start + $total - $from;
                $ar = fn (int $v) => strtr((string) $v, ['0' => '٠', '1' => '١', '2' => '٢', '3' => '٣', '4' => '٤', '5' => '٥', '6' => '٦', '7' => '٧', '8' => '٨', '9' => '٩']);
                // Arabic lines are written as they are seen, left to right: the page being read
                // is on the right, and the words are in their joined forms, last letter first.
                $text = match ($format) {
                    'n/N' => "{$num} / {$last}",
                    '-n-' => "- {$num} -",
                    'page' => "Page {$num} of {$last}",
                    'ar' => $ar($num),
                    'ar/N' => $ar($last).' / '.$ar($num),
                    'ar-page' => $ar($last)." \u{FEE6}\u{FEE3} ".$ar($num)." \u{FE94}\u{FEA4}\u{FED4}\u{FEBB}",
                    default => (string) $num,
                };
            }
            $tw = ($arabic ? $this->glyphWidth($text) : $this->helveticaWidth($text)) * $font;
            [$v, $hz] = array_pad(explode('-', $pos, 2), 2, 'center');
            $x = match ($hz) {
                'left' => $margin,
                'right' => $w - $margin - $tw,
                default => ($w - $tw) / 2,
            };
            $y = $v === 'top' ? $h - $margin - $font : $margin;
            $shown = $arabic ? '<'.$this->glyphHex($text).'>' : '('.$text.')';
            $stream = $text === '' ? '' : sprintf('BT /F1 %d Tf 0.2 0.2 0.2 rg %.2F %.2F Td %s Tj ET', $font, $x, $y, $shown);
            $contentId = $add('<< /Length '.strlen($stream)." >>\nstream\n".$stream."\nendstream");
            $kids[] = $add(sprintf('<< /Type /Page /Parent %d 0 R /MediaBox [0 0 %.2F %.2F] /Resources << /Font << /F1 %d 0 R >> >> /Contents %d 0 R >>', $pagesId, $w, $h, $fontId, $contentId));
        }
        $objects[$pagesId - 1] = '<< /Type /Pages /Kids ['.implode(' ', array_map(fn ($k) => "$k 0 R", $kids)).'] /Count '.count($kids).' >>';
        $catalogId = $add("<< /Type /Catalog /Pages {$pagesId} 0 R >>");

        $pdfText = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $i => $body) {
            $offsets[] = strlen($pdfText);
            $pdfText .= ($i + 1)." 0 obj\n".$body."\nendobj\n";
        }
        $xref = strlen($pdfText);
        $pdfText .= 'xref'."\n0 ".(count($objects) + 1)."\n0000000000 65535 f \n";
        foreach ($offsets as $off) {
            $pdfText .= sprintf("%010d 00000 n \n", $off);
        }
        $pdfText .= 'trailer << /Size '.(count($objects) + 1)." /Root {$catalogId} 0 R >>\nstartxref\n{$xref}\n%%EOF\n";
        $overlay = $dir.'/numbers.pdf';
        file_put_contents($overlay, $pdfText);

        $this->run([$this->need($this->qpdf(), 'qpdf'), $pdf, '--overlay', $overlay, '--', $out], 900, [0, 3]);
    }

    /** @return list<array{0:float,1:float}> each page's shown width and height in points */
    public function pageSizes(string $pdf): array
    {
        $info = $this->need($this->poppler('pdfinfo'), 'pdfinfo');
        $r = $this->run([$info, '-f', '1', '-l', '100000', $pdf], 120);
        $sizes = [];
        $rot = [];
        foreach (preg_split('/\R/', $r) as $line) {
            if (preg_match('/^Page\s+(\d+)\s+size:\s+([\d.]+)\s+x\s+([\d.]+)/', $line, $m)) {
                $sizes[(int) $m[1]] = [(float) $m[2], (float) $m[3]];
            } elseif (preg_match('/^Page\s+(\d+)\s+rot:\s+(\d+)/', $line, $m)) {
                $rot[(int) $m[1]] = (int) $m[2];
            }
        }
        if (! $sizes) {
            throw new PdfToolException(__('The pages of the file could not be read.'));
        }
        ksort($sizes);
        $out = [];
        foreach ($sizes as $n => [$w, $h]) {
            // A page turned a quarter is numbered as it is shown.
            $out[] = (($rot[$n] ?? 0) % 180) ? [$h, $w] : [$w, $h];
        }

        return $out;
    }

    /** Every page as an image (png/jpg), in a zip. */
    public function toImages(string $pdf, string $format, int $dpi, string $out, string $dir): int
    {
        $prefix = $dir.'/page';
        $this->run([$this->need($this->pdftoppm(), 'pdftoppm'), '-r', (string) $dpi, $format === 'jpg' ? '-jpeg' : '-png', ...($format === 'jpg' ? ['-jpegopt', 'quality=88'] : []), $pdf, $prefix], 1800);
        $images = glob($prefix.'*.'.($format === 'jpg' ? 'jpg' : 'png')) ?: [];
        natsort($images);
        if (! $images) {
            throw new PdfToolException(__('No image was extracted from the file.'));
        }
        $zip = new \ZipArchive;
        if ($zip->open($out, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new PdfToolException(__('The zip file could not be created.'));
        }
        foreach (array_values($images) as $i => $img) {
            $zip->addFile($img, sprintf('page-%03d.%s', $i + 1, $format === 'jpg' ? 'jpg' : 'png'));
            $zip->setCompressionName(sprintf('page-%03d.%s', $i + 1, $format === 'jpg' ? 'jpg' : 'png'), \ZipArchive::CM_STORE);
        }
        $zip->close();

        return count($images);
    }

    /** @param list<string> $images in order */
    public function imagesToPdf(array $images, string $out): void
    {
        $magick = $this->need($this->magick(), 'ImageMagick');
        $args = [$magick];
        foreach ($images as $img) {
            $args[] = $img.'[0]'; // first frame of GIF/TIFF
        }
        // Phone photos are far bigger than a page needs (2026-11-12: an 8-photo PDF took half a
        // minute to open in the office editor on a phone): at most ~300 dpi on A4.
        array_push($args, '-auto-orient', '-resize', '2480x2480>', '-background', 'white', '-alpha', 'remove', '-alpha', 'off', '-quality', '85', $out);
        $this->run($args, 900);
    }

    public function officeToPdf(File $file, string $out): void
    {
        $ext = strtolower((string) $file->extension);
        if ($this->libre->available() && $this->libre->supports($ext) && $this->libre->toPdf($file->disk()->path($file->path), $out, $ext) && is_file($out)) {
            return;
        }
        if ($this->office->enabled()) {
            $bytes = $this->office->convert($file, 'pdf');
            if ($bytes !== null && str_starts_with($bytes, '%PDF')) {
                file_put_contents($out, $bytes);

                return;
            }
        }
        throw new PdfToolException(__('«:name» could not be converted to PDF on this server.', ['name' => $file->name]));
    }

    /** PDF to Word: the office editor's converter keeps the layout; otherwise the text, page by page. */
    public function toWord(File $file, string $pdf, string $out): string
    {
        if ($this->office->enabled()) {
            $bytes = $this->office->convert($file, 'docx');
            if ($bytes !== null && str_starts_with($bytes, 'PK')) {
                file_put_contents($out, $bytes);

                return 'layout';
            }
        }

        $word = new \PhpOffice\PhpWord\PhpWord;
        $word->setDefaultFontName('Arial');
        $word->setDefaultFontSize(12);
        $text = $this->toTextString($pdf);
        $pages = explode("\f", rtrim($text, "\f"));
        foreach ($pages as $i => $page) {
            $section = $word->addSection(['breakType' => 'nextPage']);
            foreach (preg_split('/\n\s*\n/u', trim($page)) as $para) {
                $para = trim(preg_replace('/[ \t]*\n[ \t]*/u', ' ', $para));
                if ($para === '') {
                    continue;
                }
                $rtl = (bool) preg_match('/\p{Arabic}/u', $para);
                $section->addText(htmlspecialchars($para, ENT_XML1), ['rtl' => $rtl], ['bidi' => $rtl, 'alignment' => $rtl ? 'right' : 'left', 'spaceAfter' => 120]);
            }
        }
        \PhpOffice\PhpWord\IOFactory::createWriter($word, 'Word2007')->save($out);

        return 'text';
    }

    public function toTextString(string $pdf): string
    {
        return $this->run([$this->need($this->poppler('pdftotext'), 'pdftotext'), '-enc', 'UTF-8', $pdf, '-'], 600);
    }

    /**
     * Pages from several PDFs (and blank pages) in any order, each turned.
     *
     * @param  list<string>  $sources  PDFs; index 0 is the main file
     * @param  list<array{0:int,1:int,2?:int}>  $pages  [page (0 = blank), rotation, source]
     */
    public function assemble(array $sources, array $pages, string $out, string $dir): void
    {
        $blank = null;
        $groups = []; // [file, [pages]] — neighbours from one file share one entry (short command line on Windows)
        $turns = [];
        foreach ($pages as $i => $p) {
            $n = (int) $p[0];
            if ($n === 0) {
                if ($blank === null) {
                    [$w, $h] = $this->pageSizes($sources[0])[0] ?? [595.28, 841.89];
                    $blank = $dir.'/blank.pdf';
                    file_put_contents($blank, self::blankPdf($w, $h));
                }
                [$file, $page] = [$blank, 1];
            } else {
                $file = $sources[(int) ($p[2] ?? 0)] ?? throw new PdfToolException(__('Unknown file in the order.'));
                $page = $n;
            }
            $last = count($groups) - 1;
            if ($last >= 0 && $groups[$last][0] === $file) {
                $groups[$last][1][] = $page;
            } else {
                $groups[] = [$file, [$page]];
            }
            $deg = ((int) ($p[1] ?? 0) % 360 + 360) % 360;
            if ($deg) {
                $turns[$deg][] = $i + 1;
            }
        }
        $args = [$this->need($this->qpdf(), 'qpdf'), '--empty', '--pages'];
        foreach ($groups as [$file, $list]) {
            array_push($args, $file, self::compactRange($list));
        }
        $args[] = '--';
        foreach ($turns as $deg => $at) {
            $args[] = '--rotate=+'.$deg.':'.self::compactRange($at);
        }
        $args[] = $out;
        $this->run($args, 900, [0, 3]);
    }

    /** [1,2,3,7,5,6] => "1-3,7,5-6" (order kept). */
    public static function compactRange(array $list): string
    {
        $parts = [];
        $start = $prev = null;
        foreach ($list as $n) {
            if ($prev !== null && $n === $prev + 1) {
                $prev = $n;
                continue;
            }
            if ($start !== null) {
                $parts[] = $start === $prev ? (string) $start : "{$start}-{$prev}";
            }
            $start = $prev = $n;
        }
        if ($start !== null) {
            $parts[] = $start === $prev ? (string) $start : "{$start}-{$prev}";
        }

        return implode(',', $parts);
    }

    public static function blankPdf(float $w, float $h): string
    {
        $objs = ['<< /Type /Catalog /Pages 2 0 R >>', '<< /Type /Pages /Kids [3 0 R] /Count 1 >>', sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] >>', $w, $h)];
        $out = "%PDF-1.4\n";
        $off = [];
        foreach ($objs as $i => $o) {
            $off[] = strlen($out);
            $out .= ($i + 1)." 0 obj\n{$o}\nendobj\n";
        }
        $x = strlen($out);
        $out .= "xref\n0 4\n0000000000 65535 f \n";
        foreach ($off as $o) {
            $out .= sprintf("%010d 00000 n \n", $o);
        }

        return $out."trailer << /Size 4 /Root 1 0 R >>\nstartxref\n{$x}\n%%EOF\n";
    }

    /** Rebuilds a damaged file (qpdf reconstructs its index; Ghostscript rewrites it when that is not enough). */
    public function repair(string $pdf, string $out): string
    {
        $r = Process::timeout(900)->run([$this->need($this->qpdf(), 'qpdf'), $pdf, $out]);
        if (in_array($r->exitCode(), [0, 3], true) && is_file($out) && filesize($out) > 0) {
            return $r->exitCode() === 3 ? 'fixed' : 'clean';
        }
        if ($gs = $this->ghostscript()) {
            $this->run([$gs, '-q', '-dNOPAUSE', '-dBATCH', '-dSAFER', '-sDEVICE=pdfwrite', '-sOutputFile='.$out, $pdf], 1800);
            if (is_file($out) && filesize($out) > 0) {
                return 'rewritten';
            }
        }
        throw new PdfToolException(__('The file could not be repaired; it may be badly damaged.'));
    }

    /** Every embedded picture, as it is stored in the file, in a zip. */
    public function extractImages(string $pdf, string $out, string $dir): int
    {
        $prefix = $dir.'/img';
        $this->run([$this->need($this->poppler('pdfimages'), 'pdfimages'), '-all', '-p', $pdf, $prefix], 1800);
        $images = array_values(array_filter(glob($prefix.'*') ?: [], 'is_file'));
        natsort($images);
        if (! $images) {
            throw new PdfToolException(__('There are no images in this file.'));
        }
        $zip = new \ZipArchive;
        $zip->open($out, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        foreach (array_values($images) as $img) {
            $zip->addFile($img, basename($img));
        }
        $zip->close();

        return count($images);
    }

    /**
     * Each page drawn small in grey (for finding blank pages and white margins).
     *
     * @return array<int, string> page number => png path
     */
    public function renderSmall(string $pdf, string $dir, int $dpi = 40, ?int $first = null, ?int $last = null): array
    {
        $prefix = $dir.'/small';
        $args = [$this->need($this->pdftoppm(), 'pdftoppm'), '-r', (string) $dpi, '-gray', '-png'];
        if ($first) {
            array_push($args, '-f', (string) $first, '-l', (string) ($last ?? $first));
        }
        array_push($args, $pdf, $prefix);
        $this->run($args, 1800);
        $pages = [];
        foreach (glob($prefix.'*.png') ?: [] as $f) {
            if (preg_match('/-(\d+)\.png$/', $f, $m)) {
                $pages[(int) $m[1]] = $f;
            }
        }
        ksort($pages);

        return $pages;
    }

    /** The box around everything printed on a small grey page, as fractions [x0, y0, x1, y1] (top-left origin), or null when blank. */
    public static function inkBox(string $png, int $threshold = 235): ?array
    {
        $im = @imagecreatefrompng($png);
        if (! $im) {
            return null;
        }
        $w = imagesx($im);
        $h = imagesy($im);
        $x0 = $w;
        $y0 = $h;
        $x1 = -1;
        $y1 = -1;
        $dark = 0;
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                if ((imagecolorat($im, $x, $y) & 0xFF) < $threshold) {
                    $dark++;
                    $x0 = min($x0, $x);
                    $x1 = max($x1, $x);
                    $y0 = min($y0, $y);
                    $y1 = max($y1, $y);
                }
            }
        }
        imagedestroy($im);
        // A few specks (scanner dust, a page number alone is more) still count as blank.
        if ($x1 < 0 || $dark < max(8, $w * $h * 0.0005)) {
            return null;
        }

        return [$x0 / $w, $y0 / $h, ($x1 + 1) / $w, ($y1 + 1) / $h];
    }

    /** Pages that have nothing printed on them. @return list<int> */
    public function blankPages(string $pdf, string $dir): array
    {
        $blank = [];
        foreach ($this->renderSmall($pdf, $dir, 30) as $n => $png) {
            if (self::inkBox($png) === null) {
                $blank[] = $n;
            }
            @unlink($png);
        }

        return $blank;
    }

    /**
     * Sets each page's visible area (CropBox). $margins are millimetres cut from each side
     * [top, right, bottom, left]; with $auto the white margins are found on every page
     * (keeping $margins as padding around what is printed).
     */
    public function crop(string $pdf, array $margins, bool $auto, string $which, string $out, string $dir): int
    {
        $qpdf = $this->need($this->qpdf(), 'qpdf');
        $mm = fn ($v) => max(0, (float) $v) * 72 / 25.4;
        [$top, $right, $bottom, $left] = array_map($mm, array_pad($margins, 4, 0));
        $boxes = $this->cropBoxes($pdf);
        $count = count($boxes);
        $small = $auto ? $this->renderSmall($pdf, $dir, 40) : [];

        $json = json_decode($this->run([$qpdf, '--json=2', '--json-key=pages', $pdf], 300));
        $objects = array_map(fn ($p) => $p->object, $json->pages ?? []);
        if (count($objects) !== $count) {
            throw new PdfToolException(__('The pages of the file could not be read.'));
        }
        $args = [$qpdf, '--json=2', '--json-key=qpdf'];
        foreach ($objects as $o) {
            $args[] = '--json-object='.$o;
        }
        $args[] = $pdf;
        $doc = json_decode($this->run($args, 300));
        $header = $doc->qpdf[0];
        $values = $doc->qpdf[1];

        $changed = new \stdClass;
        $done = 0;
        foreach ($objects as $i => $ref) {
            $n = $i + 1;
            if (($which === 'odd' && $n % 2 === 0) || ($which === 'even' && $n % 2 === 1) || ($which === 'first' && $n !== 1)) {
                continue;
            }
            [$x0, $y0, $x1, $y1, $rot] = $boxes[$i];
            // Sides as the reader sees them, turned back to the page's own (unrotated) sides.
            $side = match ($rot) {
                90 => ['t' => $left, 'r' => $top, 'b' => $right, 'l' => $bottom],
                180 => ['t' => $bottom, 'r' => $left, 'b' => $top, 'l' => $right],
                270 => ['t' => $right, 'r' => $bottom, 'b' => $left, 'l' => $top],
                default => ['t' => $top, 'r' => $right, 'b' => $bottom, 'l' => $left],
            };
            if ($auto) {
                $ink = isset($small[$n]) && $rot === 0 ? self::inkBox($small[$n]) : null;
                if ($ink === null) {
                    continue; // blank or turned page: left as it is
                }
                $w = $x1 - $x0;
                $h = $y1 - $y0;
                $nx0 = $x0 + $ink[0] * $w - $side['l'];
                $nx1 = $x0 + $ink[2] * $w + $side['r'];
                $ny1 = $y1 - $ink[1] * $h + $side['t'];
                $ny0 = $y1 - $ink[3] * $h - $side['b'];
            } else {
                $nx0 = $x0 + $side['l'];
                $nx1 = $x1 - $side['r'];
                $ny0 = $y0 + $side['b'];
                $ny1 = $y1 - $side['t'];
            }
            $nx0 = max($x0, $nx0);
            $ny0 = max($y0, $ny0);
            $nx1 = min($x1, $nx1);
            $ny1 = min($y1, $ny1);
            if ($auto) {
                // A page with one short line still keeps a readable frame around it.
                foreach ([[&$nx0, &$nx1, $x0, $x1], [&$ny0, &$ny1, $y0, $y1]] as [&$a, &$b, $lo, $hi]) {
                    if ($b - $a < 72) {
                        $mid = ($a + $b) / 2;
                        $a = max($lo, $mid - 36);
                        $b = min($hi, $mid + 36);
                    }
                }
                unset($a, $b);
            }
            if ($nx1 - $nx0 < 36 || $ny1 - $ny0 < 36) {
                throw new PdfToolException(__('The margins are larger than page :n.', ['n' => $n]));
            }
            $key = 'obj:'.$ref;
            $obj = $values->{$key};
            $obj->value->{'/CropBox'} = [round($nx0, 2), round($ny0, 2), round($nx1, 2), round($ny1, 2)];
            $changed->{$key} = $obj;
            $done++;
        }
        foreach ($small as $png) {
            @unlink($png);
        }
        if (! $done) {
            throw new PdfToolException(__('No page changed (no white margins to crop).'));
        }
        $upd = $dir.'/crop.json';
        file_put_contents($upd, json_encode(['qpdf' => [$header, $changed]], JSON_UNESCAPED_SLASHES));
        $this->run([$qpdf, $pdf, '--update-from-json='.$upd, $out], 900, [0, 3]);

        return $done;
    }

    /** @return list<array{0:float,1:float,2:float,3:float,4:int}> each page's CropBox and rotation */
    private function cropBoxes(string $pdf): array
    {
        $r = $this->run([$this->need($this->poppler('pdfinfo'), 'pdfinfo'), '-box', '-f', '1', '-l', '100000', $pdf], 120);
        $box = [];
        $rot = [];
        foreach (preg_split('/\R/', $r) as $line) {
            if (preg_match('/^Page\s+(\d+)\s+CropBox:\s+([-\d.]+)\s+([-\d.]+)\s+([-\d.]+)\s+([-\d.]+)/', $line, $m)) {
                $box[(int) $m[1]] = [(float) $m[2], (float) $m[3], (float) $m[4], (float) $m[5]];
            } elseif (preg_match('/^Page\s+(\d+)\s+rot:\s+(\d+)/', $line, $m)) {
                $rot[(int) $m[1]] = ((int) $m[2]) % 360;
            }
        }
        ksort($box);
        $out = [];
        foreach ($box as $n => [$a, $b, $c, $d]) {
            $out[] = [min($a, $c), min($b, $d), max($a, $c), max($b, $d), $rot[$n] ?? 0];
        }

        return $out;
    }

    /**
     * Blacks out areas for good: each page with boxes is redrawn as a picture with the boxes
     * burned in, so the text under them is gone from the file (not just covered).
     *
     * @param  array<int, list<array{0:float,1:float,2:float,3:float}>>  $boxes  page => boxes as fractions of the shown page (x, y, w, h; top-left)
     */
    public function redact(string $pdf, array $boxes, string $out, string $dir): int
    {
        $count = $this->pageCount($pdf);
        $magick = $this->need($this->magick(), 'ImageMagick');
        $dpi = 200;
        $replaced = [];
        foreach ($boxes as $n => $list) {
            $n = (int) $n;
            if ($n < 1 || $n > $count || ! $list) {
                continue;
            }
            $prefix = $dir."/red-{$n}";
            $this->run([$this->need($this->pdftoppm(), 'pdftoppm'), '-r', (string) $dpi, '-png', '-singlefile', '-f', (string) $n, '-l', (string) $n, $pdf, $prefix], 600);
            $png = $prefix.'.png';
            $im = @imagecreatefrompng($png) ?: throw new PdfToolException(__('Page :n could not be rendered.', ['n' => $n]));
            $w = imagesx($im);
            $h = imagesy($im);
            $black = imagecolorallocate($im, 0, 0, 0);
            foreach ($list as $b) {
                [$x, $y, $bw, $bh] = array_map('floatval', $b);
                imagefilledrectangle($im, (int) floor($x * $w), (int) floor($y * $h), (int) ceil(($x + $bw) * $w), (int) ceil(($y + $bh) * $h), $black);
            }
            imagepng($im, $png);
            imagedestroy($im);
            $page = $prefix.'.pdf';
            $this->run([$magick, '-units', 'PixelsPerInch', '-density', (string) $dpi, $png, '-quality', '92', '-compress', 'jpeg', $page], 600);
            @unlink($png);
            // The page is a picture now: its remaining words are read again and laid invisibly
            // under it, so the copy stays searchable and copyable (never the hidden parts).
            if ($this->ocr->available() && count($replaced) < 40) {
                try {
                    $read = $prefix.'-text.pdf';
                    $r = $this->ocr->recognize($page, 'pdf', \App\Services\Ocr\OcrSettings::get('ocr_languages') ?: 'ara+eng', 180, 1, null, $read);
                    if (($r['searchable'] ?? false) && is_file($read)) {
                        $page = $read;
                    }
                } catch (\Throwable) {
                    // Without the text layer the page is still correctly blacked out.
                }
            }
            $replaced[$n] = $page;
        }
        if (! $replaced) {
            throw new PdfToolException(__('Mark areas to redact first.'));
        }
        $args = [$this->need($this->qpdf(), 'qpdf'), '--empty', '--pages'];
        $from = 1;
        ksort($replaced);
        foreach ($replaced as $n => $page) {
            if ($n > $from) {
                array_push($args, $pdf, $from === $n - 1 ? (string) $from : $from.'-'.($n - 1));
            }
            array_push($args, $page, '1');
            $from = $n + 1;
        }
        if ($from <= $count) {
            array_push($args, $pdf, $from.'-'.$count);
        }
        array_push($args, '--', $out);
        $this->run($args, 900, [0, 3]);

        return count($replaced);
    }

    /**
     * PDF to Excel: each page's text laid out as on the page (pdftotext -layout), cut into
     * columns where there are wide gaps, one sheet per page; numbers stay numbers. Arabic
     * tables keep their right-to-left column order.
     *
     * @return int sheets
     */
    public function toExcel(string $pdf, string $out): int
    {
        $text = $this->run([$this->need($this->poppler('pdftotext'), 'pdftotext'), '-layout', '-enc', 'UTF-8', $pdf, '-'], 900);
        $pages = explode("\f", rtrim($text, "\f"));
        $sheets = [];
        $all = [];
        foreach ($pages as $i => $page) {
            $rows = [];
            foreach (preg_split('/\R/u', $page) as $line) {
                if (trim($line) === '') {
                    continue;
                }
                $cells = preg_split('/\s{2,}/u', trim($line));
                if (preg_match('/\p{Arabic}/u', $line)) {
                    $cells = array_reverse($cells);
                }
                $rows[] = array_map(fn ($c) => self::cellValue($c), $cells);
            }
            if (! $rows) {
                continue;
            }
            $sheets[__('Page :n', ['n' => $i + 1])] = $rows;
            array_push($all, ...$rows);
            $all[] = [];
        }
        if (! $sheets) {
            throw new PdfToolException(__('The file has no text or tables; if it is scanned images, wait until text recognition reads it.'));
        }
        // Very long files: one sheet with every page, one after the other.
        OfficeWriter::xlsx(count($sheets) > 200 ? [__('All') => $all] : $sheets, $out);

        return min(count($sheets), 200);
    }

    private static function cellValue(string $c): string|int|float
    {
        $c = trim($c);
        $plain = str_replace([',', '٬'], '', strtr($c, ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9', '٫' => '.']));
        if (preg_match('/^-?\d{1,15}$/', $plain)) {
            return (int) $plain;
        }
        if (preg_match('/^-?\d+\.\d+$/', $plain)) {
            return (float) $plain;
        }

        return $c;
    }

    /** PDF to PowerPoint: each page a slide (a sharp picture of the page), its text kept with it. */
    public function toPptx(string $pdf, string $out, string $dir): int
    {
        $count = $this->pageCount($pdf);
        if ($count > 300) {
            throw new PdfToolException(__('The file has more than 300 pages; split it first.'));
        }
        $prefix = $dir.'/slide';
        $this->run([$this->need($this->pdftoppm(), 'pdftoppm'), '-r', '144', '-jpeg', '-jpegopt', 'quality=85', $pdf, $prefix], 1800);
        $images = glob($prefix.'*.jpg') ?: [];
        natsort($images);
        $images = array_values($images);
        if (! $images) {
            throw new PdfToolException(__('The pages of the file could not be rendered.'));
        }
        [$w, $h] = getimagesize($images[0]) ?: [1, 1.414];
        $notes = [];
        if ($this->poppler('pdftotext')) {
            $notes = explode("\f", $this->toTextString($pdf));
        }
        OfficeWriter::pptx($images, $h / max(1, $w), $out, $notes);

        return count($images);
    }

    /** A small real PDF with one line of text per page (self-test and tests). */
    public static function samplePdf(int $pages = 3): string
    {
        $objs = ['<< /Type /Catalog /Pages 2 0 R >>', '', '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>'];
        $kids = [];
        for ($i = 1; $i <= $pages; $i++) {
            $stream = "BT /F1 24 Tf 72 720 Td (Hello page {$i}) Tj ET";
            $objs[] = '<< /Length '.strlen($stream)." >>\nstream\n{$stream}\nendstream";
            $content = count($objs);
            $objs[] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 3 0 R >> >> /Contents {$content} 0 R >>";
            $kids[] = count($objs).' 0 R';
        }
        $objs[1] = '<< /Type /Pages /Kids ['.implode(' ', $kids).'] /Count '.$pages.' >>';
        $out = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objs as $i => $o) {
            $offsets[] = strlen($out);
            $out .= ($i + 1)." 0 obj\n{$o}\nendobj\n";
        }
        $x = strlen($out);
        $out .= "xref\n0 ".(count($objs) + 1)."\n0000000000 65535 f \n";
        foreach ($offsets as $off) {
            $out .= sprintf("%010d 00000 n \n", $off);
        }

        return $out.'trailer << /Size '.(count($objs) + 1)." /Root 1 0 R >>\nstartxref\n{$x}\n%%EOF\n";
    }

    // ------------------------------------------------------------------ helpers

    private function run(array $args, int $timeout, array $ok = [0]): string
    {
        $r = Process::timeout($timeout)->run($args);
        if (! in_array($r->exitCode(), $ok, true)) {
            $err = trim($r->errorOutput() ?: $r->output());
            if (str_contains($err, 'password') || str_contains($err, 'encrypted')) {
                throw new PdfToolException(__('The file is password-protected. Remove the protection first with the «Remove password» tool.'));
            }
            throw new PdfToolException(__('The operation failed: :error', ['error' => Str::limit($err, 200)]));
        }

        return $r->output();
    }

    private function need(?string $bin, string $name): string
    {
        if ($bin === null) {
            throw new PdfToolException(__('This tool is not available on this server (:name).', ['name' => $name]));
        }

        return $bin;
    }

    private function which(string $key, string $name): ?string
    {
        return Cache::remember('filenest.pdf.bin.'.$key, 600, function () use ($name) {
            $r = Process::run(PHP_OS_FAMILY === 'Windows' ? ['where', $name] : ['which', $name]);
            $line = trim(strtok($r->output(), "\r\n") ?: '');

            return $r->successful() && $line !== '' ? $line : null;
        });
    }

    /** resources/fonts/filenest-digits.ttf (a subset of DejaVu Sans): code point => [glyph, advance of 2048]. */
    private const DIGIT_GLYPHS = [0x0020 => [1, 651], 0x002D => [2, 739], 0x002F => [3, 690], 0x0030 => [4, 1303], 0x0031 => [5, 1303], 0x0032 => [6, 1303], 0x0033 => [7, 1303],
        0x0034 => [8, 1303], 0x0035 => [9, 1303], 0x0036 => [10, 1303], 0x0037 => [11, 1303], 0x0038 => [12, 1303], 0x0039 => [13, 1303], 0x0660 => [14, 1100], 0x0661 => [15, 1100],
        0x0662 => [16, 1100], 0x0663 => [17, 1100], 0x0664 => [18, 1100], 0x0665 => [19, 1100], 0x0666 => [20, 1100], 0x0667 => [21, 1100], 0x0668 => [22, 1100], 0x0669 => [23, 1100],
        0xFE94 => [25, 1098], 0xFEA4 => [26, 1322], 0xFEBB => [27, 1739], 0xFED4 => [28, 1036], 0xFEE3 => [29, 1097], 0xFEE6 => [30, 1559]];

    private function glyphHex(string $text): string
    {
        $hex = '';
        foreach (mb_str_split($text) as $ch) {
            $hex .= sprintf('%04X', self::DIGIT_GLYPHS[mb_ord($ch)][0] ?? 1);
        }

        return $hex;
    }

    private function glyphWidth(string $text): float
    {
        $sum = 0;
        foreach (mb_str_split($text) as $ch) {
            $sum += self::DIGIT_GLYPHS[mb_ord($ch)][1] ?? 651;
        }

        return $sum / 2048;
    }

    /** Helvetica advance widths (per 1 pt of font size) for the characters page numbers use. */
    private function helveticaWidth(string $text): float
    {
        $w = ['0' => 556, '1' => 556, '2' => 556, '3' => 556, '4' => 556, '5' => 556, '6' => 556, '7' => 556, '8' => 556, '9' => 556,
            ' ' => 278, '-' => 333, '/' => 278, 'P' => 667, 'a' => 556, 'g' => 556, 'e' => 556, 'o' => 556, 'f' => 278];
        $sum = 0;
        foreach (str_split($text) as $c) {
            $sum += $w[$c] ?? 556;
        }

        return $sum / 1000;
    }
}
