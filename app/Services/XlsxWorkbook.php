<?php

namespace App\Services;

use RuntimeException;
use ZipArchive;

/**
 * Generates multi-sheet OOXML (.xlsx) workbooks using PHP's built-in ZipArchive.
 * Keeps external dependencies at zero so cPanel deployments work out of the box.
 */
class XlsxWorkbook
{
    private const COL_LETTERS = ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H'];

    /**
     * Writes the monthly attendance report to a temporary .xlsx file and returns its path.
     *
     * @param  array{period_label: string, employees: list<array>}  $report
     */
    public function createMonthlyReport(array $report): string
    {
        if (! class_exists(ZipArchive::class)) {
            throw new RuntimeException('PHP ZipArchive extension is required to export Excel workbooks.');
        }

        $tmpPath = tempnam(sys_get_temp_dir(), 'zk_report_');
        if ($tmpPath === false) {
            throw new RuntimeException('Unable to allocate temporary file for Excel export.');
        }

        $zip = new ZipArchive;
        if ($zip->open($tmpPath, ZipArchive::OVERWRITE) !== true) {
            @unlink($tmpPath);
            throw new RuntimeException('Unable to open temporary Excel archive for writing.');
        }

        $employees = $report['employees'];
        if ($employees === []) {
            $employees = [[
                'user_id' => '-',
                'name' => 'No Employees',
                'present_days' => 0,
                'absent_days' => 0,
                'off_days' => 0,
                'late_days' => 0,
                'total_late' => '00:00',
                'rows' => [],
            ]];
        }

        $sheets = [];
        $usedNames = [];
        foreach ($employees as $idx => $employee) {
            $sheetName = $this->uniqueSheetName($employee['name'], $employee['user_id'], $usedNames);
            $sheetXml = $this->buildEmployeeSheetXml($report['period_label'], $employee);
            $num = $idx + 1;
            $zip->addFromString("xl/worksheets/sheet{$num}.xml", $sheetXml);
            $sheets[] = ['num' => $num, 'name' => $sheetName];
        }

        $zip->addFromString('[Content_Types].xml', $this->contentTypesXml($sheets));
        $zip->addFromString('_rels/.rels', $this->rootRelsXml());
        $zip->addFromString('xl/workbook.xml', $this->workbookXml($sheets));
        $zip->addFromString('xl/_rels/workbook.xml.rels', $this->workbookRelsXml($sheets));
        $zip->addFromString('xl/styles.xml', $this->stylesXml());

        $zip->close();

        return $tmpPath;
    }

    private function buildEmployeeSheetXml(string $periodLabel, array $employee): string
    {
        $rowsXml = [];

        // Row 1: Title
        $rowsXml[] = $this->rowXml(1, [
            ['A', "Summarized Attendance Report For the period {$periodLabel}", 1],
        ], 24);

        // Row 3-4: Employee Number & Name on soft green banner (A..H)
        $rowsXml[] = $this->rowXml(3, [
            ['A', 'Number :', 2],
            ['B', (string) $employee['user_id'], 3],
            ['C', '', 3], ['D', '', 3], ['E', '', 3], ['F', '', 3], ['G', '', 3], ['H', '', 3],
        ], 20);
        $rowsXml[] = $this->rowXml(4, [
            ['A', 'Name :', 2],
            ['B', (string) $employee['name'], 3],
            ['C', '', 3], ['D', '', 3], ['E', '', 3], ['F', '', 3], ['G', '', 3], ['H', '', 3],
        ], 20);

        // Row 6: Table Header
        $headers = ['Date', 'Day', 'Pr/Ab', 'In', 'Out', 'In 2', 'Out 2', 'Late'];
        $headerCells = [];
        foreach ($headers as $i => $label) {
            $headerCells[] = [self::COL_LETTERS[$i], $label, 4];
        }
        $rowsXml[] = $this->rowXml(6, $headerCells, 21);

        // Daily rows
        $rowNum = 7;
        foreach ($employee['rows'] as $r) {
            $isWeekend = $r['is_weekend'];
            $baseTextStyle = $isWeekend ? 10 : 5;
            $baseTimeStyle = $isWeekend ? 10 : 6;
            $mutedTimeStyle = $isWeekend ? 10 : 7;

            $prStyle = match ($r['pr_ab']) {
                'Pr' => 8,
                'Ab' => 9,
                default => $mutedTimeStyle,
            };

            $lateStyle = $r['late_minutes'] > 0 ? 9 : $mutedTimeStyle;

            $rowsXml[] = $this->rowXml($rowNum, [
                ['A', $r['date'], $baseTextStyle],
                ['B', $r['day'], $baseTextStyle],
                ['C', $r['pr_ab'], $prStyle],
                ['D', $r['in'], $r['in'] === '00:00' ? $mutedTimeStyle : $baseTimeStyle],
                ['E', $r['out'], $r['out'] === '00:00' ? $mutedTimeStyle : $baseTimeStyle],
                ['F', $r['in_2'], $r['in_2'] === '00:00' ? $mutedTimeStyle : $baseTimeStyle],
                ['G', $r['out_2'], $r['out_2'] === '00:00' ? $mutedTimeStyle : $baseTimeStyle],
                ['H', $r['late'], $lateStyle],
            ], 18);
            $rowNum++;
        }

        // Summary footer row
        $rowsXml[] = $this->rowXml($rowNum, [
            ['A', 'Summary', 11],
            ['B', "{$employee['present_days']} Present / {$employee['absent_days']} Absent", 11],
            ['C', "{$employee['present_days']} Pr", 11],
            ['D', '-', 11],
            ['E', '-', 11],
            ['F', '-', 11],
            ['G', "{$employee['late_days']} Late", 11],
            ['H', $employee['total_late'], 11],
        ], 20);

        $cols = '<cols>'
            .'<col min="1" max="1" width="14" customWidth="1"/>'
            .'<col min="2" max="2" width="18" customWidth="1"/>'
            .'<col min="3" max="3" width="10" customWidth="1"/>'
            .'<col min="4" max="8" width="11" customWidth="1"/>'
            .'</cols>';

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<sheetViews><sheetView workbookViewId="0"><pane ySplit="6" topLeftCell="A7" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
            .$cols
            .'<sheetData>'.implode('', $rowsXml).'</sheetData>'
            .'<mergeCells count="1"><mergeCell ref="A1:H1"/></mergeCells>'
            .'</worksheet>';
    }

    private function rowXml(int $rowNum, array $cells, int $height): string
    {
        $cellsXml = '';
        foreach ($cells as [$col, $value, $style]) {
            $ref = $col.$rowNum;
            $escaped = $this->escapeXml((string) $value);
            $cellsXml .= "<c r=\"{$ref}\" s=\"{$style}\" t=\"inlineStr\"><is><t>{$escaped}</t></is></c>";
        }

        return "<row r=\"{$rowNum}\" ht=\"{$height}\" customHeight=\"1\">{$cellsXml}</row>";
    }

    private function uniqueSheetName(string $name, string $userId, array &$used): string
    {
        $clean = trim(preg_replace('/[\\\\\/\?\*\[\]:]/', ' ', $name) ?? '');
        $clean = preg_replace('/\s+/', ' ', $clean) ?? '';
        if ($clean === '' || strcasecmp($clean, 'No name on device') === 0) {
            $clean = "Emp #{$userId}";
        }

        $base = mb_substr($clean, 0, 31, 'UTF-8');
        $candidate = $base;
        $key = mb_strtolower($candidate, 'UTF-8');

        if (isset($used[$key])) {
            $suffix = " ({$userId})";
            $prefixLen = max(1, 31 - mb_strlen($suffix, 'UTF-8'));
            $candidate = mb_substr($clean, 0, $prefixLen, 'UTF-8').$suffix;
            $key = mb_strtolower($candidate, 'UTF-8');

            $counter = 2;
            while (isset($used[$key])) {
                $altSuffix = " #{$counter}";
                $altLen = max(1, 31 - mb_strlen($altSuffix, 'UTF-8'));
                $candidate = mb_substr($clean, 0, $altLen, 'UTF-8').$altSuffix;
                $key = mb_strtolower($candidate, 'UTF-8');
                $counter++;
            }
        }

        $used[$key] = true;

        return $candidate;
    }

    private function escapeXml(string $value): string
    {
        $stripped = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $value) ?? '';

        return htmlspecialchars($stripped, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private function contentTypesXml(array $sheets): string
    {
        $overrides = '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>';

        foreach ($sheets as $s) {
            $overrides .= '<Override PartName="/xl/worksheets/sheet'.$s['num'].'.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .$overrides
            .'</Types>';
    }

    private function rootRelsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            .'</Relationships>';
    }

    private function workbookXml(array $sheets): string
    {
        $sheetsXml = '';
        foreach ($sheets as $s) {
            $name = $this->escapeXml($s['name']);
            $sheetsXml .= '<sheet name="'.$name.'" sheetId="'.$s['num'].'" r:id="rId'.$s['num'].'"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<sheets>'.$sheetsXml.'</sheets>'
            .'</workbook>';
    }

    private function workbookRelsXml(array $sheets): string
    {
        $rels = '';
        foreach ($sheets as $s) {
            $rels .= '<Relationship Id="rId'.$s['num'].'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet'.$s['num'].'.xml"/>';
        }
        $styleId = count($sheets) + 1;
        $rels .= '<Relationship Id="rId'.$styleId.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .$rels
            .'</Relationships>';
    }

    private function stylesXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<fonts count="6">'
            .'<font><sz val="10"/><color rgb="FF18212F"/><name val="Calibri"/></font>'
            .'<font><b/><sz val="13"/><color rgb="FF000000"/><name val="Calibri"/></font>'
            .'<font><b/><sz val="10"/><color rgb="FF18212F"/><name val="Calibri"/></font>'
            .'<font><b/><sz val="10"/><color rgb="FF12805C"/><name val="Calibri"/></font>'
            .'<font><b/><sz val="10"/><color rgb="FFC42B2B"/><name val="Calibri"/></font>'
            .'<font><sz val="10"/><color rgb="FF8A95A5"/><name val="Calibri"/></font>'
            .'</fonts>'
            .'<fills count="5">'
            .'<fill><patternFill patternType="none"/></fill>'
            .'<fill><patternFill patternType="gray125"/></fill>'
            .'<fill><patternFill patternType="solid"><fgColor rgb="FFEBF8EE"/></patternFill></fill>'
            .'<fill><patternFill patternType="solid"><fgColor rgb="FFF3F6FA"/></patternFill></fill>'
            .'<fill><patternFill patternType="solid"><fgColor rgb="FFF8FAFC"/></patternFill></fill>'
            .'</fills>'
            .'<borders count="2">'
            .'<border><left/><right/><top/><bottom/><diagonal/></border>'
            .'<border>'
            .'<left style="thin"><color rgb="FFD5DCE4"/></left>'
            .'<right style="thin"><color rgb="FFD5DCE4"/></right>'
            .'<top style="thin"><color rgb="FFD5DCE4"/></top>'
            .'<bottom style="thin"><color rgb="FFD5DCE4"/></bottom>'
            .'<diagonal/>'
            .'</border>'
            .'</borders>'
            .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            .'<cellXfs count="12">'
            .'<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            .'<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1"><alignment vertical="center"/></xf>'
            .'<xf numFmtId="0" fontId="2" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1" applyAlignment="1"><alignment vertical="center"/></xf>'
            .'<xf numFmtId="0" fontId="0" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1" applyAlignment="1"><alignment vertical="center"/></xf>'
            .'<xf numFmtId="0" fontId="2" fillId="3" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center"/></xf>'
            .'<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyFont="1" applyBorder="1" applyAlignment="1"><alignment vertical="center"/></xf>'
            .'<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
            .'<xf numFmtId="0" fontId="5" fillId="0" borderId="1" xfId="0" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
            .'<xf numFmtId="0" fontId="3" fillId="0" borderId="1" xfId="0" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
            .'<xf numFmtId="0" fontId="4" fillId="0" borderId="1" xfId="0" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
            .'<xf numFmtId="0" fontId="5" fillId="4" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center"/></xf>'
            .'<xf numFmtId="0" fontId="2" fillId="3" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center"/></xf>'
            .'</cellXfs>'
            .'</styleSheet>';
    }
}
