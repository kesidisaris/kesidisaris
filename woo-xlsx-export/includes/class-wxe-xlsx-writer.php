<?php

declare(strict_types=1);

defined('ABSPATH') || exit;

/** Ελάχιστος XLSX writer: ένα φύλλο, γράφεται σταδιακά στον δίσκο. */
final class WXE_Xlsx_Writer
{
    private const int MAX_CELL_CHARS = 32767;
    private const int STYLE_HEADER = 1;
    private const int STYLE_TEXT = 2;
    private const int STYLE_PRICE = 3;

    private string $sheetPath;
    /** @var resource */
    private $sheet;
    private int $rowNumber = 0;

    /**
     * @param list<string> $headers
     * @param list<int>    $widths
     */
    public function __construct(array $headers, array $widths)
    {
        $this->sheetPath = $this->tempFile();
        $this->sheet = fopen($this->sheetPath, 'wb') ?: throw new RuntimeException('Αδυναμία εγγραφής προσωρινού αρχείου.');

        $cols = '';
        foreach ($widths as $i => $width) {
            $n = $i + 1;
            $cols .= "<col min=\"$n\" max=\"$n\" width=\"$width\" customWidth=\"1\"/>";
        }

        $this->write('<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<sheetViews><sheetView workbookViewId="0">'
            . '<pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/>'
            . '</sheetView></sheetViews>'
            . "<cols>$cols</cols><sheetData>");
        $this->addRow($headers, self::STYLE_HEADER);
    }

    /** @param list<int|float|string> $values Τα float μορφοποιούνται ως τιμή. */
    public function addRow(array $values, ?int $style = null): void
    {
        $row = ++$this->rowNumber;
        $xml = "<row r=\"$row\">";
        foreach ($values as $i => $value) {
            $ref = chr(65 + $i) . $row;
            if (is_int($value)) {
                $xml .= "<c r=\"$ref\"><v>$value</v></c>";
            } elseif (is_float($value)) {
                $xml .= "<c r=\"$ref\" s=\"" . self::STYLE_PRICE . "\"><v>$value</v></c>";
            } else {
                $s = $style ?? self::STYLE_TEXT;
                $xml .= "<c r=\"$ref\" s=\"$s\" t=\"inlineStr\"><is><t xml:space=\"preserve\">"
                    . $this->escape($value) . '</t></is></c>';
            }
        }
        $this->write($xml . '</row>');
    }

    public function save(): string
    {
        $this->write('</sheetData></worksheet>');
        fclose($this->sheet);

        $path = $this->tempFile();
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Αδυναμία δημιουργίας του XLSX.');
        }

        $head = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
        $pkg = 'http://schemas.openxmlformats.org/package/2006';
        $doc = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
        $main = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
        $mime = 'application/vnd.openxmlformats-officedocument.spreadsheetml';

        $zip->addFromString('[Content_Types].xml', "$head<Types xmlns=\"$pkg/content-types\">"
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . "<Override PartName=\"/xl/workbook.xml\" ContentType=\"$mime.sheet.main+xml\"/>"
            . "<Override PartName=\"/xl/worksheets/sheet1.xml\" ContentType=\"$mime.worksheet+xml\"/>"
            . "<Override PartName=\"/xl/styles.xml\" ContentType=\"$mime.styles+xml\"/>"
            . '</Types>');
        $zip->addFromString('_rels/.rels', "$head<Relationships xmlns=\"$pkg/relationships\">"
            . "<Relationship Id=\"rId1\" Type=\"$doc/officeDocument\" Target=\"xl/workbook.xml\"/>"
            . '</Relationships>');
        $zip->addFromString('xl/workbook.xml', "$head<workbook xmlns=\"$main\" xmlns:r=\"$doc\">"
            . '<sheets><sheet name="Products" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', "$head<Relationships xmlns=\"$pkg/relationships\">"
            . "<Relationship Id=\"rId1\" Type=\"$doc/worksheet\" Target=\"worksheets/sheet1.xml\"/>"
            . "<Relationship Id=\"rId2\" Type=\"$doc/styles\" Target=\"styles.xml\"/>"
            . '</Relationships>');
        // numFmtId 4 = #,##0.00
        $zip->addFromString('xl/styles.xml', "$head<styleSheet xmlns=\"$main\">"
            . '<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
            . '<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
            . '<borders count="1"><border/></borders>'
            . '<cellStyleXfs count="1"><xf/></cellStyleXfs>'
            . '<cellXfs count="4"><xf/>'
            . '<xf fontId="1" applyFont="1"/>'
            . '<xf applyAlignment="1"><alignment vertical="top"/></xf>'
            . '<xf numFmtId="4" applyNumberFormat="1" applyAlignment="1"><alignment vertical="top"/></xf>'
            . '</cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            . '</styleSheet>');
        $zip->addFile($this->sheetPath, 'xl/worksheets/sheet1.xml');
        $ok = $zip->close();
        wp_delete_file($this->sheetPath);

        return $ok ? $path : throw new RuntimeException('Αδυναμία αποθήκευσης του XLSX.');
    }

    private function escape(string $value): string
    {
        // Χαρακτήρες ελέγχου δεν επιτρέπονται στο XML.
        $value = preg_replace('~[\x00-\x08\x0B\x0C\x0E-\x1F]~', '', $value) ?? '';
        $value = mb_substr($value, 0, self::MAX_CELL_CHARS, 'UTF-8');

        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function tempFile(): string
    {
        return tempnam(get_temp_dir(), 'wxe') ?: throw new RuntimeException('Δεν υπάρχει εγγράψιμος προσωρινός φάκελος.');
    }

    private function write(string $data): void
    {
        if (fwrite($this->sheet, $data) !== strlen($data)) {
            throw new RuntimeException('Αποτυχία εγγραφής (γεμάτος δίσκος;).');
        }
    }
}
