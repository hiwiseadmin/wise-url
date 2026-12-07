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
            ->addColumn(Column::string('app', 50)->setDefault('')->setComment('归属应用/插件，空=全局'))
            ->addColumn(Column::string('prefix', 100)->setDefault('/')->setComment('URL前缀，如 / 或 /cms/'))
            ->addColumn(Column::integer('active_scheme_id')->setDefault(0)->setComment('当前生效方案'))
            ->addColumn(Column::integer('prev_scheme_id')->setDefault(0)->setComment('上一方案ID，用于回滚'))
            ->addColumn(Column::datetime('last_switched_at')->setNullable()->setComment('最近切换时间'))
            ->addColumn(Column::string('last_switched_by', 100)->setDefault('')->setComment('最近切换操作者'))
            ->addColumn(Column::datetime('updated_at')->setNullable()->setComment('更新时间'))
            ->addIndex(['site_id', 'prefix'], ['unique' => true, 'name' => 'uniq_site_prefix'])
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
