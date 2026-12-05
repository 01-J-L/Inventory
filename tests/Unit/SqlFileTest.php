<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\SqlFile;
use RuntimeException;
use Tests\TestCase;

final class SqlFileTest extends TestCase
{
    public function testSplitsOnSemicolonsAndDropsComments(): void
    {
        $sql = "-- header comment\nCREATE TABLE a (id INT); # hash comment\n/* block\n comment; */ INSERT INTO a VALUES (1);\n";
        $this->assertSame(['CREATE TABLE a (id INT)', 'INSERT INTO a VALUES (1)'], SqlFile::split($sql));
    }

    public function testIgnoresDelimitersInsideStringsAndIdentifiers(): void
    {
        $sql = "INSERT INTO t (`we;ird`) VALUES ('a;b', \"c;d\", 'it''s; fine', 'back\\'slash;');SELECT 2;";
        $parts = SqlFile::split($sql);
        $this->assertSame(2, count($parts));
        $this->assertContains("'it''s; fine'", $parts[0]);
        $this->assertSame('SELECT 2', $parts[1]);
    }

    public function testHandlesDelimiterBlocksForTriggers(): void
    {
        $sql = "CREATE TABLE x (id INT);\nDELIMITER \$\$\nCREATE TRIGGER t BEFORE INSERT ON x FOR EACH ROW\nBEGIN\n  SET NEW.id = 1;\n  SET @a = 2;\nEND\$\$\nDELIMITER ;\nSELECT 1;";
        $parts = SqlFile::split($sql);
        $this->assertSame(3, count($parts));
        $this->assertContains('SET NEW.id = 1;', $parts[1], 'semicolons inside the trigger body are kept');
        $this->assertSame('SELECT 1', $parts[2]);
    }

    public function testDoubleDashWithoutSpaceIsNotAComment(): void
    {
        $this->assertSame(['SELECT 5--2'], SqlFile::split('SELECT 5--2;'));
    }

    public function testUnterminatedStringIsReported(): void
    {
        $this->assertThrows(RuntimeException::class, fn () => SqlFile::split("SELECT 'open;"));
    }

    public function testProjectMigrationsSplitIntoExpectedStatementCounts(): void
    {
        $count = 0;
        foreach (glob(base_path('database/migrations/*.sql')) as $file) {
            $count += count(SqlFile::statementsFromFile($file));
        }
        // 0001-0010: 27 tables + 1 ALTER + 36 triggers = 64 statements (schema_migrations is created by the migrator).
        // 0011: 4 ALTER + 2 DROP TRIGGER + 2 UPDATE (one-time back-fill) + 8 triggers + 1 table + 1 INSERT = 18.
        // 0012 (MAIN / KMB): 104 statements, generated from one list of tables (see the file header).
        $this->assertSame(186, $count);
    }
}
