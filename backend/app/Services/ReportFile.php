<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use RuntimeException;
use ZipArchive;

/** Turns a report into text for the PDF, or into an Excel workbook with a sheet for each table. */
class ReportFile
{
    /** Cell styles in the order of styles.xml below. */
    private const STYLE = ['text' => 0, 'label' => 0, 'month' => 0, 'head' => 1, 'title' => 2, 'number' => 3, 'money' => 4, 'percent' => 5, 'date' => 6, 'rating' => 7, 'decimal' => 7];

    private const WORDS = ['tiktok' => 'TikTok', 'linkedin' => 'LinkedIn', 'youtube' => 'YouTube', 'whatsapp' => 'WhatsApp', 'qr_code' => 'QR code', 'report_due' => 'Report due', 'submitted' => 'Report to check', 'returned' => 'Report sent back', 'verified' => 'Waiting for client approval', 'approved' => 'Approved', 'delivery' => 'Work delivered', 'acquisition' => 'Sales commission', 'adjustment' => 'Correction', 'earned' => 'Waiting for approval'];

    public static function word(?string $v): string
    {
        return $v === null || $v === '' ? 'Not set' : self::WORDS[$v] ?? ucfirst(str_replace('_', ' ', $v));
    }

    /** A value as people read it. */
    public static function text(mixed $v, string $format): string
    {
        if (is_array($v)) {
            [$v, $format] = [$v['value'], $v['format']];
        }
        if ($v === null) {
            return $format === 'label' ? 'Not set' : '';
        }

        return match ($format) {
            'money' => number_format((float) $v, 2),
            'number' => number_format((float) $v),
            'percent' => rtrim(rtrim(number_format((float) $v, 2), '0'), '.').'%',
            'rating' => number_format((float) $v, 1).' of 5',
            'decimal' => number_format((float) $v, 1),
            'date' => CarbonImmutable::parse($v)->format('j M Y'),
            'month' => CarbonImmutable::parse("$v-01")->format('F Y'),
            'label' => self::word($v),
            default => (string) $v,
        };
    }

    /** The bytes of an .xlsx file. */
    public static function excel(array $r): string
    {
        $summary = [[['title', $r['title']]], [['text', 'From '.self::text($r['from'], 'date').' to '.self::text($r['to'], 'date')]], ...array_map(fn ($f) => [['text', "{$f['name']}: {$f['value']}"]], $r['filters']), [['text', 'Made on '.now()->format('j F Y, H:i')]], []];
        $sheets = [];
        foreach ($r['parts'] as $p) {
            if (isset($p['figures'])) {
                array_push($summary, [['head', $p['title']]], ...array_map(fn ($f) => [['text', $f['name']], [$f['format'], $f['value']]], $p['figures']), ...[[]]);

                continue;
            }
            $rows = [array_map(fn ($c) => ['head', $c[0]], $p['columns'])];
            foreach ([...$p['rows'], ...($p['total'] ? [$p['total']] : [])] as $row) {
                $rows[] = array_map(fn ($v, $i) => is_array($v) ? [$v['format'], $v['value']] : [$p['columns'][$i][1], $v], $row, array_keys($row));
            }
            $sheets[] = [$p['title'], $rows];
        }
        foreach ($r['notes'] as $n) {
            $summary[] = [['text', $n]];
        }

        return self::zip([['Summary', $summary], ...$sheets]);
    }

    private static function zip(array $sheets): string
    {
        $file = tempnam(sys_get_temp_dir(), 'sak');
        try {
            $zip = new ZipArchive;
            if ($zip->open($file, ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('The Excel file could not be made.');
            }
            $head = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'."\n";
            $main = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
            $rel = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
            $types = $list = $links = '';
            $used = [];
            foreach ($sheets as $i => [$name, $rows]) {
                $n = $i + 1;
                $types .= "<Override PartName=\"/xl/worksheets/sheet$n.xml\" ContentType=\"application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml\"/>";
                $list .= '<sheet name="'.self::xml(self::name($name, $used))."\" sheetId=\"$n\" r:id=\"rId$n\"/>";
                $links .= "<Relationship Id=\"rId$n\" Type=\"$rel/worksheet\" Target=\"worksheets/sheet$n.xml\"/>";
                $zip->addFromString("xl/worksheets/sheet$n.xml", $head."<worksheet xmlns=\"$main\">".self::sheet($rows, $i > 0).'</worksheet>');
            }
            $zip->addFromString('[Content_Types].xml', $head.'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'.$types.'</Types>');
            $zip->addFromString('_rels/.rels', $head."<Relationships xmlns=\"http://schemas.openxmlformats.org/package/2006/relationships\"><Relationship Id=\"rId1\" Type=\"$rel/officeDocument\" Target=\"xl/workbook.xml\"/></Relationships>");
            $zip->addFromString('xl/workbook.xml', $head."<workbook xmlns=\"$main\" xmlns:r=\"$rel\"><sheets>$list</sheets></workbook>");
            $zip->addFromString('xl/_rels/workbook.xml.rels', $head."<Relationships xmlns=\"http://schemas.openxmlformats.org/package/2006/relationships\">$links<Relationship Id=\"rIdS\" Type=\"$rel/styles\" Target=\"styles.xml\"/></Relationships>");
            $zip->addFromString('xl/styles.xml', $head."<styleSheet xmlns=\"$main\"><numFmts count=\"3\"><numFmt numFmtId=\"164\" formatCode=\"d\\ mmm\\ yyyy\"/><numFmt numFmtId=\"165\" formatCode=\"0.0\"/><numFmt numFmtId=\"166\" formatCode=\"0.0%\"/></numFmts>"
                .'<fonts count="3"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><color rgb="FF0F2041"/><name val="Calibri"/></font><font><b/><sz val="16"/><color rgb="FF0F2041"/><name val="Calibri"/></font></fonts><fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills><borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="8">'
                .implode('', array_map(fn ($x) => "<xf numFmtId=\"$x[0]\" fontId=\"$x[1]\" fillId=\"0\" borderId=\"0\" xfId=\"0\" applyNumberFormat=\"1\" applyFont=\"1\"/>", [[0, 0], [0, 1], [0, 2], [3, 0], [4, 0], [166, 0], [164, 0], [165, 0]])).'</cellXfs></styleSheet>');
            $zip->close();

            return file_get_contents($file);
        } finally {
            @unlink($file);
        }
    }

    private static function sheet(array $rows, bool $table): string
    {
        $widths = [];
        $out = '';
        foreach ($rows as $y => $cells) {
            $out .= '<row r="'.($y + 1).'">';
            foreach ($cells as $x => [$format, $v]) {
                $ref = self::column($x).($y + 1);
                $style = self::STYLE[$format];
                if ($table || $x > 0 || $format === 'text') {
                    $widths[$x] = max($widths[$x] ?? 8, min($table ? 60 : 44, mb_strlen(self::text($v, $format === 'head' ? 'text' : $format)) + 3));
                }
                if ($v === null || $v === '') {
                    continue;
                }
                // Text is written as text, so a name that looks like a formula is never run.
                $out .= match ($format) {
                    'number', 'money', 'rating', 'decimal' => is_numeric($v) ? "<c r=\"$ref\" s=\"$style\"><v>".(0 + $v).'</v></c>' : self::words($ref, 1, $v),
                    'percent' => "<c r=\"$ref\" s=\"$style\"><v>".($v / 100).'</v></c>',
                    'date' => strtotime($v) ? "<c r=\"$ref\" s=\"$style\"><v>".(int) CarbonImmutable::parse('1899-12-30')->diffInDays(CarbonImmutable::parse($v)->startOfDay()).'</v></c>' : self::words($ref, 1, $v),
                    'text', 'head', 'title' => self::words($ref, $style, $v),
                    default => self::words($ref, $style, $v === 'Total' ? $v : self::text($v, $format)),
                };
            }
            $out .= '</row>';
        }
        $cols = '';
        foreach ($widths as $x => $w) {
            $cols .= '<col min="'.($x + 1).'" max="'.($x + 1)."\" width=\"$w\" customWidth=\"1\"/>";
        }

        return ($table ? '<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>' : '').($cols ? "<cols>$cols</cols>" : '')."<sheetData>$out</sheetData>";
    }

    private static function words(string $ref, int $style, string $v): string
    {
        return "<c r=\"$ref\" s=\"$style\" t=\"inlineStr\"><is><t xml:space=\"preserve\">".self::xml($v).'</t></is></c>';
    }

    /** Excel refuses files with control characters in them. */
    private static function xml(string $v): string
    {
        return htmlspecialchars(preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', mb_substr($v, 0, 32000)), ENT_XML1 | ENT_QUOTES);
    }

    /** Sheet names are at most 31 characters, without some signs, and all different. */
    private static function name(string $v, array &$used): string
    {
        $v = trim(mb_substr(preg_replace('/[\[\]:*?\/\\\\\']/', ' ', $v), 0, 31));
        for ($n = 2, $try = $v; in_array(mb_strtolower($try), $used, true); $n++) {
            $try = mb_substr($v, 0, 28)." $n";
        }
        $used[] = mb_strtolower($try);

        return $try;
    }

    private static function column(int $x): string
    {
        return ($x >= 26 ? chr(64 + intdiv($x, 26)) : '').chr(65 + $x % 26);
    }
}
