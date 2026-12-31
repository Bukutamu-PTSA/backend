<?php

namespace App\Services;

use RuntimeException;
use ZipArchive;

/**
 * Penulis file .xlsx (Office Open XML) minimal berisi satu sheet, tanpa
 * dependensi tambahan selain ekstensi zip PHP.
 *
 * String ditulis sebagai inline string sehingga nilai seperti NIK atau nomor
 * telepon tetap utuh (nol di depan tidak hilang).
 */
class XlsxWriter
{
    private const STYLE_TITLE = 1;

    private const STYLE_HEADER = 2;

    private const STYLE_BODY = 3;

    /**
     * Tulis workbook ke `$path`.
     *
     * @param  list<string>  $headers
     * @param  iterable<list<string|int|float|null>>  $rows
     * @param  array{title?: string, subtitle?: string, sheet_name?: string, column_widths?: list<int>}  $options
     */
    public function write(string $path, array $headers, iterable $rows, array $options = []): void
    {
        $sheetPath = tempnam(sys_get_temp_dir(), 'xlsx-sheet');

        try {
            $this->writeSheet($sheetPath, $headers, $rows, $options);

            $zip = new ZipArchive;

            if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException("Tidak dapat membuat file Excel: {$path}");
            }

            $zip->addFromString('[Content_Types].xml', $this->contentTypesXml());
            $zip->addFromString('_rels/.rels', $this->rootRelsXml());
            $zip->addFromString('xl/workbook.xml', $this->workbookXml($options['sheet_name'] ?? 'Sheet1'));
            $zip->addFromString('xl/_rels/workbook.xml.rels', $this->workbookRelsXml());
            $zip->addFromString('xl/styles.xml', $this->stylesXml());
            $zip->addFile($sheetPath, 'xl/worksheets/sheet1.xml');
            $zip->close();
        } finally {
            @unlink($sheetPath);
        }
    }

    /**
     * @param  list<string>  $headers
     * @param  iterable<list<string|int|float|null>>  $rows
     * @param  array{title?: string, subtitle?: string, sheet_name?: string, column_widths?: list<int>}  $options
     */
    private function writeSheet(string $sheetPath, array $headers, iterable $rows, array $options): void
    {
        $handle = fopen($sheetPath, 'w');
        $lastColumn = $this->columnLetter(max(1, count($headers)));
        $rowNumber = 0;
        $merges = [];

        fwrite($handle, '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
            .'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">');

        if (! empty($options['column_widths'])) {
            fwrite($handle, '<cols>');
            foreach ($options['column_widths'] as $index => $width) {
                $column = $index + 1;
                fwrite($handle, '<col min="'.$column.'" max="'.$column.'" width="'.$width.'" customWidth="1"/>');
            }
            fwrite($handle, '</cols>');
        }

        fwrite($handle, '<sheetData>');

        foreach (['title' => self::STYLE_TITLE, 'subtitle' => 0] as $key => $style) {
            if (! empty($options[$key])) {
                $rowNumber++;
                fwrite($handle, $this->rowXml($rowNumber, [$options[$key]], $style));
                $merges[] = "A{$rowNumber}:{$lastColumn}{$rowNumber}";
            }
        }

        if ($rowNumber > 0) {
            $rowNumber++;
        }

        $rowNumber++;
        fwrite($handle, $this->rowXml($rowNumber, $headers, self::STYLE_HEADER));

        foreach ($rows as $row) {
            $rowNumber++;
            fwrite($handle, $this->rowXml($rowNumber, $row, self::STYLE_BODY));
        }

        fwrite($handle, '</sheetData>');

        if ($merges !== []) {
            fwrite($handle, '<mergeCells count="'.count($merges).'">');
            foreach ($merges as $ref) {
                fwrite($handle, '<mergeCell ref="'.$ref.'"/>');
            }
            fwrite($handle, '</mergeCells>');
        }

        fwrite($handle, '</worksheet>');
        fclose($handle);
    }

    /**
     * @param  list<string|int|float|null>  $cells
     */
    private function rowXml(int $rowNumber, array $cells, int $style): string
    {
        $xml = '<row r="'.$rowNumber.'">';

        foreach (array_values($cells) as $index => $value) {
            $ref = $this->columnLetter($index + 1).$rowNumber;
            $styleAttr = $style > 0 ? ' s="'.$style.'"' : '';

            if (is_int($value) || is_float($value)) {
                $xml .= '<c r="'.$ref.'"'.$styleAttr.'><v>'.$value.'</v></c>';
            } else {
                $xml .= '<c r="'.$ref.'"'.$styleAttr.' t="inlineStr"><is><t xml:space="preserve">'
                    .$this->escape((string) $value).'</t></is></c>';
            }
        }

        return $xml.'</row>';
    }

    /**
     * Ubah nomor kolom (1-based) menjadi huruf kolom Excel: 1 => A, 27 => AA.
     */
    private function columnLetter(int $column): string
    {
        $letters = '';

        while ($column > 0) {
            $remainder = ($column - 1) % 26;
            $letters = chr(65 + $remainder).$letters;
            $column = intdiv($column - 1, 26);
        }

        return $letters;
    }

    /**
     * Escape XML dan buang karakter kontrol yang tidak valid di XML 1.0.
     */
    private function escape(string $value): string
    {
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $value) ?? '';

        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private function contentTypesXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .'<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            .'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            .'</Types>';
    }

    private function rootRelsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            .'</Relationships>';
    }

    private function workbookXml(string $sheetName): string
    {
        $sheetName = mb_substr(str_replace(['\\', '/', '?', '*', '[', ']', ':'], ' ', $sheetName), 0, 31);

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
            .'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<sheets><sheet name="'.$this->escape($sheetName).'" sheetId="1" r:id="rId1"/></sheets>'
            .'</workbook>';
    }

    private function workbookRelsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            .'<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            .'</Relationships>';
    }

    /**
     * Style: 0 normal, 1 judul (tebal 14pt), 2 header tabel (tebal, latar, border), 3 isi tabel (border, wrap).
     */
    private function stylesXml(): string
    {
        $border = '<color rgb="FFD1D5DB"/>';

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<fonts count="3">'
            .'<font><sz val="11"/><name val="Calibri"/></font>'
            .'<font><b/><sz val="11"/><name val="Calibri"/></font>'
            .'<font><b/><sz val="14"/><name val="Calibri"/></font>'
            .'</fonts>'
            .'<fills count="3">'
            .'<fill><patternFill patternType="none"/></fill>'
            .'<fill><patternFill patternType="gray125"/></fill>'
            .'<fill><patternFill patternType="solid"><fgColor rgb="FFEDF3F8"/><bgColor indexed="64"/></patternFill></fill>'
            .'</fills>'
            .'<borders count="2">'
            .'<border><left/><right/><top/><bottom/><diagonal/></border>'
            .'<border><left style="thin">'.$border.'</left><right style="thin">'.$border.'</right>'
            .'<top style="thin">'.$border.'</top><bottom style="thin">'.$border.'</bottom><diagonal/></border>'
            .'</borders>'
            .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            .'<cellXfs count="4">'
            .'<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            .'<xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
            .'<xf numFmtId="0" fontId="1" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1"/>'
            .'<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1" applyAlignment="1">'
            .'<alignment vertical="top" wrapText="1"/></xf>'
            .'</cellXfs>'
            .'<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            .'</styleSheet>';
    }
}
