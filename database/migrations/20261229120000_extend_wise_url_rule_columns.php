<?php

use think\facade\Db;
use think\facade\Log;
use think\migration\Migrator;

/**
 * URL 规则表扩展（规则引擎 2.0 · Phase 0）
 *
 * 在既有 `wise_url_rule` 上增量加列，旧规则默认值保持不变：
 *   - kind=entity / generate=1 / stop=0 / priority=0 时行为与 1.0 完全一致；
 *   - 新增 name/regex/constraints/target/status_code/keep_query 供高级规则使用。
 *
 * 幂等：列/索引已存在则跳过；带前缀的表名经 Db::name()->getTable() 取。
 */
class ExtendWiseUrlRuleColumns extends Migrator
{
    private const COLUMNS = [
        'name'        => "ADD COLUMN `name` VARCHAR(100) NOT NULL DEFAULT '' COMMENT '规则展示名' AFTER `pattern`",
        'kind'        => "ADD COLUMN `kind` VARCHAR(20) NOT NULL DEFAULT 'entity' COMMENT 'entity/handler/redirect' AFTER `name`",
        'regex'       => "ADD COLUMN `regex` VARCHAR(255) NULL DEFAULT NULL COMMENT '整路径正则（可选）' AFTER `kind`",
        'constraints' => "ADD COLUMN `constraints` TEXT NULL COMMENT '逐 token 正则约束 JSON' AFTER `regex`",
        'target'      => "ADD COLUMN `target` VARCHAR(255) NULL DEFAULT NULL COMMENT 'redirect 目标模板' AFTER `constraints`",
        'status_code' => "ADD COLUMN `status_code` SMALLINT NOT NULL DEFAULT 301 COMMENT 'redirect 状态码' AFTER `target`",
        'keep_query'  => "ADD COLUMN `keep_query` TINYINT NOT NULL DEFAULT 0 COMMENT 'redirect 是否携带原查询串' AFTER `status_code`",
        'generate'    => "ADD COLUMN `generate` TINYINT NOT NULL DEFAULT 1 COMMENT '是否参与链接生成' AFTER `keep_query`",
        'stop'        => "ADD COLUMN `stop` TINYINT NOT NULL DEFAULT 0 COMMENT '实体未命中时是否终止' AFTER `generate`",
    ];

    public function up(): void
    {
        if (!$this->hasTable('wise_url_rule')) {
            return;
        }

        foreach (self::COLUMNS as $column => $clause) {
            $this->addColumn('wise_url_rule', $column, $clause);
        }

        $this->addIndex(
            'wise_url_rule',
            'idx_scheme_status_priority',
            'ADD INDEX `idx_scheme_status_priority` (`scheme_id`, `status`, `priority`)'
        );
    }

    public function down(): void
    {
        if (!$this->hasTable('wise_url_rule')) {
            return;
        }

        $this->dropIndex('wise_url_rule', 'idx_scheme_status_priority');

        foreach (array_reverse(array_keys(self::COLUMNS)) as $column) {
            $this->dropColumn('wise_url_rule', $column);
        }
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
