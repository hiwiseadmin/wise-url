<?php

use think\migration\Migrator;
use think\migration\db\Column;

/**
 * 手工别名表
 *
 * 单页、短链、以及需要手工覆盖规则产物的场景。
 * 不可由规则重算，必须持久化。
 */
class CreateWiseUrlAliasTable extends Migrator
{
    public function up(): void
    {
        $table = $this->table('wise_url_alias', [
            'engine'    => 'InnoDB',
            'comment'   => '手工 URL 别名',
            'collation' => 'utf8mb4_general_ci',
        ]);

        $table->addColumn(Column::integer('site_id')->setDefault(0)->setComment('站点ID'))
            ->addColumn(Column::string('prefix', 100)->setDefault('/')->setComment('URL前缀'))
            ->addColumn(Column::string('entity_type', 20)->setDefault('')->setComment('实体类型'))
            ->addColumn(Column::integer('entity_id')->setDefault(0)->setComment('实体ID'))
            ->addColumn(Column::string('url_path', 255)->setDefault('')->setComment('手工指定路径'))
            ->addColumn(Column::datetime('create_time')->setNullable()->setComment('创建时间'))
            ->addColumn(Column::datetime('update_time')->setNullable()->setComment('更新时间'))
            ->addIndex(['site_id', 'prefix', 'url_path'], ['unique' => true, 'name' => 'uniq_alias_path'])
            ->addIndex(['entity_type', 'entity_id'], ['name' => 'idx_alias_entity'])
            ->create();
    }

    public function down(): void
    {
        if ($this->hasTable('wise_url_alias')) {
            $this->table('wise_url_alias')->drop()->save();
        }
    }
}
