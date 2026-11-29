<?php

namespace App\Services\Finance;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Validation\ValidationException;
use ZipArchive;

final class CashierWorkbook
{
    private const NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    private const REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    public function read(string $path): array
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            $this->fail('ملف XLSX غير صالح.');
        }
        try {
            if ($zip->numFiles > 150) {
                $this->fail();
            }
            $size = 0;
            $names = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entry = $zip->statIndex($i);
                if ($entry === false || isset($names[$entry['name']])) {
                    $this->fail();
                }
                $names[$entry['name']] = true;
                $size += $entry['size'];
                if ($size > 16000000 || preg_match('~(?:^xl/(?:externalLinks/|vbaProject)|\.\./)~i', $entry['name'])) {
                    $this->fail();
                }
            }
            $contentTypes = $this->xml($zip, '[Content_Types].xml');
            if ($contentTypes->query('/*/*[@PartName="/xl/workbook.xml" and @ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"]')->length !== 1) {
                $this->fail();
            }
            $workbook = $this->xml($zip, 'xl/workbook.xml');
            $relations = $this->xml($zip, 'xl/_rels/workbook.xml.rels');
            $targets = [];
            foreach ($relations->query('/*/*') as $relation) {
                if ($relation->getAttribute('TargetMode') === 'External') {
                    $this->fail();
                }
                $target = preg_replace('~^/xl/~', '', $relation->getAttribute('Target'));
                if ($relation->getAttribute('Type') === self::REL.'/worksheet'
                    && preg_match('~^worksheets/[A-Za-z0-9_-]+\.xml$~D', $target)) {
                    $targets[$relation->getAttribute('Id')] = 'xl/'.$target;
                }
            }
            $strings = [];
            if ($zip->locateName('xl/sharedStrings.xml') !== false) {
                $shared = $this->xml($zip, 'xl/sharedStrings.xml');
                foreach ($shared->query('/s:sst/s:si') as $entry) {
                    $strings[] = $this->string($shared, $entry);
                }
            }
            $report = null;
            $epoch = $workbook->evaluate('string(/s:workbook/s:workbookPr/@date1904)');
            foreach ($workbook->query('/s:workbook/s:sheets/s:sheet') as $sheet) {
                $target = $targets[$sheet->getAttributeNS(self::REL, 'id')] ?? null;
                if ($target && ($result = $this->sheet($this->xml($zip, $target), $strings, in_array($epoch, ['1', 'true'], true)))) {
                    if ($report !== null) {
                        $this->fail('يحتوي الملف على أكثر من ورقة تقرير مطابقة.');
                    }
                    $report = $result;
                }
            }

            return $report ?? $this->fail();
        } finally {
            $zip->close();
        }
    }

    private function xml(ZipArchive $zip, string $name): DOMXPath
    {
        $raw = $zip->getFromName($name, 8000001);
        $doc = new DOMDocument;
        if (! $raw || strlen($raw) > 8000000 || ! preg_match('//u', $raw)
            || str_contains($raw, "\0") || preg_match('/<!DOCTYPE|<!ENTITY/i', $raw)
            || ! @$doc->loadXML($raw, LIBXML_NONET)) {
            $this->fail();
        }
        $xml = new DOMXPath($doc);
        $xml->registerNamespace('s', self::NS);

        return $xml;
    }

    private function string(DOMXPath $xml, DOMElement $node): string
    {
        $text = '';
        foreach ($xml->query('./s:t|./s:r/s:t', $node) as $part) {
            $text .= $part->textContent;
        }

        return $text;
    }

    private function sheet(DOMXPath $xml, array $strings, bool $epoch1904): ?array
    {
        $header = [];
        $before = [];
        $lines = [];
        $rows = $xml->query('/s:worksheet/s:sheetData/s:row');
        if ($rows->length > 1000) {
            $this->fail();
        }
        foreach ($rows as $row) {
            $cells = [];
            foreach ($xml->query('./s:c', $row) as $cell) {
                if (! preg_match('/^([A-Z]{1,3})[1-9][0-9]*$/D', $cell->getAttribute('r'), $column)) {
                    $this->fail();
                }
                if ($xml->query('./s:f', $cell)->length) {
                    $this->fail('يحتوي الملف على صيغ Excel. صدّر التقرير الأصلي من الكاشير.');
                }
                $value = $xml->evaluate('string(./s:v)', $cell);
                $cells[$column[1]] = match ($cell->getAttribute('t')) {
                    's' => $strings[$value] ?? $this->fail(),
                    'inlineStr' => $this->string($xml, $xml->query('./s:is', $cell)->item(0) ?? $this->fail()),
                    default => $value,
                };
            }
            if (! $header) {
                $labels = array_map(fn ($v) => preg_replace('/\s+/u', '', trim($v)), $cells);
                $fields = [
                    'name' => ['الصنف', 'اسم الصنف'],
                    'quantity' => ['الكمية', 'الكمية المباعة', 'مجموع الكمية'],
                    'unit' => ['الوحدة', 'وحدة', 'اسم الوحدة'],
                ];
                $found = [];
                foreach ($fields as $key => $aliases) {
                    $columns = array_keys(array_intersect($labels, array_map(fn ($alias) => str_replace(' ', '', $alias), $aliases)));
                    if (count($columns) === 1) {
                        $found[$key] = $columns[0];
                    }
                }
                if (count($found) === 3) {
                    $header = $found;
                } else {
                    $before = [...$before, ...array_values(array_filter($cells, fn ($value) => trim($value) !== ''))];
                }

                continue;
            }
            $name = $cells[$header['name']] ?? '';
            $unit = $cells[$header['unit']] ?? '';
            $quantity = trim($cells[$header['quantity']] ?? '');
            if ((trim($name) === '' && $quantity === '' && trim($unit) === '') || in_array(trim($name), ['الإجمالي', 'الاجمالي', 'المجموع', 'الإجمالي الكلي'], true)) {
                continue;
            }
            $quantity = strtr($quantity, array_combine(preg_split('//u', '٠١٢٣٤٥٦٧٨٩۰۱۲۳۴۵۶۷۸۹٫', -1, PREG_SPLIT_NO_EMPTY), str_split('01234567890123456789.')));
            if (trim($name) === '' || mb_strlen($name) > 240 || mb_strlen($unit) > 80
                || ! preg_match('/^\d{1,10}(?:\.\d{1,4})?$/D', $quantity) || bccomp($quantity, '0', 4) <= 0 || count($lines) >= 250) {
                $this->fail('تحقق من بيانات سطر Excel رقم '.$row->getAttribute('r').'.');
            }
            $lines[] = ['name' => $name, 'quantity' => bcadd($quantity, '0', 4), 'unit' => $unit];
        }
        if (! $header) {
            return null;
        }
        if (! $lines) {
            $this->fail('التقرير لا يحتوي على أسطر أصناف.');
        }
        $titles = array_map(fn ($value) => trim(preg_replace('/\s+/u', ' ', $value)), $before);
        if (! array_intersect($titles, ['مجموع كميات الأصناف', 'مجموع كميات الاصناف', 'إجمالي كميات الأصناف'])) {
            $this->fail();
        }
        $printed = null;
        foreach ($before as $value) {
            $value = trim($value);
            if (preg_match('/\d{1,4}[\/\-]\d{1,2}[\/\-]\d{1,4}/', $value) && mb_strlen($value) <= 120) {
                $printed = trim($value);
            } elseif (preg_match('/^\d{5}(?:\.\d+)?$/D', $value) && (float) $value >= 20000 && (float) $value <= 90000) {
                $seconds = (int) round((float) $value * 86400) - ($epoch1904 ? 2082844800 : 2209161600);
                $printed = gmdate('Y-m-d H:i:s', $seconds);
            }
        }
        if ($printed === null) {
            $this->fail('تعذرت قراءة وقت طباعة تقرير الكاشير.');
        }

        return ['printed_at' => $printed, 'lines' => $lines];
    }

    private function fail(string $message = 'ملف XLSX غير مطابق لقالب مجموع كميات الأصناف.'): never
    {
        throw ValidationException::withMessages(['file' => $message]);
    }
}
