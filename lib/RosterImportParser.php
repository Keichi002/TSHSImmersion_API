<?php

require_once __DIR__ . '/SimpleXlsxReader.php';

class RosterImportParser {
    /**
     * Parses a roster file (.xlsx or .csv/.tsv) into normalized candidate student rows,
     * automatically selecting the best worksheet and filtering out banners, overviews,
     * formula errors, and Google Form setup guide rows.
     *
     * @return array{sheetName:string, rawRowCount:int, rows:array<int, array<string, mixed>>}
     */
    public static function parseFile(string $filepath): array {
        $sheets = SimpleXlsxReader::parseAllSheets($filepath);
        if (empty($sheets)) {
            return ['sheetName' => '', 'rawRowCount' => 0, 'rows' => []];
        }

        $selected = self::selectBestSheet($sheets);
        $rawRows = $selected['rows'];
        if (empty($rawRows)) {
            return ['sheetName' => $selected['name'], 'rawRowCount' => 0, 'rows' => []];
        }

        $headerIdx = $selected['headerIdx'];
        $cols = $selected['columns'];
        $parsed = self::extractRowsFromSheet($rawRows, $headerIdx, $cols);

        return [
            'sheetName' => $selected['name'],
            'rawRowCount' => count($rawRows),
            'rows' => $parsed,
        ];
    }

    /**
     * Detects student roster header columns in a candidate row.
     * Returns null if the row does not represent a student roster header.
     */
    public static function detectHeaderColumns(array $candRow): ?array {
        $normalized = array_map(
            fn($cell) => strtolower(trim((string)preg_replace('/^\xEF\xBB\xBF/', '', (string)$cell))),
            $candRow
        );

        // Explicitly reject Google Form Field Guide header row
        $joined = implode(' | ', $normalized);
        if (strpos($joined, 'form question') !== false || strpos($joined, 'recommended question type') !== false) {
            return null;
        }

        $timestampIdx = -1;
        $nameIdx = -1;
        $firstNameIdx = -1;
        $middleNameIdx = -1;
        $lastNameIdx = -1;
        $lrnIdx = -1;
        $emailIdx = -1;
        $birthDateIdx = -1;
        $ageIdx = -1;
        $placeOfBirthIdx = -1;
        $genderIdx = -1;
        $civilStatusIdx = -1;
        $contactIdx = -1;
        $trackIdx = -1;
        $sectionIdx = -1;
        $companyIdx = -1;

        foreach ($normalized as $idx => $clean) {
            if ($clean === '') {
                continue;
            }
            if ($timestampIdx === -1 && preg_match('/submission\s*timestamp|^timestamp$|submitted\s*at|date\s*submitted/i', $clean)) {
                $timestampIdx = $idx;
            } elseif ($firstNameIdx === -1 && preg_match('/first\s*name|given\s*name/i', $clean)) {
                $firstNameIdx = $idx;
            } elseif ($middleNameIdx === -1 && preg_match('/middle\s*name|middle\s*initial/i', $clean)) {
                $middleNameIdx = $idx;
            } elseif ($lastNameIdx === -1 && preg_match('/last\s*name|surname|family\s*name/i', $clean)) {
                $lastNameIdx = $idx;
            } elseif ($nameIdx === -1 && preg_match('/full\s*name|student\s*name|learner\s*name|^name$/i', $clean)) {
                $nameIdx = $idx;
            } elseif ($lrnIdx === -1 && preg_match('/learner\s*reference\s*number|learner\s*ref|\blrn\b|ref\s*no/i', $clean)) {
                $lrnIdx = $idx;
            } elseif ($emailIdx === -1 && preg_match('/contact\s*email|student\s*gmail|gmail|e?-?mail/i', $clean)) {
                $emailIdx = $idx;
            } elseif ($birthDateIdx === -1 && preg_match('/birth\s*date|birthdate|date\s*of\s*birth|\bdob\b/i', $clean)) {
                $birthDateIdx = $idx;
            } elseif ($ageIdx === -1 && preg_match('/^age$/i', $clean)) {
                $ageIdx = $idx;
            } elseif ($placeOfBirthIdx === -1 && preg_match('/place\s*of\s*birth|birth\s*place|birthplace/i', $clean)) {
                $placeOfBirthIdx = $idx;
            } elseif ($genderIdx === -1 && preg_match('/sex\s*\(\s*gender\s*\)|\bgender\b|\bsex\b/i', $clean)) {
                $genderIdx = $idx;
            } elseif ($civilStatusIdx === -1 && preg_match('/civil\s*status|marital\s*status/i', $clean)) {
                $civilStatusIdx = $idx;
            } elseif ($contactIdx === -1 && preg_match('/contact\s*no|contact\s*num|phone|mobile|cellphone|tel/i', $clean)) {
                $contactIdx = $idx;
            } elseif ($contactIdx === -1 && preg_match('/\bcontact\b/i', $clean)) {
                $contactIdx = $idx;
            } elseif ($trackIdx === -1 && preg_match('/track|strand/i', $clean)) {
                $trackIdx = $idx;
            } elseif ($sectionIdx === -1 && preg_match('/section/i', $clean)) {
                $sectionIdx = $idx;
            } elseif ($companyIdx === -1 && preg_match('/company|partner/i', $clean)) {
                $companyIdx = $idx;
            }
        }

        $hasNameCols = ($nameIdx !== -1) || ($firstNameIdx !== -1 && $lastNameIdx !== -1);
        if (!$hasNameCols || $lrnIdx === -1 || ($nameIdx !== -1 && $nameIdx === $lrnIdx)) {
            return null;
        }

        return [
            'timestamp' => $timestampIdx,
            'name' => $nameIdx,
            'firstName' => $firstNameIdx,
            'middleName' => $middleNameIdx,
            'lastName' => $lastNameIdx,
            'lrn' => $lrnIdx,
            'email' => $emailIdx,
            'birthDate' => $birthDateIdx,
            'age' => $ageIdx,
            'placeOfBirth' => $placeOfBirthIdx,
            'gender' => $genderIdx,
            'civilStatus' => $civilStatusIdx,
            'contact' => $contactIdx,
            'track' => $trackIdx,
            'section' => $sectionIdx,
            'company' => $companyIdx,
        ];
    }

    private static function selectBestSheet(array $sheets): array {
        $best = null;
        $bestScore = PHP_INT_MIN;

        foreach ($sheets as $sheet) {
            $rawRows = $sheet['rows'] ?? [];
            if (empty($rawRows)) {
                continue;
            }

            $scanLimit = min(count($rawRows), 60);
            $headerIdx = -1;
            $columns = null;
            for ($r = 0; $r < $scanLimit; $r++) {
                $detected = self::detectHeaderColumns($rawRows[$r]);
                if ($detected !== null) {
                    $headerIdx = $r;
                    $columns = $detected;
                    break;
                }
            }

            if ($columns === null) {
                continue;
            }

            $extracted = self::extractRowsFromSheet($rawRows, $headerIdx, $columns);
            $validCount = count(array_filter(
                $extracted,
                fn($item) => ($item['fullName'] ?? '') !== '' && ($item['lrn'] ?? '') !== ''
            ));

            $score = ($validCount * 10);
            if (($sheet['state'] ?? 'visible') === 'visible') {
                $score += 50;
            }
            if (($columns['email'] ?? -1) >= 0) {
                $score += 20;
            }

            $sheetName = strtolower($sheet['name'] ?? '');
            if (preg_match('/formatted\s*data|form[_\s]*responses|roster|student/i', $sheetName)) {
                $score += 20;
            }
            if (preg_match('/dashboard|overview|form\s*setup|field\s*guide/i', $sheetName)) {
                $score -= 40;
            }

            if ($score > $bestScore) {
                $bestScore = $score;
                $best = [
                    'name' => $sheet['name'] ?? '',
                    'rows' => $rawRows,
                    'headerIdx' => $headerIdx,
                    'columns' => $columns,
                ];
            }
        }

        if ($best !== null) {
            return $best;
        }

        // Legacy fallback: take first non-empty visible sheet with default [0 => name, 1 => lrn, 2 => email]
        $fallbackSheet = $sheets[0];
        foreach ($sheets as $sheet) {
            if (($sheet['state'] ?? 'visible') === 'visible' && !empty($sheet['rows'])) {
                $fallbackSheet = $sheet;
                break;
            }
        }

        return [
            'name' => $fallbackSheet['name'] ?? '',
            'rows' => $fallbackSheet['rows'] ?? [],
            'headerIdx' => 0,
            'columns' => [
                'timestamp' => -1,
                'name' => 0,
                'firstName' => -1,
                'middleName' => -1,
                'lastName' => -1,
                'lrn' => 1,
                'email' => 2,
                'birthDate' => -1,
                'age' => -1,
                'placeOfBirth' => -1,
                'gender' => -1,
                'civilStatus' => -1,
                'contact' => -1,
                'track' => -1,
                'section' => -1,
                'company' => -1,
            ],
        ];
    }

    private static function extractRowsFromSheet(array $rows, int $headerRowIdx, array $cols): array {
        $extracted = [];
        $seenLrns = [];
        $inNonStudentSection = false;
        $total = count($rows);

        for ($i = $headerRowIdx + 1; $i < $total; $i++) {
            $row = $rows[$i];
            $rowNum = $i + 1;

            // Check if this row starts another valid roster header block (e.g. Form_Responses inside concatenated CSV)
            $newHeader = self::detectHeaderColumns($row);
            if ($newHeader !== null) {
                $cols = $newHeader;
                $inNonStudentSection = false;
                continue;
            }

            if (self::startsNonStudentSection($row)) {
                $inNonStudentSection = true;
                continue;
            }

            if ($inNonStudentSection) {
                continue;
            }

            $nameIdx = $cols['name'] ?? -1;
            $firstNameIdx = $cols['firstName'] ?? -1;
            $middleNameIdx = $cols['middleName'] ?? -1;
            $lastNameIdx = $cols['lastName'] ?? -1;
            $lrnIdx = $cols['lrn'];
            $emailIdx = $cols['email'];
            $birthDateIdx = $cols['birthDate'] ?? -1;
            $ageIdx = $cols['age'] ?? -1;
            $placeOfBirthIdx = $cols['placeOfBirth'] ?? -1;
            $genderIdx = $cols['gender'] ?? -1;
            $civilStatusIdx = $cols['civilStatus'] ?? -1;
            $contactIdx = $cols['contact'];
            $trackIdx = $cols['track'];
            $sectionIdx = $cols['section'];
            $companyIdx = $cols['company'];

            $firstName = $firstNameIdx >= 0 ? trim((string)($row[$firstNameIdx] ?? '')) : '';
            $middleName = $middleNameIdx >= 0 ? trim((string)($row[$middleNameIdx] ?? '')) : '';
            $lastName = $lastNameIdx >= 0 ? trim((string)($row[$lastNameIdx] ?? '')) : '';
            $fullName = $nameIdx >= 0 ? trim((string)($row[$nameIdx] ?? '')) : '';
            if ($fullName === '' && ($firstName !== '' || $lastName !== '')) {
                $fullName = trim(implode(' ', array_filter([$firstName, $middleName, $lastName], fn($v) => $v !== '')));
            }

            $rawLrn = trim((string)($row[$lrnIdx] ?? ''));
            $lrn = SimpleXlsxReader::normalizeScientificInteger($rawLrn);
            $email = $emailIdx >= 0 ? trim((string)($row[$emailIdx] ?? '')) : '';
            $rawBirthDate = $birthDateIdx >= 0 ? trim((string)($row[$birthDateIdx] ?? '')) : '';
            $birthDate = self::normalizeBirthDateValue($rawBirthDate);
            $rawAge = $ageIdx >= 0 ? trim((string)($row[$ageIdx] ?? '')) : '';
            $age = ($rawAge !== '' && preg_match('/^\d{1,3}(?:\.0+)?$/', $rawAge)) ? (int)(float)$rawAge : null;
            $placeOfBirth = $placeOfBirthIdx >= 0 ? trim((string)($row[$placeOfBirthIdx] ?? '')) : '';
            $rawGender = $genderIdx >= 0 ? trim((string)($row[$genderIdx] ?? '')) : '';
            $gender = self::normalizeGenderValue($rawGender);
            $civilStatus = $civilStatusIdx >= 0 ? trim((string)($row[$civilStatusIdx] ?? '')) : '';
            $contactNumber = $contactIdx >= 0 ? trim((string)($row[$contactIdx] ?? '')) : '';
            $track = ($trackIdx >= 0 && !empty($row[$trackIdx])) ? trim((string)$row[$trackIdx]) : '';
            $section = ($sectionIdx >= 0 && !empty($row[$sectionIdx])) ? trim((string)$row[$sectionIdx]) : '';
            $company = ($companyIdx >= 0 && !empty($row[$companyIdx])) ? trim((string)$row[$companyIdx]) : null;

            // Skip secondary template header rows or banner/overview/guide rows
            if (self::isNonStudentRow($row, $fullName, $lrn, $email)) {
                continue;
            }

            // Fallback: inspect other cells in the row for an email address
            if ($email === '') {
                foreach ($row as $cIdx => $cellVal) {
                    if (in_array($cIdx, [$nameIdx, $firstNameIdx, $middleNameIdx, $lastNameIdx, $lrnIdx, $birthDateIdx, $ageIdx, $placeOfBirthIdx, $genderIdx, $civilStatusIdx, $cols['timestamp'] ?? -1], true)) {
                        continue;
                    }
                    $candidate = preg_replace('/^mailto:/i', '', trim((string)$cellVal));
                    if ($candidate !== '' && filter_var($candidate, FILTER_VALIDATE_EMAIL)) {
                        $email = $candidate;
                        break;
                    }
                }
            } elseif (stripos($email, 'mailto:') === 0) {
                $email = trim(substr($email, 7));
            }

            // Disambiguate email vs phone number
            if ($email !== '' && strpos($email, '@') === false && preg_match('/^[0-9\-\+\s\(\)]+$/', $email)) {
                if ($contactNumber === '') {
                    $contactNumber = $email;
                }
                $email = '';
            }
            if ($contactNumber !== '' && strpos($contactNumber, '@') !== false) {
                if ($email === '') {
                    $email = $contactNumber;
                }
                $contactNumber = '';
            }

            if ($fullName === '' && $lrn === '' && $email === '') {
                continue;
            }

            // Deduplicate repeated LRN rows across concatenated tabs in one upload
            if ($lrn !== '') {
                if (isset($seenLrns[$lrn])) {
                    continue;
                }
                $seenLrns[$lrn] = true;
            }

            $extracted[] = [
                'rowNum' => $rowNum,
                'fullName' => $fullName,
                'firstName' => $firstName,
                'middleName' => $middleName,
                'lastName' => $lastName,
                'lrn' => $lrn,
                'email' => $email,
                'birthDate' => $birthDate,
                'dob' => $birthDate,
                'age' => $age,
                'placeOfBirth' => $placeOfBirth,
                'gender' => $gender,
                'civilStatus' => $civilStatus,
                'contactNumber' => $contactNumber,
                'track' => $track,
                'section' => $section,
                'company' => $company,
            ];
        }

        return $extracted;
    }

    public static function normalizeBirthDateValue(string $raw): string {
        $clean = trim($raw);
        if ($clean === '' || preg_match('/^(birth\s*date|birthdate|date\s*of\s*birth|dob)$/i', $clean)) {
            return '';
        }
        // Excel serial date (e.g. 38426 -> 2005-03-15)
        if (is_numeric($clean)) {
            $serial = (float)$clean;
            if ($serial >= 15000 && $serial <= 65000) {
                $days = (int)floor($serial);
                try {
                    $base = new \DateTimeImmutable('1899-12-30');
                    return $base->modify("+{$days} days")->format('Y-m-d');
                } catch (\Throwable $e) {
                    return $clean;
                }
            }
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $clean)) {
            return $clean;
        }
        $ts = strtotime($clean);
        if ($ts !== false) {
            return date('Y-m-d', $ts);
        }
        return $clean;
    }

    public static function normalizeGenderValue(string $raw): string {
        $clean = strtolower(trim($raw));
        if ($clean === '' || in_array($clean, ['sex (gender)', 'gender', 'sex'], true)) {
            return '';
        }
        if ($clean === 'm' || $clean === 'male') {
            return 'Male';
        }
        if ($clean === 'f' || $clean === 'female') {
            return 'Female';
        }
        return trim($raw);
    }

    private static function startsNonStudentSection(array $row): bool {
        $nonEmpty = array_values(array_filter(array_map('trim', $row), fn($v) => $v !== ''));
        if (empty($nonEmpty)) {
            return false;
        }
        $first = strtolower($nonEmpty[0]);
        $joined = strtolower(implode(' | ', $nonEmpty));

        if (preg_match('/^(work immersion data \| overview|work immersion \| data overview|google form field guide|connect your form|data quality checks|data quality monitoring|total submissions|total students)\b/i', $first)) {
            return true;
        }
        if (strpos($joined, 'form question') !== false && strpos($joined, 'recommended question type') !== false) {
            return true;
        }
        return false;
    }

    private static function isNonStudentRow(array $row, string $fullName, string $lrn, string $email): bool {
        $nameLower = strtolower(trim($fullName));
        $lrnLower = strtolower(trim($lrn));

        // Skip template headers with parenthetical examples (e.g. "Full name ( e.g. John Leo Flores)")
        if (preg_match('/\(\s*e\.g\./i', $fullName) || preg_match('/\(\s*e\.g\./i', $lrn)) {
            return true;
        }

        // Secondary template row ("FULL NAME | LRN (12 DIGITS)")
        if (in_array($nameLower, ['full name', 'learner name', 'student name', 'name'], true)
            && (strpos($lrnLower, 'lrn') !== false || strpos($lrnLower, 'digit') !== false)) {
            return true;
        }

        // Google Form Field Guide question-type values
        if (in_array($lrnLower, ['short answer', 'paragraph', 'multiple choice', 'checkboxes', 'dropdown', 'recommended question type'], true)) {
            return true;
        }

        // Formula error tokens or dashboard/overview/guide rows
        foreach ($row as $cell) {
            $cellTrim = trim((string)$cell);
            if (in_array(strtoupper($cellTrim), ['#REF!', '#NAME?', '#VALUE!', '#N/A', '#DIV/0!', '#ERROR!'], true)) {
                return true;
            }
        }

        $firstCell = '';
        foreach ($row as $cell) {
            $t = trim((string)$cell);
            if ($t !== '') {
                $firstCell = $t;
                break;
            }
        }
        $firstLower = strtolower($firstCell);

        $bannerPrefixes = [
            'tagoloan senior high school',
            'work immersion',
            'official student information collected',
            'live summary of',
            'total submissions',
            'total students',
            'unique lrn',
            'missing details',
            'data quality',
            'duplicate lrn entries',
            'entries with ',
            'records with ',
            'google form field guide',
            'form question',
            'connect your form',
            'tip:',
            'note:',
            'full name (e.g.',
            'first name (e.g.',
            'last name (e.g.',
            'submission timestamp',
            'lrn (e.g.',
            'contact email (johnleof',
            'birth date',
            'birthdate',
            'place of birth',
            'sex (gender)',
            'civil status',
            'contact number',
        ];
        foreach ($bannerPrefixes as $prefix) {
            if (strpos($firstLower, $prefix) === 0 || ($nameLower !== '' && strpos($nameLower, $prefix) === 0)) {
                return true;
            }
        }

        if (preg_match('/^\d+\.\s+(?:in\s+google\s+forms|in\s+the\s+response|to\s+populate|do\s+not\s+rename)\b/i', $firstCell)) {
            return true;
        }

        return false;
    }
}
