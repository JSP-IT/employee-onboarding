<?php

namespace App\Reports;

/**
 * A small PDF 1.4 writer for A4 reports: text in the standard Helvetica fonts (Windows-1252 characters, which cover
 * Finnish and English), lines and filled rectangles. Coordinates are in points from the top-left corner of the page.
 * The fonts are not embedded; every PDF reader provides Helvetica.
 */
final class PdfDocument
{
    public const WIDTH = 595.28;

    public const HEIGHT = 841.89;

    /** Advance widths (1/1000 em) of Windows-1252 characters 32–255, from the Adobe font metrics of the standard fonts. */
    private const WIDTHS = [
        0 => [278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 278, 278, 584, 584, 584, 556, 1015, 667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 278, 278, 278, 469, 556, 333, 556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556, 556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500, 334, 260, 334, 584, 350, 556, 350, 222, 556, 333, 1000, 556, 556, 333, 1000, 667, 333, 1000, 350, 611, 350, 350, 222, 222, 333, 333, 350, 556, 1000, 333, 1000, 500, 333, 944, 350, 500, 667, 278, 333, 556, 556, 556, 556, 260, 556, 333, 737, 370, 556, 584, 333, 737, 333, 400, 584, 333, 333, 333, 556, 537, 278, 333, 333, 365, 556, 834, 834, 834, 611, 667, 667, 667, 667, 667, 667, 1000, 722, 667, 667, 667, 667, 278, 278, 278, 278, 722, 722, 778, 778, 778, 778, 778, 584, 778, 722, 722, 722, 722, 667, 667, 611, 556, 556, 556, 556, 556, 556, 889, 500, 556, 556, 556, 556, 278, 278, 278, 278, 556, 556, 556, 556, 556, 556, 556, 584, 611, 556, 556, 556, 556, 500, 556, 500],
        1 => [278, 333, 474, 556, 556, 889, 722, 238, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 333, 333, 584, 584, 584, 611, 975, 722, 722, 722, 722, 667, 611, 778, 722, 278, 556, 722, 611, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 333, 278, 333, 584, 556, 333, 556, 611, 556, 611, 556, 333, 611, 611, 278, 278, 556, 278, 889, 611, 611, 611, 611, 389, 556, 333, 611, 556, 778, 556, 556, 500, 389, 280, 389, 584, 350, 556, 350, 278, 556, 500, 1000, 556, 556, 333, 1000, 667, 333, 1000, 350, 611, 350, 350, 278, 278, 500, 500, 350, 556, 1000, 333, 1000, 556, 333, 944, 350, 500, 667, 278, 333, 556, 556, 556, 556, 280, 556, 333, 737, 370, 556, 584, 333, 737, 333, 400, 584, 333, 333, 333, 611, 556, 278, 333, 333, 365, 556, 834, 834, 834, 611, 722, 722, 722, 722, 722, 722, 1000, 722, 667, 667, 667, 667, 278, 278, 278, 278, 722, 722, 778, 778, 778, 778, 778, 584, 778, 722, 722, 722, 722, 667, 667, 611, 556, 556, 556, 556, 556, 556, 889, 556, 556, 556, 556, 556, 278, 278, 278, 278, 611, 611, 611, 611, 611, 611, 611, 584, 611, 611, 611, 611, 611, 556, 611, 556],
    ];

    /** @var list<string> content stream of each page */
    private array $pages = [];

    /** @var list<array{string, string}> left and right footer text */
    private array $footers = [];

    public function __construct(private readonly string $title, private readonly string $producer = 'Employee Onboarding')
    {
        $this->addPage();
    }

    public function addPage(): void
    {
        $this->pages[] = '';
    }

    public function pageCount(): int
    {
        return count($this->pages);
    }

    /** Draws one line of text with its baseline at $y. */
    public function text(float $x, float $y, string $text, float $size = 10, bool $bold = false, string $color = '#0f172a'): void
    {
        $encoded = self::encode($text);
        if ($encoded === '') {
            return;
        }
        $this->write(sprintf('BT %s rg /%s %.2F Tf %.2F %.2F Td (%s) Tj ET',
            self::rgb($color), $bold ? 'F2' : 'F1', $size, $x, self::HEIGHT - $y, self::escape($encoded)));
    }

    /** Draws text so that it ends at $right. */
    public function textRight(float $right, float $y, string $text, float $size = 10, bool $bold = false, string $color = '#0f172a'): void
    {
        $this->text($right - $this->width($text, $size, $bold), $y, $text, $size, $bold, $color);
    }

    public function line(float $x1, float $y1, float $x2, float $y2, string $color = '#cbd5e1', float $width = 0.75): void
    {
        $this->write(sprintf('%s RG %.2F w %.2F %.2F m %.2F %.2F l S',
            self::rgb($color), $width, $x1, self::HEIGHT - $y1, $x2, self::HEIGHT - $y2));
    }

    /** A filled rectangle; $y is the top edge. */
    public function rect(float $x, float $y, float $width, float $height, string $fill): void
    {
        $this->write(sprintf('%s rg %.2F %.2F %.2F %.2F re f', self::rgb($fill), $x, self::HEIGHT - $y - $height, $width, $height));
    }

    public function width(string $text, float $size = 10, bool $bold = false): float
    {
        $units = 0;
        foreach (str_split(self::encode($text)) as $char) {
            $code = ord($char);
            $units += $code >= 32 ? self::WIDTHS[$bold ? 1 : 0][$code - 32] : 0;
        }

        return $units * $size / 1000;
    }

    /**
     * Breaks text into lines no wider than $maxWidth. Line breaks in the text are kept; a word longer than a line is
     * split.
     *
     * @return list<string>
     */
    public function wrap(string $text, float $maxWidth, float $size = 10, bool $bold = false): array
    {
        $lines = [];
        foreach (preg_split('/\R/u', trim($text)) ?: [] as $paragraph) {
            $line = '';
            foreach (preg_split('/\s+/u', trim($paragraph), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
                $candidate = $line === '' ? $word : "{$line} {$word}";
                if ($this->width($candidate, $size, $bold) <= $maxWidth) {
                    $line = $candidate;

                    continue;
                }
                if ($line !== '') {
                    $lines[] = $line;
                }
                while ($this->width($word, $size, $bold) > $maxWidth && mb_strlen($word) > 1) {
                    $fit = mb_strlen($word) - 1;
                    while ($fit > 1 && $this->width(mb_substr($word, 0, $fit), $size, $bold) > $maxWidth) {
                        $fit--;
                    }
                    $lines[] = mb_substr($word, 0, $fit);
                    $word = mb_substr($word, $fit);
                }
                $line = $word;
            }
            $lines[] = $line;
        }

        return $lines === [] ? [''] : $lines;
    }

    /** Footer text for every page; "{page}" and "{pages}" in the right text are replaced with the page numbers. */
    public function footer(string $left, string $right): void
    {
        $this->footers = [[$left, $right]];
    }

    public function output(): string
    {
        $count = count($this->pages);
        foreach ($this->pages as $index => $content) {
            foreach ($this->footers as [$left, $right]) {
                $this->pages[$index] .= $this->footerContent($left, strtr($right, ['{page}' => $index + 1, '{pages}' => $count]));
            }
        }

        // Objects: 1 catalog, 2 page tree, 3 and 4 fonts, 5 info, then a page and its content for each page.
        $objects = [];
        $kids = [];
        foreach ($this->pages as $index => $content) {
            $pageId = 6 + $index * 2;
            $kids[] = "{$pageId} 0 R";
            $stream = function_exists('gzcompress') ? (string) gzcompress($content) : $content;
            $filter = function_exists('gzcompress') ? ' /Filter /FlateDecode' : '';
            $objects[$pageId] = sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents %d 0 R >>', self::WIDTH, self::HEIGHT, $pageId + 1);
            $objects[$pageId + 1] = '<< /Length '.strlen($stream).$filter." >>\nstream\n{$stream}\nendstream";
        }
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[2] = '<< /Type /Pages /Kids ['.implode(' ', $kids).'] /Count '.$count.' >>';
        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
        $objects[5] = sprintf('<< /Title (%s) /Producer (%s) /CreationDate (D:%s) >>',
            self::escape(self::encode($this->title)), self::escape(self::encode($this->producer)), gmdate('YmdHis').'Z');
        ksort($objects);

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= "{$id} 0 obj\n{$body}\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= 'xref'."\n".'0 '.(count($objects) + 1)."\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        return $pdf.'trailer'."\n".'<< /Size '.(count($objects) + 1).' /Root 1 0 R /Info 5 0 R >>'."\nstartxref\n{$xref}\n%%EOF\n";
    }

    private function footerContent(string $left, string $right): string
    {
        $saved = $this->pages;
        $this->pages = [''];
        $y = self::HEIGHT - 28;
        $this->line(50, $y - 12, self::WIDTH - 50, $y - 12);
        $this->text(50, $y, $left, 8, false, '#64748b');
        $this->textRight(self::WIDTH - 50, $y, $right, 8, false, '#64748b');
        $content = $this->pages[0];
        $this->pages = $saved;

        return $content;
    }

    private function write(string $operator): void
    {
        $this->pages[array_key_last($this->pages)] .= $operator."\n";
    }

    /** UTF-8 to Windows-1252; characters outside it become "?" and control characters are removed. */
    private static function encode(string $text): string
    {
        $text = (string) preg_replace('/[\x00-\x1F\x7F]/u', ' ', $text);

        return (string) mb_convert_encoding($text, 'Windows-1252', 'UTF-8');
    }

    private static function escape(string $text): string
    {
        return strtr($text, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)']);
    }

    private static function rgb(string $hex): string
    {
        [$r, $g, $b] = sscanf(ltrim($hex, '#'), '%02x%02x%02x') ?? [0, 0, 0];

        return sprintf('%.3F %.3F %.3F', $r / 255, $g / 255, $b / 255);
    }
}
