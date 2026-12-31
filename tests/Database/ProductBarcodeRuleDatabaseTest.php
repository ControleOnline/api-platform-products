<?php

namespace ControleOnline\Tests\Database;

use ControleOnline\Service\ProductBarcodeRule;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Tools\DsnParser;
use PHPUnit\Framework\TestCase;

/** Needs an empty MySQL database in BARCODE_TEST_DB_URL; skipped without it. */
final class ProductBarcodeRuleDatabaseTest extends TestCase
{
    private Connection $db;
    private ProductBarcodeRule $rule;

    protected function setUp(): void
    {
        $url = (string) getenv('BARCODE_TEST_DB_URL');
        if ($url === '') {
            self::markTestSkipped('BARCODE_TEST_DB_URL not set.');
        }
        $this->db = DriverManager::getConnection((new DsnParser())->parse($url));
        $this->rule = new ProductBarcodeRule();
        $this->db->executeStatement('DROP TABLE IF EXISTS product_barcode');
        $this->db->executeStatement('DROP TABLE IF EXISTS product');
        $this->db->executeStatement('CREATE TABLE product (id INT PRIMARY KEY, company_id INT NOT NULL, product VARCHAR(255), active TINYINT DEFAULT 1)');
        $this->db->executeStatement("CREATE TABLE product_barcode (id INT AUTO_INCREMENT PRIMARY KEY, product_id INT NOT NULL,
            variation_id VARCHAR(64) NOT NULL DEFAULT '', variation VARCHAR(255), code VARCHAR(64) NOT NULL,
            source VARCHAR(32) NOT NULL DEFAULT 'operator', created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY pb_product_variation_code_unique (product_id, variation_id, code))");
        $this->db->executeStatement("INSERT INTO product (id, company_id, product) VALUES (1, 10, 'Caneta'), (2, 10, 'Lápis'), (3, 20, 'Outra empresa')");
    }

    private function add(int $product, string $code, string $variation = ''): void
    {
        $this->db->executeStatement('INSERT INTO product_barcode (product_id, variation_id, code) VALUES (?, ?, ?)', [$product, $variation, $code]);
    }

    public function testOneProductPerCompanyWithSharedVariations(): void
    {
        self::assertTrue($this->rule->apply($this->db)['locked']);

        $this->add(1, '789', 'azul');
        $this->add(1, '789', 'preta');
        $this->add(3, '789');
        self::assertSame(['id' => 1, 'name' => 'Caneta'], $this->rule->conflict($this->db, 2, '000789'));
        self::assertNull($this->rule->conflict($this->db, 1, '789'));

        $this->expectException(UniqueConstraintViolationException::class);
        $this->add(2, '0789');
    }

    public function testDuplicatesKeepTheIndexOutUntilTheCleanup(): void
    {
        $this->add(1, '789', 'azul');
        $this->add(1, '789', 'preta');
        $this->add(2, '0789');

        $report = $this->rule->apply($this->db);
        self::assertFalse($report['locked']);
        self::assertSame([], $report['warnings']);
        self::assertSame('789', $report['duplicates'][0]['code']);
        self::assertSame([1, 2], array_column($report['duplicates'][0]['products'], 'id'));

        $this->db->executeStatement('DELETE FROM product_barcode WHERE product_id = 2');
        $report = $this->rule->apply($this->db);
        self::assertTrue($report['locked']);
        self::assertTrue($this->rule->apply($this->db)['locked']);
    }

    public function testCompanyChangeAndProductDeletionFollowTheProduct(): void
    {
        $this->rule->apply($this->db);
        $this->add(1, '555');
        $this->db->executeStatement('UPDATE product SET company_id = 20 WHERE id = 1');
        self::assertSame(20, (int) $this->db->fetchOne('SELECT company_id FROM product_barcode'));

        $this->db->executeStatement('DELETE FROM product WHERE id = 1');
        $this->add(3, '555');
        self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM product_barcode WHERE owner_code IS NOT NULL'));
    }

    public function testSyncFillsTheColumnsWithoutTriggers(): void
    {
        $this->rule->apply($this->db);
        foreach (['pb_rule_insert', 'pb_rule_update'] as $trigger) {
            $this->db->executeStatement("DROP TRIGGER $trigger");
        }
        $this->add(1, '42', 'a');
        $this->add(1, '42', 'b');
        $this->rule->sync($this->db, 1);
        self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM product_barcode WHERE owner_code = ? AND company_id = 10', ['42']));

        $this->add(2, '42');
        $this->expectException(UniqueConstraintViolationException::class);
        $this->rule->sync($this->db, 2);
    }
}
