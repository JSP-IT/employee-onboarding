<?php

namespace Tests\Unit;

use App\Reports\PdfDocument;
use PHPUnit\Framework\TestCase;

class PdfDocumentTest extends TestCase
{
    public function test_it_writes_a_valid_pdf_structure(): void
    {
        $pdf = new PdfDocument('Report (draft)');
        $pdf->text(50, 60, 'Hello');
        $pdf->addPage();
        $pdf->text(50, 60, 'Page two');
        $pdf->footer('Left', 'Page {page} of {pages}');
        $output = $pdf->output();

        $this->assertStringStartsWith('%PDF-1.4', $output);
        $this->assertStringEndsWith("%%EOF\n", $output);
        $this->assertStringContainsString('/Count 2', $output);
        $this->assertStringContainsString('/Title (Report \\(draft\\))', $output);

        // Every cross-reference offset points at the start of its object.
        preg_match('/startxref\n(\d+)/', $output, $start);
        $xref = substr($output, (int) $start[1]);
        preg_match_all('/^(\d{10}) 00000 n $/m', $xref, $offsets);
        foreach ($offsets[1] as $index => $offset) {
            $this->assertMatchesRegularExpression('/^'.($index + 1).' 0 obj/', substr($output, (int) $offset, 12));
        }

        $content = $this->contents($output);
        $this->assertStringContainsString('(Hello) Tj', $content[0]);
        $this->assertStringContainsString('(Page 1 of 2) Tj', $content[0]);
        $this->assertStringContainsString('(Page 2 of 2) Tj', $content[1]);
    }

    public function test_text_is_encoded_and_escaped(): void
    {
        $pdf = new PdfDocument('Ä');
        $pdf->text(50, 60, "Hyvä työ (ok) \\ 5 € – \u{1F600}\nnext");
        $content = $this->contents($pdf->output())[0];

        $expected = '('.mb_convert_encoding('Hyvä työ \\(ok\\) \\\\ 5 € – ? next', 'Windows-1252', 'UTF-8').') Tj';
        $this->assertStringContainsString($expected, $content);
    }

    public function test_widths_and_wrapping_use_the_font_metrics(): void
    {
        $pdf = new PdfDocument('Test');

        $this->assertEqualsWithDelta(11.1, $pdf->width('iiiii', 10), 0.001); // i is 222/1000 em wide
        $this->assertSame(5.56, $pdf->width('a', 10));
        $this->assertSame(5.56, $pdf->width('ä', 10));
        $this->assertGreaterThan($pdf->width('Bold'), $pdf->width('Bold', 10, true));

        $lines = $pdf->wrap('The quick brown fox jumps over the lazy dog', 80, 10);
        $this->assertGreaterThan(1, count($lines));
        foreach ($lines as $line) {
            $this->assertLessThanOrEqual(80, $pdf->width($line, 10));
        }
        $this->assertSame('The quick brown fox jumps over the lazy dog', implode(' ', $lines));

        $this->assertSame(['First', 'Second'], $pdf->wrap("First\nSecond", 200));
        $long = $pdf->wrap(str_repeat('W', 40), 50, 10);
        $this->assertSame(str_repeat('W', 40), implode('', $long));
        $this->assertSame([''], $pdf->wrap('', 100));
    }

    /** @return list<string> the decompressed content stream of each page */
    private function contents(string $pdf): array
    {
        preg_match_all('/stream\n(.*?)\nendstream/s', $pdf, $matches);

        return array_map(fn (string $stream) => (string) gzuncompress($stream), $matches[1]);
    }
}
