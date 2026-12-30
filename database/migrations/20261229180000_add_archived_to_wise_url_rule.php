<?php

use think\facade\Db;
use think\facade\Log;
use think\migration\Migrator;

/**
 * URL 规则表增加归档列（规则启停与版本归档分离）
 *
 * `status` 仅表达规则启用/停用（后台可恢复）；`replaceRules()` 覆盖方案时
 * 把旧行标记为 `archived=1`，读取与运行期只加载 `archived=0` 的行。
 *
 * 幂等：列/索引已存在则跳过；带前缀的表名经 Db::name()->getTable() 取。
 */
class AddArchivedToWiseUrlRule extends Migrator
{
    public function up(): void
    {
        if (!$this->hasTable('wise_url_rule')) {
            return;
        }

        $this->addColumn(
            'wise_url_rule',
            'archived',
            "ADD COLUMN `archived` TINYINT NOT NULL DEFAULT 0 COMMENT '归档标记：1=旧版本归档，不参与读取/运行' AFTER `status`"
        );

        $this->addIndex(
            'wise_url_rule',
            'idx_scheme_archived_priority',
            'ADD INDEX `idx_scheme_archived_priority` (`scheme_id`, `archived`, `priority`)'
        );
    }

    public function down(): void
    {
        if (!$this->hasTable('wise_url_rule')) {
            return;
        }

        $this->dropIndex('wise_url_rule', 'idx_scheme_archived_priority');
        $this->dropColumn('wise_url_rule', 'archived');
    }

    protected function addColumn(string $table, string $column, string $clause): void
    {
        if ($this->columnExists($table, $column)) {
            return;
        }

        try {
            Db::execute('ALTER TABLE `' . $this->fullTable($table) . '` ' . $clause);
        } catch (\Throwable $e) {
            Log::warning('[wise-url] ' . $table . '.' . $column . ' 迁移失败：' . $e->getMessage());
        }
    }

    protected function dropColumn(string $table, string $column): void
    {
        if (!$this->columnExists($table, $column)) {
            return;
        }

        try {
            Db::execute('ALTER TABLE `' . $this->fullTable($table) . '` DROP COLUMN `' . $column . '`');
        } catch (\Throwable $e) {
            Log::warning('[wise-url] ' . $table . '.' . $column . ' 回滚失败：' . $e->getMessage());
        }
    }

    protected function addIndex(string $table, string $index, string $clause): void
    {
        if ($this->indexExists($table, $index)) {
            return;
        }

        try {
            Db::execute('ALTER TABLE `' . $this->fullTable($table) . '` ' . $clause);
        } catch (\Throwable $e) {
            Log::warning('[wise-url] ' . $table . '.' . $index . ' 索引迁移失败：' . $e->getMessage());
        }
    }

    protected function dropIndex(string $table, string $index): void
    {
        if (!$this->indexExists($table, $index)) {
            return;
        }

        try {
            Db::execute('ALTER TABLE `' . $this->fullTable($table) . '` DROP INDEX `' . $index . '`');
        } catch (\Throwable $e) {
            Log::warning('[wise-url] ' . $table . '.' . $index . ' 索引回滚失败：' . $e->getMessage());
        }
    }

    protected function columnExists(string $table, string $column): bool
    {
        try {
            return Db::query(
                'SHOW COLUMNS FROM `' . $this->fullTable($table) . "` LIKE '" . $column . "'"
            ) !== [];
        } catch (\Throwable $e) {
            return false;
        }
    }

    protected function indexExists(string $table, string $index): bool
    {
        try {
            return Db::query(
                'SHOW INDEX FROM `' . $this->fullTable($table) . "` WHERE Key_name = '" . $index . "'"
            ) !== [];
        } catch (\Throwable $e) {
            return false;
        }
    }

    protected function fullTable(string $table): string
    {
        return (string) Db::name($table)->getTable();
    }
}
