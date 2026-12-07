<?php

use think\facade\Db;
use think\facade\Log;
use think\migration\Migrator;

/**
 * URL 账本表增加空间维度（host）
 *
 * 背景：`wise_url_prefix` 的唯一键已是 `(host, site_id, prefix)`，同一站点同一前缀
 * 可以绑定多个域名；但账本表（history / current / alias / redirect）仍按
 * `(site_id, prefix, path)` 建唯一键，两个域名会共享同一份账本 ——
 * A 域的 301 / 别名会被 B 域命中（跨域名串用）。
 *
 * 变更：
 *   · 四张表增加 `host`（空串 = 升级前写入的「未区分空间」行，读取时作为兜底）
 *   · 唯一键扩为 `(site_id, host, prefix, url_path)`，同路径可在不同域名下并存
 *   · redirect 的普通索引扩为 `(site_id, host, prefix)`
 *
 * 全部语句幂等：列/索引存在则跳过；DDL 失败只记日志（删除旧唯一键失败除外，
 * 必须中断，否则新旧唯一键并存会让「同路径多域名」仍然写入失败）。
 *
 * 升级顺序：先执行本迁移，再发布带 host 维度的代码（代码侧带降级，
 * host 列不存在时自动退回旧查询，不会 500）。
 */
class AlterWiseUrlLedgerAddHost extends Migrator
{
    /** 逻辑表名 => [旧索引, 新索引, 是否唯一] */
    protected const TABLES = [
        'wise_url_history'  => ['uniq_history_path', 'uniq_history_space_path', true],
        'wise_url_current'  => ['uniq_current_path', 'uniq_current_space_path', true],
        'wise_url_alias'    => ['uniq_alias_path',   'uniq_alias_space_path',   true],
        'wise_url_redirect' => ['idx_redirect_site', 'idx_redirect_space',      false],
    ];

    public function up(): void
    {
        foreach (self::TABLES as $name => [$oldIndex, $newIndex, $unique]) {
            if (!$this->tableExists($name)) {
                continue;
            }

            $table = $this->physicalTable($name);

            if (!$this->columnExists($name, 'host')) {
                if (!$this->exec(
                    "ALTER TABLE `{$table}` ADD COLUMN `host` VARCHAR(100) NOT NULL DEFAULT '' "
                    . "COMMENT '空间域名，空=未区分空间（升级前数据，读取时兜底）' AFTER `site_id`"
                )) {
                    throw new \RuntimeException('无法为 ' . $name . ' 添加 host 列，迁移中止');
                }
            }

            if ($oldIndex !== '' && $this->indexExists($name, $oldIndex)) {
                if (!$this->exec("ALTER TABLE `{$table}` DROP INDEX `{$oldIndex}`")) {
                    throw new \RuntimeException(
                        '无法删除旧索引 ' . $oldIndex . '（' . $name . '），迁移中止（避免新旧唯一键并存）'
                    );
                }
            }

            if (!$this->indexExists($name, $newIndex)) {
                $columns = $unique
                    ? '(`site_id`, `host`, `prefix`, `url_path`)'
                    : '(`site_id`, `host`, `prefix`)';
                $keyword = $unique ? 'UNIQUE KEY' : 'KEY';

                if (!$this->exec("ALTER TABLE `{$table}` ADD {$keyword} `{$newIndex}` {$columns}") && $unique) {
                    throw new \RuntimeException('无法为 ' . $name . ' 创建唯一键 ' . $newIndex . '，迁移中止');
                }
            }
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name => [$oldIndex, $newIndex, $unique]) {
            if (!$this->tableExists($name)) {
                continue;
            }

            $table = $this->physicalTable($name);

            if ($this->indexExists($name, $newIndex)) {
                $this->exec("ALTER TABLE `{$table}` DROP INDEX `{$newIndex}`");
            }

            if ($oldIndex !== '' && !$this->indexExists($name, $oldIndex)) {
                $columns = $unique ? '(`site_id`, `prefix`, `url_path`)' : '(`site_id`, `prefix`)';
                $keyword = $unique ? 'UNIQUE KEY' : 'KEY';

                $this->exec("ALTER TABLE `{$table}` ADD {$keyword} `{$oldIndex}` {$columns}");
            }

            if ($this->columnExists($name, 'host')) {
                $this->exec("ALTER TABLE `{$table}` DROP COLUMN `host`");
            }
        }
    }

    protected function exec(string $sql): bool
    {
        try {
            Db::execute($sql);

            return true;
        } catch (\Throwable $e) {
            Log::warning('[wise-url] URL 账本迁移语句失败：' . $e->getMessage() . ' | SQL: ' . $sql);

            return false;
        }
    }

    protected function columnExists(string $name, string $column): bool
    {
        if (!$this->tableExists($name)) {
            return false;
        }

        try {
            return Db::query(
                'SHOW COLUMNS FROM `' . $this->physicalTable($name) . "` LIKE '{$column}'"
            ) !== [];
        } catch (\Throwable) {
            return false;
        }
    }

    protected function indexExists(string $name, string $index): bool
    {
        if (!$this->tableExists($name)) {
            return false;
        }

        try {
            return Db::query(
                'SHOW INDEX FROM `' . $this->physicalTable($name) . "` WHERE `Key_name` = '{$index}'"
            ) !== [];
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * 表是否存在
     *
     * 刻意不叫 hasTable：父类 Migrator::hasTable($tableName = null) 签名更宽，
     * 覆盖它会让「只传 1 个参数」的调用与父类语义冲突。
     */
    protected function tableExists(string $name): bool
    {
        try {
            return Db::query('SHOW TABLES LIKE \'' . $this->physicalTable($name) . '\'') !== [];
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
    protected function physicalTable(string $name): string
    {
        return (string) Db::name($name)->getTable();
    }
}
