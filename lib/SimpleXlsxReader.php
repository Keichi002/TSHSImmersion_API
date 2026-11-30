<?php

class SimpleXlsxReader {
    public static function parse(string $filepath): array {
        $sheets = self::parseAllSheets($filepath);
        if (empty($sheets)) {
            return [];
        }

        foreach ($sheets as $sheet) {
            if (($sheet['state'] ?? 'visible') === 'visible' && !empty($sheet['rows'])) {
                return $sheet['rows'];
            }
        }

        foreach ($sheets as $sheet) {
            if (!empty($sheet['rows'])) {
                return $sheet['rows'];
            }
        }

        return [];
    }

    /**
     * Parses all worksheets from an .xlsx workbook or returns a single sheet entry for CSV/TSV files.
     *
     * @return array<int, array{name:string, state:string, path:string, rows:array<int, array<int, string>>}>
     */
    public static function parseAllSheets(string $filepath): array {
        if (!file_exists($filepath)) {
            return [];
        }

        $content = file_get_contents($filepath);
        if ($content === false || strlen($content) === 0) {
            return [];
        }

        if (substr($content, 0, 4) === "PK\x03\x04") {
            return self::parseZipXlsxAllSheets($content);
        }

        return [[
            'name' => 'CSV',
            'state' => 'visible',
            'path' => $filepath,
            'rows' => self::parseCsv($filepath),
        ]];
    }

    /**
     * Converts integer-valued scientific notation strings (e.g. 6.37251827362E11)
     * into exact digit strings without altering decimal timestamps.
     */
    public static function normalizeScientificInteger(string $value): string {
        $trimmed = trim($value);
        if (!preg_match('/^([+-]?)(\d+)(?:\.(\d+))?[eE]([+-]?\d+)$/', $trimmed, $m)) {
            return $trimmed;
        }

        $sign = $m[1];
        $intPart = $m[2];
        $fracPart = $m[3] ?? '';
        $exp = (int)$m[4];
        if ($exp < 0) {
            return $trimmed;
        }

        $digits = $intPart . $fracPart;
        $fracLen = strlen($fracPart);
        if ($exp >= $fracLen) {
            $expanded = $digits . str_repeat('0', $exp - $fracLen);
            $expanded = ltrim($expanded, '0');
            if ($expanded === '') {
                $expanded = '0';
            }
            return ($sign === '-' && $expanded !== '0' ? '-' : '') . $expanded;
        }

        return $trimmed;
    }

    private static function parseZipXlsxAllSheets(string $zipData): array {
        $files = self::unzip($zipData);
        if (empty($files)) {
            return [];
        }

        // Case-insensitive lookup helper since ZIP entry casings can vary
        $fileMap = [];
        foreach ($files as $name => $data) {
            $normalized = ltrim(str_replace('\\', '/', $name), '/');
            $fileMap[strtolower($normalized)] = ['name' => $normalized, 'data' => $data];
        }

        $sharedStrings = [];
        if (isset($fileMap['xl/sharedstrings.xml'])) {
            $sharedStrings = self::parseSharedStrings($fileMap['xl/sharedstrings.xml']['data']);
        }

        $orderedSheets = self::resolveSheetMetadata($fileMap);
        $result = [];

        foreach ($orderedSheets as $meta) {
            $key = strtolower(ltrim($meta['path'], '/'));
            if (!isset($fileMap[$key])) {
                continue;
            }
            $rows = self::parseWorksheetXml($fileMap[$key]['data'], $sharedStrings);
            $result[] = [
                'name' => $meta['name'],
                'state' => $meta['state'],
                'path' => $meta['path'],
                'rows' => $rows,
            ];
        }

        return $result;
    }

    private static function parseSharedStrings(string $xmlString): array {
        $sharedStrings = [];
        libxml_use_internal_errors(true);
        $sstXml = simplexml_load_string($xmlString);
        libxml_clear_errors();
        if (!$sstXml) {
            return $sharedStrings;
        }

        foreach ($sstXml->si as $si) {
            if (isset($si->t)) {
                $sharedStrings[] = (string)$si->t;
            } elseif (isset($si->r)) {
                $str = '';
                foreach ($si->r as $r) {
                    $str .= (string)$r->t;
                }
                $sharedStrings[] = $str;
            } else {
                $sharedStrings[] = '';
            }
        }
        return $sharedStrings;
    }

    private static function resolveSheetMetadata(array $fileMap): array {
        $rels = [];
        if (isset($fileMap['xl/_rels/workbook.xml.rels'])) {
            libxml_use_internal_errors(true);
            $relsXml = simplexml_load_string($fileMap['xl/_rels/workbook.xml.rels']['data']);
            libxml_clear_errors();
            if ($relsXml) {
                foreach ($relsXml->Relationship as $rel) {
                    $id = (string)$rel['Id'];
                    $target = str_replace('\\', '/', (string)$rel['Target']);
                    if ($target !== '' && $target[0] === '/') {
                        $target = ltrim($target, '/');
                    } elseif (stripos($target, 'xl/') !== 0) {
                        $target = 'xl/' . ltrim($target, './');
                    }
                    $rels[$id] = $target;
                }
            }
        }

        $sheets = [];
        if (isset($fileMap['xl/workbook.xml'])) {
            libxml_use_internal_errors(true);
            $wbXml = simplexml_load_string($fileMap['xl/workbook.xml']['data']);
            libxml_clear_errors();
            if ($wbXml && isset($wbXml->sheets->sheet)) {
                $rNs = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
                foreach ($wbXml->sheets->sheet as $sheet) {
                    $attrs = $sheet->attributes();
                    $rAttrs = $sheet->attributes($rNs);
                    $name = (string)($attrs['name'] ?? '');
                    $state = (string)($attrs['state'] ?? 'visible');
                    $rid = (string)($rAttrs['id'] ?? $attrs['id'] ?? '');
                    $path = $rels[$rid] ?? '';
                    if ($path !== '') {
                        $sheets[] = [
                            'name' => $name !== '' ? $name : basename($path),
                            'state' => $state !== '' ? $state : 'visible',
                            'path' => $path,
                        ];
                    }
                }
            }
        }

        if (!empty($sheets)) {
            return $sheets;
        }

        // Fallback: enumerate worksheet XMLs sorted naturally
        $fallbackPaths = [];
        foreach ($fileMap as $lowerPath => $entry) {
            if (preg_match('#^xl/worksheets/sheet\d+\.xml$#i', $lowerPath)) {
                $fallbackPaths[] = $entry['name'];
            }
        }
        natsort($fallbackPaths);
        foreach ($fallbackPaths as $path) {
            $sheets[] = [
                'name' => basename($path, '.xml'),
                'state' => 'visible',
                'path' => $path,
            ];
        }
        return $sheets;
    }

    private static function parseWorksheetXml(string $sheetXmlContent, array $sharedStrings): array {
        libxml_use_internal_errors(true);
        $sheetXml = simplexml_load_string($sheetXmlContent);
        libxml_clear_errors();
        if (!$sheetXml || !isset($sheetXml->sheetData->row)) {
            return [];
        }

        $rows = [];
        foreach ($sheetXml->sheetData->row as $row) {
            $rowCells = [];
            $maxCol = 0;

            foreach ($row->c as $cell) {
                $ref = (string)$cell['r'];
                preg_match('/^([A-Z]+)(\d+)$/i', $ref, $matches);
                $colName = $matches[1] ?? 'A';
                $colIdx = self::colNameToIndex($colName);
                if ($colIdx > $maxCol) {
                    $maxCol = $colIdx;
                }

                $type = (string)$cell['t'];
                $val = '';
                if ($type === 's') {
                    $sIdx = (int)$cell->v;
                    $val = $sharedStrings[$sIdx] ?? '';
                } elseif ($type === 'inlineStr' || isset($cell->is)) {
                    if (isset($cell->is->t)) {
                        $val = (string)$cell->is->t;
                    } elseif (isset($cell->is->r)) {
                        foreach ($cell->is->r as $r) {
                            $val .= (string)$r->t;
                        }
                    }
                } elseif ($type === 'b') {
                    $val = ((string)$cell->v === '1') ? 'TRUE' : 'FALSE';
                } elseif ($type === 'e') {
                    $val = isset($cell->v) ? (string)$cell->v : '#ERROR!';
                } elseif (isset($cell->v)) {
                    $val = (string)$cell->v;
                    if ($type === '' || $type === 'n') {
                        $val = self::normalizeScientificInteger($val);
                    }
                }

                $val = preg_replace('/^\xEF\xBB\xBF/', '', $val);
                $rowCells[$colIdx] = trim($val);
            }

            if (!empty($rowCells)) {
                $denseRow = [];
                for ($i = 0; $i <= $maxCol; $i++) {
                    $denseRow[$i] = $rowCells[$i] ?? '';
                }
                if (!empty(array_filter($denseRow, fn($v) => $v !== ''))) {
                    $rows[] = $denseRow;
                }
            }
        }

        return $rows;
    }

    private static function colNameToIndex(string $col): int {
        $col = strtoupper($col);
        $len = strlen($col);
        $num = 0;
        for ($i = 0; $i < $len; $i++) {
            $num = $num * 26 + (ord($col[$i]) - 64);
        }
        return max(0, $num - 1);
    }

    private static function parseCsv(string $filepath): array {
        $rows = [];
        $handle = fopen($filepath, 'r');
        if ($handle !== false) {
            $firstLine = fgets($handle);
            rewind($handle);
            $delimiter = ',';
            if ($firstLine !== false) {
                if (substr_count($firstLine, "\t") > substr_count($firstLine, ',')) {
                    $delimiter = "\t";
                } elseif (substr_count($firstLine, ';') > substr_count($firstLine, ',')) {
                    $delimiter = ';';
                }
            }

            while (($data = fgetcsv($handle, 10000, $delimiter, '"', '\\')) !== false) {
                $cleanData = array_map(
                    fn($v) => self::normalizeScientificInteger(trim((string)preg_replace('/^\xEF\xBB\xBF/', '', (string)$v))),
                    $data
                );
                if (!empty(array_filter($cleanData, fn($v) => $v !== ''))) {
                    $rows[] = $cleanData;
                }
            }
            fclose($handle);
        }
        return $rows;
    }

    /**
     * Pure-PHP ZIP extractor that reads Central Directory metadata first
     * so archives with data descriptors (flag 0x08, compressedSize = 0 in local header)
     * such as Google Sheets and modern Excel .xlsx exports extract reliably.
     */
    public static function unzip(string $data): array {
        $entries = self::unzipViaCentralDirectory($data);
        if (!empty($entries)) {
            return $entries;
        }
        return self::unzipViaLocalHeaders($data);
    }

    private static function unzipViaCentralDirectory(string $data): array {
        $len = strlen($data);
        if ($len < 22) {
            return [];
        }

        $searchStart = max(0, $len - 65557);
        $eocdPos = strrpos(substr($data, $searchStart), "PK\x05\x06");
        if ($eocdPos === false) {
            return [];
        }
        $eocdOffset = $searchStart + $eocdPos;
        if ($eocdOffset + 22 > $len) {
            return [];
        }

        $totalEntries = unpack('v', substr($data, $eocdOffset + 10, 2))[1];
        $cdOffset = unpack('V', substr($data, $eocdOffset + 16, 4))[1];
        if ($cdOffset >= $len) {
            return [];
        }

        $entries = [];
        $offset = $cdOffset;
        for ($idx = 0; $idx < $totalEntries && $offset + 46 <= $len; $idx++) {
            if (substr($data, $offset, 4) !== "PK\x01\x02") {
                break;
            }

            $method = unpack('v', substr($data, $offset + 10, 2))[1];
            $cSize = unpack('V', substr($data, $offset + 20, 4))[1];
            $nameLen = unpack('v', substr($data, $offset + 28, 2))[1];
            $extraLen = unpack('v', substr($data, $offset + 30, 2))[1];
            $commentLen = unpack('v', substr($data, $offset + 32, 2))[1];
            $localOffset = unpack('V', substr($data, $offset + 42, 4))[1];

            $filename = substr($data, $offset + 46, $nameLen);
            $offset += 46 + $nameLen + $extraLen + $commentLen;

            if ($filename === '' || substr($filename, -1) === '/') {
                continue;
            }
            if ($localOffset + 30 > $len || substr($data, $localOffset, 4) !== "PK\x03\x04") {
                continue;
            }

            $lNameLen = unpack('v', substr($data, $localOffset + 26, 2))[1];
            $lExtraLen = unpack('v', substr($data, $localOffset + 28, 2))[1];
            $dataStart = $localOffset + 30 + $lNameLen + $lExtraLen;
            if ($dataStart + $cSize > $len) {
                continue;
            }

            $compressed = substr($data, $dataStart, $cSize);
            if ($method === 0) {
                $entries[$filename] = $compressed;
            } elseif ($method === 8) {
                $inflated = @gzinflate($compressed);
                if ($inflated !== false) {
                    $entries[$filename] = $inflated;
                }
            }
        }

        return $entries;
    }

    private static function unzipViaLocalHeaders(string $data): array {
        $entries = [];
        $offset = 0;
        $len = strlen($data);

        while ($offset + 30 < $len) {
            if (substr($data, $offset, 4) !== "PK\x03\x04") {
                $next = strpos($data, "PK\x03\x04", $offset + 1);
                if ($next === false) {
                    break;
                }
                $offset = $next;
            }

            $method = unpack('v', substr($data, $offset + 8, 2))[1];
            $cSize = unpack('V', substr($data, $offset + 18, 4))[1];
            $nameLen = unpack('v', substr($data, $offset + 26, 2))[1];
            $extraLen = unpack('v', substr($data, $offset + 28, 2))[1];

            $filename = substr($data, $offset + 30, $nameLen);
            $dataStart = $offset + 30 + $nameLen + $extraLen;
            if ($dataStart + $cSize > $len) {
                break;
            }

            $compressed = substr($data, $dataStart, $cSize);
            if ($method === 0) {
                $entries[$filename] = $compressed;
            } elseif ($method === 8) {
                $inflated = @gzinflate($compressed);
                if ($inflated !== false) {
                    $entries[$filename] = $inflated;
                }
            }

            $offset = $dataStart + $cSize;
        }

        return $entries;
    }
}
