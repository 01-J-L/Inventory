<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Database;
use App\Core\Model;
use App\Exceptions\HttpException;
use App\Services\HealthCheckService;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Tests\TestCase;

/** Test model over a temporary table. */
final class TempProduct extends Model
{
    protected static string $table = '_t_products';
    protected static array $fillable = ['name', 'price'];
    protected static ?string $statusColumn = 'status';
}

final class DatabaseTest extends TestCase
{
    private Database $db;

    public function setUp(): void
    {
        $this->db = $this->dbOrSkip();
        $this->db->query('DROP TEMPORARY TABLE IF EXISTS _t_products');
        $this->db->query(
            'CREATE TEMPORARY TABLE _t_products (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                name VARCHAR(150) NOT NULL,
                price DECIMAL(14,2) NOT NULL DEFAULT 0,
                stock_qty INT UNSIGNED NOT NULL DEFAULT 0,
                status VARCHAR(20) NOT NULL DEFAULT \'active\',
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
    }

    public function tearDown(): void
    {
        if (isset($this->db)) {
            $this->db->query('DROP TEMPORARY TABLE IF EXISTS _t_products');
        }
    }

    public function testConnectionUsesUtcAndUtf8mb4(): void
    {
        $info = $this->db->serverInfo();
        $this->assertTrue(in_array($info['tz'], ['+00:00', 'UTC'], true), 'session time zone is UTC');
        $this->assertSame('utf8mb4', $info['charset']);
        $this->assertTrue($info['innodb']);
    }

    public function testPreparedStatementsTreatInjectionAsPlainData(): void
    {
        $evil = "x'); DROP TABLE _t_products; --";
        $id = TempProduct::create(['name' => $evil, 'price' => '1.00']);
        $this->assertSame($evil, TempProduct::find($id)['name']);
        $this->assertSame(1, TempProduct::count(), 'table still exists with one row');

        $found = $this->db->fetchAll('SELECT id FROM _t_products WHERE name = ?', ["' OR '1'='1"]);
        $this->assertSame([], $found, 'classic OR 1=1 matches nothing');
    }

    public function testIdentifierQuotingRejectsSql(): void
    {
        $this->assertSame('`products`', Database::identifier('products'));
        $this->assertSame('`p`.`name`', Database::identifier('p.name'));
        $this->assertThrows(InvalidArgumentException::class, fn () => Database::identifier('products; DROP TABLE users'));
        $this->assertThrows(InvalidArgumentException::class, fn () => Database::identifier('name`'));
        $this->assertThrows(InvalidArgumentException::class, fn () => TempProduct::where(['name = 1 OR 1' => 'x']));
    }

    public function testDecimalsRoundTripExactly(): void
    {
        $id = TempProduct::create(['name' => 'FULVATEMAX (500 ML)', 'price' => '377278.58']);
        $this->assertSame('377278.58', (string) TempProduct::find($id)['price']);
    }

    public function testStrictModeRefusesBadData(): void
    {
        $this->assertThrows(\PDOException::class, fn () => $this->db->execute(
            'INSERT INTO _t_products (name, price, stock_qty, created_at, updated_at) VALUES (?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())',
            ['Negative stock', '1.00', -5]
        ), 'negative value into UNSIGNED column');
        $this->assertThrows(\PDOException::class, fn () => $this->db->execute(
            'INSERT INTO _t_products (name, price, created_at, updated_at) VALUES (?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())',
            [str_repeat('A', 151), '1.00']
        ), 'too-long name is refused, not truncated');
    }

    public function testTransactionCommitsOnSuccess(): void
    {
        $id = $this->db->transaction(fn (Database $tx) => $tx->insert('_t_products', [
            'name' => 'HUMIVET', 'price' => '10.00', 'created_at' => gmdate('Y-m-d H:i:s'), 'updated_at' => gmdate('Y-m-d H:i:s'),
        ]));
        $this->assertTrue($id > 0);
        $this->assertSame(1, TempProduct::count());
    }

    public function testTransactionRollsBackEverythingOnFailure(): void
    {
        TempProduct::create(['name' => 'WAKOUCHA BLACK TEA', 'price' => '100.00']);
        $this->assertThrows(RuntimeException::class, function (): void {
            $this->db->transaction(function (Database $tx): void {
                $tx->execute('UPDATE _t_products SET stock_qty = stock_qty + 10');
                $tx->insert('_t_products', ['name' => 'V-comb', 'price' => '5.00', 'created_at' => gmdate('Y-m-d H:i:s'), 'updated_at' => gmdate('Y-m-d H:i:s')]);
                throw new RuntimeException('payment failed');
            });
        });
        $this->assertSame(1, TempProduct::count(), 'insert was rolled back');
        $this->assertSame(0, (int) $this->db->fetchValue('SELECT stock_qty FROM _t_products LIMIT 1'), 'update was rolled back');
        $this->assertFalse($this->db->inTransaction());
    }

    public function testNestedTransactionJoinsTheOuterOne(): void
    {
        $this->assertThrows(RuntimeException::class, function (): void {
            $this->db->transaction(function (Database $tx): void {
                $tx->transaction(fn (Database $inner) => $inner->insert('_t_products', [
                    'name' => 'Inner', 'price' => '1.00', 'created_at' => gmdate('Y-m-d H:i:s'), 'updated_at' => gmdate('Y-m-d H:i:s'),
                ]));
                throw new RuntimeException('outer fails after inner succeeded');
            });
        });
        $this->assertSame(0, TempProduct::count(), 'inner work is undone with the outer transaction');
    }

    public function testModelOnlyWritesFillableColumns(): void
    {
        $id = TempProduct::create(['name' => 'Wuji Fan', 'price' => '250.00', 'stock_qty' => 9999, 'status' => 'hacked']);
        $row = TempProduct::find($id);
        $this->assertSame(0, (int) $row['stock_qty'], 'stock_qty is not fillable');
        $this->assertSame('active', $row['status']);

        TempProduct::update($id, ['price' => '260.00', 'stock_qty' => 5]);
        $row = TempProduct::find($id);
        $this->assertSame('260.00', (string) $row['price']);
        $this->assertSame(0, (int) $row['stock_qty']);
    }

    public function testRecordsCannotBeHardDeletedByDefault(): void
    {
        $id = TempProduct::create(['name' => 'TickFlea Remover', 'price' => '1.00']);
        $this->assertThrows(LogicException::class, fn () => TempProduct::delete($id));
        TempProduct::archive($id);
        $this->assertSame('inactive', TempProduct::find($id)['status']);
    }

    public function testFindOrFailAndRowLockRules(): void
    {
        $e = $this->assertThrows(HttpException::class, fn () => TempProduct::findOrFail(999999));
        $this->assertSame(404, $e->status());
        $this->assertThrows(LogicException::class, fn () => TempProduct::findForUpdate(1), 'lock outside a transaction');

        $id = TempProduct::create(['name' => '1L PET Bottles', 'price' => '1.00']);
        $row = $this->db->transaction(fn () => TempProduct::findForUpdate($id));
        $this->assertSame('1L PET Bottles', $row['name']);
    }

    public function testPaginationClampsPageAndSize(): void
    {
        foreach (range(1, 25) as $i) {
            TempProduct::create(['name' => "Item {$i}", 'price' => '1.00']);
        }
        $page = TempProduct::paginate(99, 10);
        $this->assertSame(3, $page['page'], 'page past the end becomes the last page');
        $this->assertSame(5, count($page['data']));
        $this->assertSame(25, $page['total']);
        $this->assertSame(100, TempProduct::paginate(1, 5000)['per_page'], 'per-page capped at 100');
    }

    public function testHealthCheckReportsReady(): void
    {
        $result = (new HealthCheckService($this->db))->run();
        $failed = array_filter($result['checks'], static fn ($c) => $c['status'] === 'fail');
        $this->assertSame([], array_values($failed), 'no failed checks');
        $this->assertTrue($result['ready']);
    }
}
