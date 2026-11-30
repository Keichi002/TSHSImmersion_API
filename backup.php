<?php

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/helpers.php';

applyCorsHeaders('GET, OPTIONS');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

header('Content-Type: application/sql; charset=utf-8');

try {
    $pdo = getConnection();
    $dbName = DB_NAME;

    $filename = "tshs_portal_backup_" . date('Y-m-d_H-i-s') . ".sql";
    header("Content-Disposition: attachment; filename=\"{$filename}\"");

    $output = "-- TSHS Work Immersion Management Portal Database Dump\n";
    $output .= "-- Generated: " . date('Y-m-d H:i:s') . "\n";
    $output .= "-- Host: " . DB_HOST . " | Database: " . DB_NAME . "\n";
    $output .= "-- ------------------------------------------------------\n\n";
    $output .= "SET FOREIGN_KEY_CHECKS=0;\n";
    $output .= "CREATE DATABASE IF NOT EXISTS `{$dbName}` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;\n";
    $output .= "USE `{$dbName}`;\n\n";

    $tablesStmt = $pdo->query("SHOW TABLES");
    $tables = $tablesStmt->fetchAll(PDO::FETCH_COLUMN);

    foreach ($tables as $table) {
        if (!preg_match('/^[a-zA-Z0-9_]+$/', (string)$table)) {
            continue;
        }
        $escapedTable = "`" . str_replace("`", "``", $table) . "`";
        $output .= "--\n-- Table structure for table {$escapedTable}\n--\n";
        $output .= "DROP TABLE IF EXISTS {$escapedTable};\n";

        $createStmt = $pdo->query("SHOW CREATE TABLE {$escapedTable}");
        $createRow = $createStmt->fetch(PDO::FETCH_NUM);
        $output .= $createRow[1] . ";\n\n";

        $rowsStmt = $pdo->query("SELECT * FROM {$escapedTable}");
        $rows = $rowsStmt->fetchAll(PDO::FETCH_ASSOC);

        if (!empty($rows)) {
            $output .= "--\n-- Dumping data for table `{$table}`\n--\n";
            foreach ($rows as $row) {
                $keys = array_map(function($k) { return "`" . str_replace("`", "``", $k) . "`"; }, array_keys($row));
                $values = array_map(function($v) use ($pdo) {
                    if ($v === null) return 'NULL';
                    return $pdo->quote($v);
                }, array_values($row));

                $output .= "INSERT INTO `{$table}` (" . implode(', ', $keys) . ") VALUES (" . implode(', ', $values) . ");\n";
            }
            $output .= "\n";
        }
    }

    $output .= "SET FOREIGN_KEY_CHECKS=1;\n";
    $output .= "-- Dump completed on " . date('Y-m-d H:i:s') . "\n";

    echo $output;
} catch (Throwable $e) {
    setCorsHeaders('GET, OPTIONS');
    jsonError('Failed to generate SQL database backup: ' . $e->getMessage(), 500);
}
