<?php

namespace MsAlfaBank\Tests\Db;

use xPDOTransport;

/**
 * П13: резолвер таблицы при установке и обновлении с beta1 и beta3, повторный запуск, сбой.
 * Настройки и ключи при обновлении не перезаписываются: системные настройки пакета собираются
 * с UPDATE_OBJECT = false (modxbuilder) — это проверяется по manifest.php собранного архива.
 */
class ResolverTest extends DbTestCase
{
    /** Таблица 1.0.0-beta1: без refunded_amount и settled */
    private const BETA1_COLUMNS = '`id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,'
        . " `order_id` INT(10) UNSIGNED NOT NULL DEFAULT '0',"
        . " `md_order` VARCHAR(36) NOT NULL DEFAULT '',"
        . " `order_number` VARCHAR(36) NOT NULL DEFAULT '',"
        . " `amount` INT(10) UNSIGNED NOT NULL DEFAULT '0',"
        . " `form_url` VARCHAR(512) NOT NULL DEFAULT '',"
        . " `status` VARCHAR(20) NOT NULL DEFAULT 'registered',"
        . ' `created_at` DATETIME NULL, `updated_at` DATETIME NULL,'
        . ' PRIMARY KEY (`id`), KEY `order_id` (`order_id`),'
        . ' UNIQUE KEY `md_order` (`md_order`), UNIQUE KEY `order_number` (`order_number`)';

    private const ALL_COLUMNS = [
        'id',
        'order_id',
        'md_order',
        'order_number',
        'amount',
        'refunded_amount',
        'form_url',
        'status',
        'settled',
        'created_at',
        'updated_at',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->modx->exec('DROP TABLE ' . DbFixture::table('msalfabank_payments'));
    }

    public function testInstallCreatesTable(): void
    {
        $this->assertTrue($this->runResolver(xPDOTransport::ACTION_INSTALL));

        $this->assertSame(self::ALL_COLUMNS, $this->columns());
    }

    public function testUpgradeFromBeta1(): void
    {
        $this->createOldTable(self::BETA1_COLUMNS);

        $this->assertTrue($this->runResolver(xPDOTransport::ACTION_UPGRADE));

        $this->assertSame(self::ALL_COLUMNS, $this->columns());
        $this->assertSame([
            ['status' => 'paid', 'settled' => 'legacy', 'refunded_amount' => '0'],
            ['status' => 'refunded', 'settled' => 'legacy', 'refunded_amount' => '0'],
            ['status' => 'registered', 'settled' => '', 'refunded_amount' => '0'],
            ['status' => 'declined', 'settled' => '', 'refunded_amount' => '0'],
        ], $this->payments());
        $this->assertSame(['PRIMARY', 'md_order', 'order_id', 'order_number'], $this->indexes());
    }

    public function testUpgradeFromBeta3(): void
    {
        $beta3 = str_replace(
            " `form_url`",
            " `refunded_amount` INT(10) UNSIGNED NOT NULL DEFAULT '0', `form_url`",
            self::BETA1_COLUMNS
        );
        $this->createOldTable($beta3);
        $this->modx->exec('UPDATE ' . DbFixture::table('msalfabank_payments')
            . " SET refunded_amount = 100 WHERE status = 'refunded'");

        $this->assertTrue($this->runResolver(xPDOTransport::ACTION_UPGRADE));

        $this->assertSame(self::ALL_COLUMNS, $this->columns());
        $this->assertSame('100', $this->payments()[1]['refunded_amount']);
        $this->assertSame('legacy', $this->payments()[1]['settled']);
    }

    /** Повторный запуск ничего не меняет: оплаты после обновления не становятся legacy */
    public function testRepeatedUpgradeChangesNothing(): void
    {
        $this->createOldTable(self::BETA1_COLUMNS);
        $this->assertTrue($this->runResolver(xPDOTransport::ACTION_UPGRADE));
        $this->modx->exec('INSERT INTO ' . DbFixture::table('msalfabank_payments')
            . " (order_id, md_order, order_number, status) VALUES (1, 'new', 'BS-new', 'paid')");
        $before = $this->payments();

        $this->assertTrue($this->runResolver(xPDOTransport::ACTION_UPGRADE));

        $this->assertSame($before, $this->payments());
        $this->assertSame('', $before[4]['settled']);
        $this->assertSame(self::ALL_COLUMNS, $this->columns());
    }

    /** Поле не добавилось — установка прервана, причина в журнале */
    public function testFailedColumnStopsInstall(): void
    {
        $this->modx->exec('CREATE TABLE ' . DbFixture::table('beta1_source') . ' (' . self::BETA1_COLUMNS . ')');
        /* ALTER TABLE к представлению невозможен — так моделируется отказ базы */
        $this->modx->exec('CREATE VIEW ' . DbFixture::table('msalfabank_payments')
            . ' AS SELECT * FROM ' . DbFixture::table('beta1_source'));

        try {
            $this->assertFalse($this->runResolver(xPDOTransport::ACTION_UPGRADE));
            $this->assertStringContainsString('не добавлено поле refunded_amount', implode("\n", $this->modx->logs));
        } finally {
            $this->modx->exec('DROP VIEW ' . DbFixture::table('msalfabank_payments'));
            $this->modx->exec('DROP TABLE ' . DbFixture::table('beta1_source'));
        }
    }

    /**
     * Поле settled добавлено, а отметить прежние оплаты не удалось — поле убирается и установка
     * прерывается: повторная установка добавит поле и отметит оплаты заново.
     */
    public function testFailedLegacyMarkRollsBackField(): void
    {
        $this->createOldTable(self::BETA1_COLUMNS);
        $table = DbFixture::table('msalfabank_payments');
        $this->assertNotFalse($this->modx->exec("CREATE TRIGGER msab_test_fail BEFORE UPDATE ON {$table}"
            . " FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'отказ базы'"));

        $this->assertFalse($this->runResolver(xPDOTransport::ACTION_UPGRADE));
        $this->assertNotContains('settled', $this->columns());
        $this->assertStringContainsString('не отмечены прежние оплаты', implode("\n", $this->modx->logs));

        $this->modx->exec('DROP TRIGGER msab_test_fail');
        $this->assertTrue($this->runResolver(xPDOTransport::ACTION_UPGRADE));
        $this->assertSame('legacy', $this->payments()[0]['settled']);
    }

    public function testUninstallLeavesTable(): void
    {
        $this->createOldTable(self::BETA1_COLUMNS);

        $this->assertTrue($this->runResolver(xPDOTransport::ACTION_UNINSTALL));

        $this->assertNotContains('settled', $this->columns());
        $this->assertSame('4', (string)$this->value('SELECT COUNT(*) FROM ' . DbFixture::table('msalfabank_payments')));
    }

    /**
     * @param int $action xPDOTransport::ACTION_* — число, как в настоящей установке
     */
    private function runResolver(int $action): bool
    {
        $transport = (object)['xpdo' => $this->modx];
        $options = [xPDOTransport::PACKAGE_ACTION => $action];

        return (static function ($transport, array $options): bool {
            return include dirname(__DIR__, 2) . '/modxbuilder/msalfabank/build/resolvers/resolver.tables.php';
        })($transport, $options);
    }

    private function createOldTable(string $columns): void
    {
        $table = DbFixture::table('msalfabank_payments');
        $this->modx->exec("CREATE TABLE {$table} ({$columns}) ENGINE=InnoDB");
        foreach (['paid', 'refunded', 'registered', 'declined'] as $i => $status) {
            $this->modx->exec("INSERT INTO {$table} (order_id, md_order, order_number, amount, status)"
                . " VALUES (1, 'md-{$i}', 'BS-{$i}', 630000, '{$status}')");
        }
    }

    /**
     * @return string[]
     */
    private function columns(): array
    {
        return array_column($this->rows('SHOW COLUMNS FROM ' . DbFixture::table('msalfabank_payments')), 'Field');
    }

    /**
     * @return string[]
     */
    private function indexes(): array
    {
        $names = array_values(array_unique(array_column(
            $this->rows('SHOW INDEX FROM ' . DbFixture::table('msalfabank_payments')),
            'Key_name'
        )));
        sort($names);

        return $names;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function payments(): array
    {
        return $this->rows('SELECT status, settled, refunded_amount FROM '
            . DbFixture::table('msalfabank_payments') . ' ORDER BY id');
    }
}
