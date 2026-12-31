<?php

use think\migration\Migrator;
use think\migration\db\Column;

/**
 * 当前 URL 索引表（仅 indexed 模式）
 *
 * 派生态：可 TRUNCATE 后重建，不承载任何历史契约。
 * 与 history 分表的目的是让「重建」在结构上不可能误删历史。
 */
class CreateWiseUrlCurrentTable extends Migrator
{
    public function up(): void
    {
        $table = $this->table('wise_url_current', [
            'engine'    => 'InnoDB',
            'comment'   => '当前 URL 索引（派生，可重建）',
            'collation' => 'utf8mb4_general_ci',
        ]);

        $table->addColumn(Column::integer('site_id')->setDefault(0)->setComment('站点ID'))
            ->addColumn(Column::string('host', 100)->setDefault('')->setComment('空间域名，空=未区分空间（升级前数据，读取时兜底）'))
            ->addColumn(Column::string('prefix', 100)->setDefault('/')->setComment('URL前缀'))
            ->addColumn(Column::string('entity_type', 20)->setDefault('')->setComment('实体类型'))
            ->addColumn(Column::integer('entity_id')->setDefault(0)->setComment('实体ID'))
            ->addColumn(Column::string('url_path', 255)->setDefault('')->setComment('剥离前缀后的路径'))
            ->addColumn(Column::integer('scheme_version')->setDefault(1)->setComment('方案版本'))
            ->addColumn(Column::datetime('create_time')->setNullable()->setComment('创建时间'))
            ->addColumn(Column::datetime('update_time')->setNullable()->setComment('更新时间'))
            ->addIndex(['site_id', 'host', 'prefix', 'url_path'], ['unique' => true, 'name' => 'uniq_current_space_path'])
            ->addIndex(['entity_type', 'entity_id'], ['name' => 'idx_current_entity'])
            ->create();
    }

    public function down(): void
    {
        if ($this->hasTable('wise_url_current')) {
            $this->table('wise_url_current')->drop()->save();
        }
    }
}
