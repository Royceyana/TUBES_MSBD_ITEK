<?php

namespace App\Support;

/**
 * Pembuat PDF laporan sederhana tanpa library tambahan (A4 portrait, font Helvetica bawaan PDF).
 * Dipakai oleh laporan owner (penjualan, laba kotor, stok): judul, periode, lalu tabel polos
 * dengan header berulang di tiap halaman dan nomor halaman.
 *
 *   $pdf = new PdfReport('Laporan Penjualan', ['Periode: ...', 'Dicetak: ...']);
 *   $pdf->table($kolom, $baris, $totalAtauNull);
 *   $pdf->output();   // string biner PDF
 */
class PdfReport
{
    private const PW = 595.28;   // lebar A4 (pt)

    private const PH = 841.89;   // tinggi A4 (pt)

    private const MX = 42.0;     // margin kiri/kanan

    private const TOP = 42.0;    // margin atas

    private const BOTTOM = 58.0; // ruang bawah untuk footer

    // Palet sederhana (hitam-putih)
    private const INK = '000000';

    private const GRAY = '555555';

    private const HEAD = 'E6E6E6';

    private const TOTAL = 'F2F2F2';

    /** Lebar karakter Helvetica (per 1000 em) untuk ASCII 32..126. */
    private const W_REG = [278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 278, 278, 584, 584, 584, 556, 1015, 667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 278, 278, 278, 469, 556, 333, 556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556, 556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500, 334, 260, 334, 584];

    /** Lebar karakter Helvetica-Bold untuk ASCII 32..126. */
    private const W_BOLD = [278, 333, 474, 556, 556, 889, 722, 238, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 333, 333, 584, 584, 584, 611, 975, 722, 722, 722, 722, 667, 611, 778, 722, 278, 556, 722, 611, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 333, 278, 333, 584, 556, 333, 556, 611, 556, 611, 556, 333, 611, 611, 278, 278, 556, 278, 889, 611, 611, 611, 611, 389, 556, 333, 611, 556, 778, 556, 556, 500, 389, 280, 389, 584];

    /** @var array<int, string> isi (operator grafis) per halaman */
    private array $pages = [];

    private int $cur = -1;

    private float $y = 0.0;

    /** @param array<int, string> $meta baris keterangan di bawah judul (periode, dsb.) */
    public function __construct(private string $title, private array $meta = [])
    {
        $this->newPage(true);
    }

    // ---------------------------------------------------------------- API publik

    /** Judul bagian kecil di atas tabel. */
    public function heading(string $text): void
    {
        $this->ensure(50);
        $this->y += 4;
        $this->text(self::MX, $this->y + 10, $text, 'F2', 10.5, self::INK);
        $this->y += 18;
    }

    /** Pesan untuk laporan tanpa data. */
    public function empty(string $text): void
    {
        $this->ensure(30);
        $this->text(self::MX, $this->y + 10, $text, 'F1', 10, self::GRAY);
        $this->y += 24;
    }

    /**
     * Tabel polos dengan header berulang di setiap halaman.
     *
     * @param  array<int, array{0: string, 1: float|int, 2?: string}>  $cols  [judul, bobot lebar, rata: l|r|c]
     * @param  array<int, array<int, string>>  $rows
     * @param  array<int, string>|null  $total  baris total (tebal)
     */
    public function table(array $cols, array $rows, ?array $total = null): void
    {
        $avail = self::PW - 2 * self::MX;
        $sum = array_sum(array_column($cols, 1));
        $widths = array_map(fn ($c) => $avail * $c[1] / $sum, $cols);

        // Menggambar satu baris tabel (sel berkotak); mengembalikan tingginya.
        $drawRow = function (array $cells, string $font, ?string $fill, bool $header = false) use ($cols, $widths) {
            $fs = 9.5;
            $lines = [];
            $n = 1;
            foreach ($cols as $i => $c) {
                $lines[$i] = $this->wrap((string) ($cells[$i] ?? ''), $widths[$i] - 12, $font, $fs);
                $n = max($n, count($lines[$i]));
            }
            $h = $n * 12.5 + 9;
            if ($this->y + $h > self::PH - self::BOTTOM) {
                return null; // tidak muat, pemanggil pindah halaman
            }
            $x = self::MX;
            foreach ($cols as $i => $c) {
                $this->rect($x, $this->y, $widths[$i], $h, $fill, self::INK, 0.5);
                $align = $header ? ($c[2] === 'l' ? 'l' : 'c') : ($c[2] ?? 'l');
                foreach ($lines[$i] as $k => $ln) {
                    $this->cell($x, $widths[$i], $this->y + 13.5 + $k * 12.5, $ln, $align, $font, $fs, self::INK);
                }
                $x += $widths[$i];
            }
            $this->y += $h;

            return $h;
        };

        $head = array_column($cols, 0);
        $drawHeader = function () use ($drawRow, $head) {
            $drawRow($head, 'F2', self::HEAD, true);
        };

        $this->ensure(60);
        $drawHeader();

        $items = array_map(fn ($r) => [$r, 'F1', null], $rows);
        if ($total !== null) {
            $items[] = [$total, 'F2', self::TOTAL];
        }
        foreach ($items as [$cells, $font, $fill]) {
            if ($drawRow($cells, $font, $fill) === null) {
                $this->newPage(false);
                $drawHeader();
                $drawRow($cells, $font, $fill);
            }
        }
        $this->y += 14;
    }

    /**
     * Tabel dua kolom (label | nilai). Baris dengan elemen ke-3 true ditebalkan.
     *
     * @param  array<int, array{0: string, 1: string, 2?: bool}>  $rows
     */
    public function keyValue(array $rows, float $width = 300.0): void
    {
        $h = 20.0;
        $this->ensure(count($rows) * $h + 8);
        $labelW = $width * 0.58;
        foreach ($rows as $row) {
            $strong = $row[2] ?? false;
            $font = $strong ? 'F2' : 'F1';
            $this->rect(self::MX, $this->y, $labelW, $h, $strong ? self::TOTAL : null, self::INK, 0.5);
            $this->rect(self::MX + $labelW, $this->y, $width - $labelW, $h, $strong ? self::TOTAL : null, self::INK, 0.5);
            $this->text(self::MX + 6, $this->y + 13.5, $row[0], $font, 9.5, self::INK);
            $this->cell(self::MX + $labelW, $width - $labelW, $this->y + 13.5, $row[1], 'r', $font, 9.5, self::INK);
            $this->y += $h;
        }
        $this->y += 12;
    }

    /** Rakit seluruh halaman menjadi berkas PDF (string biner). */
    public function output(): string
    {
        $total = count($this->pages);
        $objs = [];
        $objs[1] = '<< /Type /Catalog /Pages 2 0 R /ViewerPreferences << /DisplayDocTitle true >> >>';
        $kids = [];
        for ($i = 0; $i < $total; $i++) {
            $kids[] = (6 + $i * 2).' 0 R';
        }
        $objs[2] = '<< /Type /Pages /Kids ['.implode(' ', $kids).'] /Count '.$total.' >>';
        $objs[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objs[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
        $objs[5] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Oblique /Encoding /WinAnsiEncoding >>';

        foreach ($this->pages as $i => $content) {
            $content .= $this->footer($i + 1, $total);
            $pageNo = 6 + $i * 2;
            $objs[$pageNo] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 '.$this->n(self::PW).' '.$this->n(self::PH).'] '
                .'/Resources << /Font << /F1 3 0 R /F2 4 0 R /F3 5 0 R >> >> /Contents '.($pageNo + 1).' 0 R >>';
            if (function_exists('gzcompress')) {
                $data = gzcompress($content, 6);
                $objs[$pageNo + 1] = "<< /Length ".strlen($data)." /Filter /FlateDecode >>\nstream\n".$data."\nendstream";
            } else {
                $objs[$pageNo + 1] = '<< /Length '.strlen($content)." >>\nstream\n".$content."\nendstream";
            }
        }
        $infoNo = 6 + $total * 2;
        $objs[$infoNo] = '<< /Title <'.$this->utf16Hex($this->title.' - Kafe Kaleng').'> /Producer (Kafe Kaleng) /Creator (Kafe Kaleng) >>';

        $out = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objs as $no => $body) {
            $offsets[$no] = strlen($out);
            $out .= $no." 0 obj\n".$body."\nendobj\n";
        }
        $xref = strlen($out);
        $count = count($objs) + 1;
        $out .= "xref\n0 $count\n0000000000 65535 f \n";
        foreach ($offsets as $off) {
            $out .= sprintf("%010d 00000 n \n", $off);
        }
        $out .= "trailer\n<< /Size $count /Root 1 0 R /Info $infoNo 0 R >>\nstartxref\n$xref\n%%EOF";

        return $out;
    }

    // ---------------------------------------------------------------- tata letak

    private function newPage(bool $first): void
    {
        $this->pages[] = '';
        $this->cur = count($this->pages) - 1;
        $this->y = self::TOP;

        if ($first) {
            $this->text(self::MX, $this->y + 9, 'Kafe Kaleng', 'F2', 10, self::GRAY);
            $this->text(self::MX, $this->y + 29, $this->title, 'F2', 15, self::INK);
            $by = $this->y + 46;
            foreach ($this->meta as $m) {
                $this->text(self::MX, $by, $m, 'F1', 9.5, self::INK);
                $by += 13;
            }
            $this->y = $by + 10;

            return;
        }

        // Kop ringkas untuk halaman lanjutan
        $this->text(self::MX, $this->y + 9, $this->title.' (lanjutan)', 'F1', 9, self::GRAY);
        $this->y += 24;
    }

    /** Pastikan masih ada ruang $h; kalau tidak, pindah halaman. */
    private function ensure(float $h): void
    {
        if ($this->y + $h > self::PH - self::BOTTOM) {
            $this->newPage(false);
        }
    }

    private function footer(int $no, int $total): string
    {
        $save = [$this->cur, $this->pages];
        $this->pages = [''];
        $this->cur = 0;
        $y = self::PH - 36;
        $this->text(self::MX, $y, 'Kafe Kaleng - '.$this->title, 'F1', 8, self::GRAY);
        $this->textRight(self::PW - self::MX, $y, "Halaman $no dari $total", 'F1', 8, self::GRAY);
        $out = $this->pages[0];
        [$this->cur, $this->pages] = $save;

        return $out;
    }

    // ---------------------------------------------------------------- primitif gambar (y = jarak dari atas halaman)

    private function rect(float $x, float $y, float $w, float $h, ?string $fill, ?string $stroke, float $lw = 0.6): void
    {
        $op = '';
        if ($fill !== null) {
            $op .= $this->rgb($fill).' rg ';
        }
        if ($stroke !== null) {
            $op .= $this->rgb($stroke).' RG '.$this->n($lw).' w ';
        }
        $paint = $fill !== null && $stroke !== null ? 'B' : ($fill !== null ? 'f' : 'S');
        $this->pages[$this->cur] .= $op.$this->n($x).' '.$this->n(self::PH - $y - $h).' '.$this->n($w).' '.$this->n($h)." re $paint\n";
    }

    private function line(float $x1, float $y1, float $x2, float $y2, string $color, float $lw): void
    {
        $this->pages[$this->cur] .= $this->rgb($color).' RG '.$this->n($lw).' w '
            .$this->n($x1).' '.$this->n(self::PH - $y1).' m '.$this->n($x2).' '.$this->n(self::PH - $y2)." l S\n";
    }

    /** Teks dengan baseline di $y (jarak dari atas). */
    private function text(float $x, float $y, string $s, string $font, float $size, string $color): void
    {
        if ($s === '') {
            return;
        }
        $this->pages[$this->cur] .= 'BT '.$this->rgb($color).' rg /'.$font.' '.$this->n($size).' Tf 1 0 0 1 '
            .$this->n($x).' '.$this->n(self::PH - $y).' Tm ('.$this->escape($s).") Tj ET\n";
    }

    private function textRight(float $xRight, float $y, string $s, string $font, float $size, string $color): void
    {
        $this->text($xRight - $this->width($s, $font, $size), $y, $s, $font, $size, $color);
    }

    /** Teks di dalam kolom [x, x+w] dengan rata kiri/kanan/tengah dan padding. */
    private function cell(float $x, float $w, float $y, string $s, string $align, string $font, float $size, string $color, float $pad = 6.0): void
    {
        $tw = $this->width($s, $font, $size);
        $tx = match ($align) {
            'r' => $x + $w - $pad - $tw,
            'c' => $x + ($w - $tw) / 2,
            default => $x + $pad,
        };
        $this->text($tx, $y, $s, $font, $size, $color);
    }

    // ---------------------------------------------------------------- teks

    /** Lebar teks (pt) dalam font F1/F2/F3 berukuran $size. */
    private function width(string $s, string $font, float $size): float
    {
        $table = $font === 'F2' ? self::W_BOLD : self::W_REG;
        $w = 0;
        foreach (str_split($this->encode($s)) as $ch) {
            $o = ord($ch);
            $w += ($o >= 32 && $o <= 126) ? $table[$o - 32] : 556;
        }

        return $w * $size / 1000;
    }

    /** Pecah teks menjadi baris-baris yang muat di $maxW. */
    private function wrap(string $s, float $maxW, string $font, float $size): array
    {
        $out = [];
        foreach (preg_split('/\R/u', $s) ?: [''] as $para) {
            $line = '';
            foreach (preg_split('/\s+/u', trim($para)) ?: [''] as $word) {
                $try = $line === '' ? $word : $line.' '.$word;
                if ($this->width($try, $font, $size) <= $maxW) {
                    $line = $try;

                    continue;
                }
                if ($line !== '') {
                    $out[] = $line;
                    $line = '';
                }
                // kata tunggal yang terlalu panjang: potong per karakter
                while ($this->width($word, $font, $size) > $maxW && mb_strlen($word) > 1) {
                    $cut = mb_strlen($word);
                    while ($cut > 1 && $this->width(mb_substr($word, 0, $cut), $font, $size) > $maxW) {
                        $cut--;
                    }
                    $out[] = mb_substr($word, 0, $cut);
                    $word = mb_substr($word, $cut);
                }
                $line = $word;
            }
            $out[] = $line;
        }

        return $out ?: [''];
    }

    /** UTF-8 -> Windows-1252 (karakter di luar itu menjadi '?'). */
    private function encode(string $s): string
    {
        $s = preg_replace('/[\x{0}-\x{8}\x{B}\x{C}\x{E}-\x{1F}]/u', '', $s) ?? '';

        return (string) mb_convert_encoding($s, 'Windows-1252', 'UTF-8');
    }

    private function escape(string $s): string
    {
        return str_replace(['\\', '(', ')', "\r"], ['\\\\', '\\(', '\\)', ''], $this->encode($s));
    }

    private function utf16Hex(string $s): string
    {
        return strtoupper(bin2hex("\xFE\xFF".mb_convert_encoding($s, 'UTF-16BE', 'UTF-8')));
    }

    // ---------------------------------------------------------------- util angka

    /** Angka PDF dengan titik desimal (tidak terpengaruh locale). */
    private function n(float $v): string
    {
        return rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.') ?: '0';
    }

    private function rgb(string $hex): string
    {
        return $this->n(hexdec(substr($hex, 0, 2)) / 255).' '.$this->n(hexdec(substr($hex, 2, 2)) / 255).' '.$this->n(hexdec(substr($hex, 4, 2)) / 255);
    }
}
