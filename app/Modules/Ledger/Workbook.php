<?php

declare(strict_types=1);

namespace App\Modules\Ledger;

final class Workbook
{
    /** Excel-compatible SpreadsheetML, with values explicitly typed as text. */
    public static function download(string $name, array $rows)
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?><?mso-application progid="Excel.Sheet"?>'
            .'<Workbook xmlns="urn:schemas-microsoft-com:office:spreadsheet" xmlns:ss="urn:schemas-microsoft-com:office:spreadsheet"><Worksheet ss:Name="Data"><Table>';
        foreach ($rows as $row) {
            $xml .= '<Row>';
            foreach ($row as $value) {
                $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', (string) $value);
                $xml .= '<Cell><Data ss:Type="String">'.htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8').'</Data></Cell>';
            }
            $xml .= '</Row>';
        }

        return response($xml.'</Table></Worksheet></Workbook>', 200, [
            'Content-Type' => 'application/vnd.ms-excel', 'Content-Disposition' => 'attachment; filename="'.$name.'.xml"',
        ]);
    }

    public static function rows(string $text): array
    {
        abort_if(stripos($text, '<!DOCTYPE') !== false, 422);
        $xml = simplexml_load_string($text, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        abort_unless($xml !== false, 422);
        $xml->registerXPathNamespace('s', 'urn:schemas-microsoft-com:office:spreadsheet');
        $rows = [];
        foreach ($xml->xpath('/s:Workbook/s:Worksheet[1]/s:Table/s:Row') ?: [] as $row) {
            $cells = [];
            foreach ($row->children('urn:schemas-microsoft-com:office:spreadsheet')->Cell as $cell) {
                abort_if(isset($cell->attributes('urn:schemas-microsoft-com:office:spreadsheet')->Index)
                    || isset($cell->attributes('urn:schemas-microsoft-com:office:spreadsheet')->Formula), 422);
                $cells[] = (string) $cell->Data;
            }
            $rows[] = $cells;
        }
        abort_if(count($rows) > 501, 422);

        return $rows;
    }
}
