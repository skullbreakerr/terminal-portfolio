<?php

namespace App\Services;

class XlsxExportService
{
    /**
     * Build a valid OpenXML .xlsx binary in pure PHP without ext-zip.
     *
     * @param  array<int, array<int, string|int|float|null>>  $rows
     */
    public function generate(string $sheetTitle, array $rows): string
    {
        $safeTitle = preg_replace('/[\\\\\/\?\*\[\]:]/', '-', mb_substr($sheetTitle, 0, 31)) ?: 'Report';

        $sheetXml = $this->buildWorksheetXml($rows);

        $files = [
            '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                .'<Default Extension="xml" ContentType="application/xml"/>'
                .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
                .'<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
                .'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
                .'</Types>',
            '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
                .'</Relationships>',
            'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
                .'<sheets><sheet name="'.htmlspecialchars($safeTitle, ENT_XML1).'" sheetId="1" r:id="rId1"/></sheets>'
                .'</workbook>',
            'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
                .'<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
                .'</Relationships>',
            'xl/styles.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                .'<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
                .'<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
                .'<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
                .'<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
                .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
                .'<cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/></cellXfs>'
                .'</styleSheet>',
            'xl/worksheets/sheet1.xml' => $sheetXml,
        ];

        return $this->packZipStore($files);
    }

    private function buildWorksheetXml(array $rows): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';

        foreach ($rows as $rowIndex => $row) {
            $rNum = $rowIndex + 1;
            $xml .= "<row r=\"{$rNum}\">";
            foreach (array_values($row) as $colIndex => $val) {
                $colRef = $this->colLetters($colIndex).$rNum;
                $style = $rowIndex === 0 ? ' s="1"' : '';
                if (is_int($val) || is_float($val)) {
                    $xml .= "<c r=\"{$colRef}\"{$style}><v>{$val}</v></c>";
                } else {
                    $escaped = htmlspecialchars((string) ($val ?? ''), ENT_XML1 | ENT_QUOTES, 'UTF-8');
                    $xml .= "<c r=\"{$colRef}\" t=\"inlineStr\"{$style}><is><t>{$escaped}</t></is></c>";
                }
            }
            $xml .= '</row>';
        }

        $xml .= '</sheetData></worksheet>';

        return $xml;
    }

    private function colLetters(int $index): string
    {
        $letters = '';
        $num = $index + 1;
        while ($num > 0) {
            $mod = ($num - 1) % 26;
            $letters = chr(65 + $mod).$letters;
            $num = intdiv($num - 1, 26);
        }

        return $letters;
    }

    /**
     * Minimal uncompressed STORE-mode ZIP writer in pure PHP.
     *
     * @param  array<string, string>  $files
     */
    private function packZipStore(array $files): string
    {
        $data = '';
        $centralDir = '';
        $offset = 0;
        $count = 0;

        foreach ($files as $name => $content) {
            $nameLen = strlen($name);
            $size = strlen($content);
            $crc = crc32($content);

            $localHeader = pack(
                'VvvvvvVVVvv',
                0x04034B50, // local file header signature
                20,         // version needed
                0,          // general purpose bit flag
                0,          // compression method: 0 = STORE
                0,          // mod time
                0,          // mod date
                $crc,
                $size,
                $size,
                $nameLen,
                0           // extra field length
            );

            $data .= $localHeader.$name.$content;

            $centralDir .= pack(
                'VvvvvvvVVVvvvvvVV',
                0x02014B50, // central directory signature
                20,         // version made by
                20,         // version needed
                0,          // flags
                0,          // compression method
                0,          // mod time
                0,          // mod date
                $crc,
                $size,
                $size,
                $nameLen,
                0,          // extra length
                0,          // comment length
                0,          // disk number
                0,          // internal attrs
                0,          // external attrs
                $offset
            ).$name;

            $offset += strlen($localHeader) + $nameLen + $size;
            $count++;
        }

        $endRecord = pack(
            'VvvvvVVv',
            0x06054B50, // end of central dir signature
            0,          // disk number
            0,          // start disk
            $count,
            $count,
            strlen($centralDir),
            $offset,
            0           // comment length
        );

        return $data.$centralDir.$endRecord;
    }
}
