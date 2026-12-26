<?php

use think\migration\Migrator;
use think\migration\db\Column;

/**
 * URL 前缀绑定表（隔离键 + 激活指针）
 *
 * 切换方案 = UPDATE active_scheme_id，零业务数据写入。
 */
class CreateWiseUrlPrefixTable extends Migrator
{
    public function up(): void
    {
        $table = $this->table('wise_url_prefix', [
            'engine'    => 'InnoDB',
            'comment'   => 'URL 前缀绑定与激活指针',
            'collation' => 'utf8mb4_general_ci',
        ]);

        $table->addColumn(Column::integer('site_id')->setDefault(0)->setComment('站点ID，0=全站'))
            ->addColumn(Column::string('host', 100)->setDefault('')->setComment('空间域名，空=任意域名兜底'))
            ->addColumn(Column::string('app', 50)->setDefault('')->setComment('归属应用/插件，空=全局'))
            ->addColumn(Column::string('prefix', 100)->setDefault('/')->setComment('URL前缀，如 / 或 /cms/'))
            ->addColumn(Column::integer('active_scheme_id')->setDefault(0)->setComment('当前生效方案'))
            ->addColumn(Column::integer('prev_scheme_id')->setDefault(0)->setComment('上一方案ID，用于回滚'))
            ->addColumn(Column::tinyInteger('canonical')->setLimit(1)->setDefault(0)->setComment('是否规范域：1=是'))
            ->addColumn(Column::tinyInteger('status')->setLimit(1)->setDefault(1)->setComment('状态：1=启用，0=停用'))
            ->addColumn(Column::datetime('last_switched_at')->setNullable()->setComment('最近切换时间'))
            ->addColumn(Column::string('last_switched_by', 100)->setDefault('')->setComment('最近切换操作者'))
            ->addColumn(Column::datetime('updated_at')->setNullable()->setComment('更新时间'))
            ->addIndex(['host', 'site_id', 'prefix'], ['unique' => true, 'name' => 'uniq_space'])
            ->addIndex(['app'], ['name' => 'idx_app'])
            ->create();
    }

    public function down(): void
    {
        if ($this->hasTable('wise_url_prefix')) {
            $this->table('wise_url_prefix')->drop()->save();
        }
    }
}
