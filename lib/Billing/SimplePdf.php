<?php
declare(strict_types=1);

namespace TomFMC\Billing;

/** Small dependency-free PDF writer for printable account documents. */
final class SimplePdf
{
    public static function render(string $title, array $lines): string
    {
        $chunks = array_chunk(array_values($lines), 48);
        if (!$chunks) $chunks = [[]];
        $objects = [];
        $pageIds = [];
        $fontId = 3;
        $nextId = 4;
        foreach ($chunks as $index => $chunk) {
            $pageId = $nextId++;
            $streamId = $nextId++;
            $pageIds[] = $pageId;
            $content = "BT /F1 16 Tf 50 790 Td (" . self::escape($title) . ") Tj /F1 9 Tf 0 -28 Td ";
            foreach ($chunk as $line) {
                $content .= "(" . self::escape((string)$line) . ") Tj 0 -14 Td ";
            }
            $content .= "ET";
            $objects[$pageId] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 {$fontId} 0 R >> >> /Contents {$streamId} 0 R >>";
            $objects[$streamId] = "<< /Length " . strlen($content) . " >>\nstream\n" . $content . "\nendstream";
        }
        $objects[1] = "<< /Type /Catalog /Pages 2 0 R >>";
        $kids = implode(' ', array_map(static fn($id) => $id . ' 0 R', $pageIds));
        $objects[2] = "<< /Type /Pages /Kids [{$kids}] /Count " . count($pageIds) . " >>";
        $objects[$fontId] = "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>";
        ksort($objects);
        $pdf = "%PDF-1.4\n";
        $offsets = [0];
        foreach ($objects as $id => $object) {
            $offsets[$id] = strlen($pdf);
            $pdf .= "{$id} 0 obj\n{$object}\nendobj\n";
        }
        $xref = strlen($pdf);
        $count = max(array_keys($objects)) + 1;
        $pdf .= "xref\n0 {$count}\n0000000000 65535 f \n";
        for ($i=1; $i<$count; $i++) $pdf .= sprintf("%010d 00000 n \n", $offsets[$i] ?? 0);
        $pdf .= "trailer\n<< /Size {$count} /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF";
        return $pdf;
    }

    private static function escape(string $value): string
    {
        $value = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value) ?: '';
        $value = preg_replace('/[^\x20-\x7E]/', '', $value) ?? '';
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], substr($value, 0, 180));
    }
}
