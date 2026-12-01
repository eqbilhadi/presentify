<?php

declare(strict_types=1);

namespace App\Services\Attendance;

/**
 * Generates a valid, dependency-free PDF 1.4 tabular report in A4 Landscape (842 x 595 pt).
 */
class SimplePdfBuilder
{
    private const PAGE_WIDTH = 842;

    private const PAGE_HEIGHT = 595;

    private const MARGIN_X = 32;

    private const TOP_Y = 560;

    private const BOTTOM_Y = 38;

    private const ROW_HEIGHT = 17;

    /**
     * @param  array<int, string>  $headers
     * @param  array<int, array<int, string>>  $rows
     */
    public function renderTableReport(
        string $title,
        string $subtitle,
        string $summaryLine,
        array $headers,
        array $rows,
    ): string {
        $columnCount = max(1, count($headers));
        $usableWidth = self::PAGE_WIDTH - (self::MARGIN_X * 2);
        $colWidth = (float) ($usableWidth / $columnCount);
        $maxCharsPerCol = max(8, (int) floor(($colWidth - 6) / 4.8));

        $pagesContent = [];
        $currentStream = '';
        $cursorY = self::TOP_Y;
        $pageNumber = 1;

        $startPage = function (bool $isFirstPage) use (
            &$currentStream,
            &$cursorY,
            $title,
            $subtitle,
            $summaryLine,
            $headers,
            $colWidth,
            $maxCharsPerCol,
        ): void {
            $currentStream = '';
            $cursorY = self::TOP_Y;

            $currentStream .= $this->textBlock(self::MARGIN_X, $cursorY, 13, true, $title);
            $cursorY -= 16;
            $currentStream .= $this->textBlock(self::MARGIN_X, $cursorY, 8.5, false, $subtitle);
            $cursorY -= 14;

            if ($isFirstPage && $summaryLine !== '') {
                $currentStream .= $this->textBlock(self::MARGIN_X, $cursorY, 8.5, false, $summaryLine);
                $cursorY -= 16;
            }

            $currentStream .= $this->horizontalRule(self::MARGIN_X, $cursorY + 6, self::PAGE_WIDTH - self::MARGIN_X);
            $cursorY -= 8;

            foreach ($headers as $colIndex => $header) {
                $x = self::MARGIN_X + ($colIndex * $colWidth);
                $currentStream .= $this->textBlock($x, $cursorY, 8, true, $this->truncate($header, $maxCharsPerCol));
            }

            $cursorY -= 6;
            $currentStream .= $this->horizontalRule(self::MARGIN_X, $cursorY, self::PAGE_WIDTH - self::MARGIN_X);
            $cursorY -= self::ROW_HEIGHT;
        };

        $finishPage = function () use (&$pagesContent, &$currentStream, &$pageNumber): void {
            $currentStream .= $this->textBlock(
                self::MARGIN_X,
                20,
                7.5,
                false,
                "Dicetak oleh Presentify - Halaman {$pageNumber}",
            );
            $pagesContent[] = $currentStream;
            $pageNumber++;
        };

        $startPage(true);

        if ($rows === []) {
            $currentStream .= $this->textBlock(
                self::MARGIN_X,
                $cursorY,
                9,
                false,
                'Tidak ada data kehadiran yang sesuai dengan filter laporan.',
            );
        } else {
            foreach ($rows as $row) {
                if ($cursorY < self::BOTTOM_Y) {
                    $finishPage();
                    $startPage(false);
                }

                foreach ($headers as $colIndex => $unusedHeader) {
                    $x = self::MARGIN_X + ($colIndex * $colWidth);
                    $cell = $row[$colIndex] ?? '-';
                    $currentStream .= $this->textBlock(
                        $x,
                        $cursorY,
                        8,
                        false,
                        $this->truncate($cell, $maxCharsPerCol),
                    );
                }

                $cursorY -= self::ROW_HEIGHT;
            }
        }

        $finishPage();

        return $this->compilePdf($pagesContent);
    }

    /**
     * @param  array<int, string>  $pagesContent
     */
    private function compilePdf(array $pagesContent): string
    {
        // Objects:
        // 1: Catalog
        // 2: Pages
        // 3: Helvetica Regular
        // 4: Helvetica Bold
        // 5..(5 + 2*N - 1): Page object & Content stream pairs
        $objects = [];
        $pageObjectIds = [];
        $nextId = 5;

        foreach ($pagesContent as $content) {
            $pageId = $nextId++;
            $streamId = $nextId++;
            $pageObjectIds[] = $pageId;

            $objects[$pageId] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 '.self::PAGE_WIDTH.' '.self::PAGE_HEIGHT."] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents {$streamId} 0 R >>";
            $objects[$streamId] = '<< /Length '.strlen($content)." >>\nstream\n{$content}\nendstream";
        }

        $kids = implode(' ', array_map(static fn (int $id): string => "{$id} 0 R", $pageObjectIds));
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[2] = "<< /Type /Pages /Kids [{$kids}] /Count ".count($pageObjectIds).' >>';
        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';

        ksort($objects);

        $pdf = "%PDF-1.4\n";
        $offsets = [0 => 0];

        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= "{$id} 0 obj\n{$body}\nendobj\n";
        }

        $xrefOffset = strlen($pdf);
        $maxId = count($objects);

        $pdf .= "xref\n0 ".($maxId + 1)."\n";
        $pdf .= "0000000000 65535 f \n";

        for ($i = 1; $i <= $maxId; $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }

        $pdf .= "trailer\n<< /Size ".($maxId + 1)." /Root 1 0 R >>\n";
        $pdf .= "startxref\n{$xrefOffset}\n%%EOF\n";

        return $pdf;
    }

    private function textBlock(float $x, float $y, float $size, bool $bold, string $text): string
    {
        $font = $bold ? '/F2' : '/F1';
        $escaped = $this->escapePdfText($text);

        return sprintf("BT %s %.1F Tf %.2F %.2F Td (%s) Tj ET\n", $font, $size, $x, $y, $escaped);
    }

    private function horizontalRule(float $x1, float $y, float $x2): string
    {
        return sprintf("0.5 w %.2F %.2F m %.2F %.2F l S\n", $x1, $y, $x2, $y);
    }

    private function escapePdfText(string $text): string
    {
        $ascii = iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $text);
        $clean = is_string($ascii) ? $ascii : $text;

        return str_replace(['\\', '(', ')', "\r", "\n"], ['\\\\', '\\(', '\\)', ' ', ' '], $clean);
    }

    private function truncate(string $text, int $maxLength): string
    {
        if (mb_strlen($text) <= $maxLength) {
            return $text;
        }

        return mb_substr($text, 0, max(1, $maxLength - 3)).'...';
    }
}
