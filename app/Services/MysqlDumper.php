<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use RuntimeException;
use Spatie\DbDumper\DbDumper;

/**
 * Dumps the default MySQL/MariaDB connection with PHP only, for hosts where mysqldump can't be executed
 * Each statement ends with ";" at the end of a line, as BackupRestoreService::importDump() expects
 */
class MysqlDumper extends DbDumper
{
    // Rows per INSERT statement
    private const BATCH_SIZE = 100;

    public function dumpToFile(string $dumpFile): void
    {
        $db = DB::connection();
        $pdo = $db->getPdo();
        $file = fopen($dumpFile, 'w');
        if ($file === false) {
            throw new RuntimeException("Unable to open $dumpFile for writing.");
        }

        // Read all tables at the same point in time, like mysqldump --single-transaction. Starting a transaction would
        // commit an already open one, so in that case the dump reads within it.
        $ownTransaction = $db->transactionLevel() === 0;
        if ($ownTransaction) {
            $db->unprepared('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $db->unprepared('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
        }
        try {
            fwrite($file, "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n");
            foreach ($db->getSchemaBuilder()->getTables($db->getDatabaseName()) as $table) {
                $name = '`' . str_replace('`', '``', $table['name']) . '`';
                $create = $db->selectOne("SHOW CREATE TABLE $name");
                fwrite($file, "\nDROP TABLE IF EXISTS $name;\n" . $create->{'Create Table'} . ";\n");

                // Write rows as multi-row INSERT statements, quoting escapes line breaks so each row stays on one line
                $rows = [];
                foreach ($db->table($table['name'])->cursor() as $row) {
                    $values = array_map(
                        fn($value) => $value === null ? 'NULL' : $pdo->quote((string) $value),
                        (array) $row,
                    );
                    $rows[] = '(' . implode(',', $values) . ')';
                    if (count($rows) === self::BATCH_SIZE) {
                        fwrite($file, "INSERT INTO $name VALUES " . implode(',', $rows) . ";\n");
                        $rows = [];
                    }
                }
                if ($rows) {
                    fwrite($file, "INSERT INTO $name VALUES " . implode(',', $rows) . ";\n");
                }
            }
            fwrite($file, "\nSET FOREIGN_KEY_CHECKS=1;\n");
        } finally {
            if ($ownTransaction) {
                $db->unprepared('COMMIT');
            }
            fclose($file);
        }
    }
}
