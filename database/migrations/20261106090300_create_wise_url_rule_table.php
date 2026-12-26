<?php

use think\migration\Migrator;
use think\migration\db\Column;

/**
 * URL 规则表
 *
 * 配置层用 `|` 一条字符串表达「第 1 页 | 第 N 页」，
 * 入库时展开为两行（variant=list / archive），共享 pair_key。
 */
class CreateWiseUrlRuleTable extends Migrator
{
    public function up(): void
    {
        $table = $this->table('wise_url_rule', [
            'engine'    => 'InnoDB',
            'comment'   => 'URL 规则模板表',
            'collation' => 'utf8mb4_general_ci',
        ]);

        $table->addColumn(Column::integer('scheme_id')->setDefault(0)->setComment('所属方案'))
            ->addColumn(Column::string('type', 20)->setDefault('')->setComment('实体类型'))
            ->addColumn(Column::string('variant', 20)->setDefault('detail')->setComment('detail/list/archive'))
            ->addColumn(Column::string('pattern', 255)->setDefault('')->setComment('不含前缀的模板'))
            ->addColumn(Column::string('pair_key', 40)->setDefault('')->setComment('成对标识，仅用于UI成对操作'))
            ->addColumn(Column::integer('priority')->setDefault(0)->setComment('优先级，越大越优先'))
            ->addColumn(Column::string('owner', 50)->setDefault('')->setComment('贡献插件标识，用于分组'))
            ->addColumn(Column::tinyInteger('status')->setDefault(1)->setComment('1启用 0停用'))
            ->addColumn(Column::datetime('create_time')->setNullable()->setComment('创建时间'))
            ->addColumn(Column::datetime('update_time')->setNullable()->setComment('更新时间'))
            ->addIndex(['scheme_id', 'type', 'variant'], ['name' => 'idx_scheme_type'])
            ->addIndex(['status'], ['name' => 'idx_status'])
            ->create();
    }

    public function down(): void
    {
        if ($this->hasTable('wise_url_rule')) {
            $this->table('wise_url_rule')->drop()->save();
        }
    }
}
