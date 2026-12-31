<?php

namespace ControleOnline\Service;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * Owner rule (31/12/2026, app-community#2343): a barcode belongs to only one product of each company. Variations of
 * the same product may share it.
 *
 * The lock lives in the database: product_barcode.company_id (copied from the product) and owner_code (the normalized
 * code, filled on only one row per product and code, so sibling variations do not collide) with
 * UNIQUE(company_id, owner_code). Triggers keep both columns for every writer, including plain SQL; writers also call
 * sync() for databases where the triggers could not be created. The table itself belongs to
 * api-platform-integration (Version20261216160000).
 */
final class ProductBarcodeRule
{
    public const INDEX = 'pb_company_owner_code_unique';
    private const TABLE = 'product_barcode';

    public static function message(int $productId, string $name): string
    {
        return sprintf('Este código de barras já está no produto #%d %s.', $productId, $name);
    }

    /** Same normalization as PickingRules::normalizeBarcode of api-platform-integration. */
    public static function normalize(string $code): string
    {
        $code = strtoupper(trim(preg_replace('/\s+/', '', $code) ?? ''));

        return $code !== '' && ctype_digit($code) ? ltrim($code, '0') : $code;
    }

    /** SQL counterpart of normalize() for a stored code. */
    private static function sql(string $column): string
    {
        return "IF($column REGEXP '^[0-9]+$', TRIM(LEADING '0' FROM $column), UPPER(TRIM($column)))";
    }

    /**
     * Another product of the same company that already has this code, or null.
     *
     * @return array{id:int,name:string}|null
     */
    public function conflict(Connection $db, int $productId, string $code): ?array
    {
        $code = self::normalize($code);
        if ($code === '') {
            return null;
        }
        $row = $db->fetchAssociative(
            'SELECT p.id, p.product AS name FROM product own
               JOIN product p ON p.company_id = own.company_id AND p.id <> own.id
               JOIN product_barcode b ON b.product_id = p.id
              WHERE own.id = ? AND ' . self::sql('b.code') . ' = ?
              ORDER BY p.id LIMIT 1',
            [$productId, $code]
        );

        return $row ? ['id' => (int) $row['id'], 'name' => (string) $row['name']] : null;
    }

    /**
     * Codes on more than one product of the same company.
     *
     * @return list<array{company_id:int,code:string,products:list<array{id:int,name:string,active:bool}>}>
     */
    public function duplicates(Connection $db): array
    {
        $code = self::sql('b.code');
        $rows = $db->fetchAllAssociative(
            "SELECT DISTINCT p.company_id, d.code, p.id, p.product AS name, p.active
               FROM product_barcode b
               JOIN product p ON p.id = b.product_id
               JOIN (SELECT p.company_id, $code AS code
                       FROM product_barcode b JOIN product p ON p.id = b.product_id
                      GROUP BY p.company_id, $code
                     HAVING COUNT(DISTINCT p.id) > 1) d
                 ON d.company_id = p.company_id AND d.code = $code
              ORDER BY p.company_id, d.code, p.id"
        );
        $groups = [];
        foreach ($rows as $row) {
            $key = $row['company_id'] . '|' . $row['code'];
            $groups[$key] ??= ['company_id' => (int) $row['company_id'], 'code' => (string) $row['code'], 'products' => []];
            $groups[$key]['products'][] = ['id' => (int) $row['id'], 'name' => (string) $row['name'], 'active' => (bool) $row['active']];
        }

        return array_values($groups);
    }

    /** Fills company_id and owner_code of the rows of one product (or of all of them). Idempotent. */
    public function sync(Connection $db, ?int $productId = null): void
    {
        if (!$this->hasColumn($db, 'owner_code')) {
            return;
        }
        $only = $productId === null ? '' : ' AND b.product_id = ' . $productId;

        // Rows of a deleted product must not hold the code.
        $db->executeStatement(
            "UPDATE product_barcode b LEFT JOIN product p ON p.id = b.product_id
                SET b.company_id = NULL, b.owner_code = NULL WHERE p.id IS NULL$only"
        );
        $db->executeStatement(
            "UPDATE product_barcode b JOIN product p ON p.id = b.product_id
                SET b.company_id = p.company_id WHERE NOT (b.company_id <=> p.company_id)$only"
        );
        $code = self::sql('b.code');
        $db->executeStatement(
            "UPDATE product_barcode t
               JOIN (SELECT MIN(b.id) AS id FROM product_barcode b
                      WHERE 1 = 1$only
                      GROUP BY b.product_id, $code
                     HAVING COUNT(b.owner_code) = 0) m ON m.id = t.id
                SET t.owner_code = " . self::sql('t.code')
        );
    }

    /**
     * Columns, backfill, triggers and the unique index. Never fails because of existing duplicates: the index is
     * left out and they are reported, to be run again after the cleanup.
     *
     * @return array{locked:bool,duplicates:list<array>,warnings:list<string>}
     */
    public function apply(Connection $db): array
    {
        $report = ['locked' => false, 'duplicates' => [], 'warnings' => []];
        if (!$this->exists($db, 'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?', [self::TABLE])) {
            $report['warnings'][] = 'Tabela product_barcode não existe; nada foi feito.';
            return $report;
        }
        if (!$this->hasColumn($db, 'company_id')) {
            $db->executeStatement('ALTER TABLE product_barcode ADD company_id INT DEFAULT NULL');
        }
        if (!$this->hasColumn($db, 'owner_code')) {
            $db->executeStatement('ALTER TABLE product_barcode ADD owner_code VARCHAR(64) DEFAULT NULL');
        }
        $this->sync($db);
        $report['warnings'] = $this->createTriggers($db);
        $report['duplicates'] = $this->duplicates($db);
        $report['locked'] = $this->exists(
            $db,
            'SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?',
            [self::TABLE, self::INDEX]
        );
        if (!$report['locked'] && $report['duplicates'] === []) {
            $db->executeStatement('CREATE UNIQUE INDEX ' . self::INDEX . ' ON product_barcode (company_id, owner_code)');
            $report['locked'] = true;
        }

        return $report;
    }

    /** @return list<string> warnings */
    private function createTriggers(Connection $db): array
    {
        $new = self::sql('NEW.code');
        $company = 'NEW.company_id = (SELECT p.company_id FROM product p WHERE p.id = NEW.product_id)';
        $owner = "IF(EXISTS(SELECT 1 FROM product_barcode x WHERE x.product_id = NEW.product_id AND x.owner_code = $new), NULL, $new)";
        $triggers = [
            'pb_rule_insert' => "BEFORE INSERT ON product_barcode FOR EACH ROW SET $company, NEW.owner_code = $owner",
            'pb_rule_update' => "BEFORE UPDATE ON product_barcode FOR EACH ROW SET $company,
                NEW.owner_code = IF(NEW.product_id <> OLD.product_id OR NEW.code <> OLD.code, $owner, NEW.owner_code)",
            'pb_rule_product_update' => 'AFTER UPDATE ON product FOR EACH ROW UPDATE product_barcode SET company_id = NEW.company_id
                WHERE product_id = NEW.id AND NOT (OLD.company_id <=> NEW.company_id)',
            'pb_rule_product_delete' => 'AFTER DELETE ON product FOR EACH ROW UPDATE product_barcode
                SET company_id = NULL, owner_code = NULL WHERE product_id = OLD.id',
        ];
        $existing = $db->fetchFirstColumn(
            'SELECT trigger_name FROM information_schema.triggers WHERE trigger_schema = DATABASE() AND trigger_name IN (?)',
            [array_keys($triggers)],
            [ArrayParameterType::STRING]
        );
        $warnings = [];
        foreach (array_diff_key($triggers, array_flip($existing)) as $name => $body) {
            try {
                $db->executeStatement("CREATE TRIGGER $name $body");
            } catch (\Doctrine\DBAL\Exception $error) {
                $warnings[] = sprintf('Trigger %s não criado: %s', $name, $error->getMessage());
            }
        }

        return $warnings;
    }

    private function hasColumn(Connection $db, string $column): bool
    {
        return $this->exists(
            $db,
            'SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?',
            [self::TABLE, $column]
        );
    }

    private function exists(Connection $db, string $sql, array $params): bool
    {
        return (int) $db->fetchOne($sql, $params) > 0;
    }
}
