<?php

use think\facade\Db;
use think\facade\Log;
use think\migration\Migrator;

/**
 * wise_url_prefix 增加空间维度（host / canonical / status）
 *
 * 空间 = `(host, prefix, site_id)` 的唯一组合：
 *   · host=''     表示任意域名兜底（旧数据全部落在这里）
 *   · canonical=1 表示该 host 为规范域（仅允许具体域名设置）
 *   · status=1    表示启用
 *
 * 唯一键由 `(site_id, prefix)` 改为 `(host, site_id, prefix)`：
 * 新键比旧键更宽松，不会因历史数据产生冲突；旧键必须删除，
 * 否则同一站点无法为不同域名建立同前缀空间。
 *
 * 全部语句幂等：列/索引存在则跳过；DDL 失败只记日志，不阻断升级
 * （升级顺序要求：先执行本迁移，再启用 `wise-url.space.enable`）。
 */
class AlterWiseUrlPrefixAddSpaceFields extends Migrator
{
    protected const TABLE = 'wise_url_prefix';

    protected const OLD_INDEX = 'uniq_site_prefix';

    protected const NEW_INDEX = 'uniq_space';

    public function up(): void
    {
        if (!$this->hasTable(self::TABLE)) {
            return;
        }

        $table = $this->physicalTable();

        if (!$this->columnExists('host')) {
            $this->exec(
                "ALTER TABLE `{$table}` ADD COLUMN `host` VARCHAR(100) NOT NULL DEFAULT '' "
                . "COMMENT '空间域名，空=任意域名兜底' AFTER `site_id`"
            );
        }

        if (!$this->columnExists('canonical')) {
            $this->exec(
                "ALTER TABLE `{$table}` ADD COLUMN `canonical` TINYINT(1) NOT NULL DEFAULT 0 "
                . "COMMENT '是否规范域：1=是' AFTER `prev_scheme_id`"
            );
        }

        if (!$this->columnExists('status')) {
            $this->exec(
                "ALTER TABLE `{$table}` ADD COLUMN `status` TINYINT(1) NOT NULL DEFAULT 1 "
                . "COMMENT '状态：1=启用，0=停用' AFTER `canonical`"
            );
        }

        $this->exec("UPDATE `{$table}` SET `host` = '' WHERE `host` IS NULL");
        $this->exec("UPDATE `{$table}` SET `canonical` = 0 WHERE `canonical` IS NULL");
        $this->exec("UPDATE `{$table}` SET `status` = 1 WHERE `status` IS NULL");

        if ($this->indexExists(self::OLD_INDEX)) {
            if (!$this->exec("ALTER TABLE `{$table}` DROP INDEX `" . self::OLD_INDEX . "`")) {
                throw new \RuntimeException(
                    '无法删除旧唯一索引 ' . self::OLD_INDEX . '，迁移中止（避免新旧唯一键并存）'
                );
            }
        }

        if (!$this->indexExists(self::NEW_INDEX)) {
            $this->exec(
                "ALTER TABLE `{$table}` ADD UNIQUE KEY `" . self::NEW_INDEX
                . "` (`host`, `site_id`, `prefix`)"
            );
        }
    }

    public function down(): void
    {
        if (!$this->hasTable(self::TABLE)) {
            return;
        }

        $table = $this->physicalTable();

        if ($this->indexExists(self::NEW_INDEX)) {
            $this->exec("ALTER TABLE `{$table}` DROP INDEX `" . self::NEW_INDEX . "`");
        }

        if (!$this->indexExists(self::OLD_INDEX)) {
            $this->exec(
                "ALTER TABLE `{$table}` ADD UNIQUE KEY `" . self::OLD_INDEX . "` (`site_id`, `prefix`)"
            );
        }

        foreach (['status', 'canonical', 'host'] as $column) {
            if ($this->columnExists($column)) {
                $this->exec("ALTER TABLE `{$table}` DROP COLUMN `{$column}`");
            }
        }
    }

    protected function exec(string $sql): bool
    {
        try {
            Db::execute($sql);

            return true;
        } catch (\Throwable $e) {
            Log::warning('[wise-url] wise_url_prefix 迁移语句失败：' . $e->getMessage() . ' | SQL: ' . $sql);

            return false;
        }
    }

    protected function columnExists(string $column): bool
    {
        try {
            return Db::query('SHOW COLUMNS FROM `' . $this->physicalTable() . "` LIKE '{$column}'") !== [];
        } catch (\Throwable) {
            return false;
        }
    }

    protected function indexExists(string $index): bool
    {
        try {
            return Db::query(
                'SHOW INDEX FROM `' . $this->physicalTable() . "` WHERE `Key_name` = '{$index}'"
            ) !== [];
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * 物理表名（含宿主表前缀）
     *
     * SHOW / ALTER 语句不经过查询构造器，必须显式补前缀，
     * 否则在 `DB_PREFIX` 非空的宿主里列与索引检测恒为 false。
     */
    protected function physicalTable(): string
    {
        return (string) Db::name(self::TABLE)->getTable();
    }
}
