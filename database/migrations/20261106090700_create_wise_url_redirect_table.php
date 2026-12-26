<?php

use think\migration\Migrator;
use think\migration\db\Column;

/**
 * 手工 301 表
 *
 * 支持精确路径与模板对模板（用于老站迁移、跨前缀迁移）。
 * 优先级高于规则反解。
 */
class CreateWiseUrlRedirectTable extends Migrator
{
    public function up(): void
    {
        $table = $this->table('wise_url_redirect', [
            'engine'    => 'InnoDB',
            'comment'   => '手工 301 规则',
            'collation' => 'utf8mb4_general_ci',
        ]);

        $table->addColumn(Column::integer('site_id')->setDefault(0)->setComment('站点ID'))
            ->addColumn(Column::string('host', 100)->setDefault('')->setComment('空间域名，空=未区分空间（升级前数据，读取时兜底）'))
            ->addColumn(Column::string('prefix', 100)->setDefault('/')->setComment('URL前缀'))
            ->addColumn(Column::string('from_pattern', 255)->setDefault('')->setComment('源路径或模板'))
            ->addColumn(Column::string('to_pattern', 255)->setDefault('')->setComment('目标路径或模板'))
            ->addColumn(Column::smallInteger('status_code')->setDefault(301)->setComment('301/302/410'))
            ->addColumn(Column::integer('priority')->setDefault(100)->setComment('越大越优先'))
            ->addColumn(Column::integer('hits')->setDefault(0)->setComment('命中次数'))
            ->addColumn(Column::datetime('last_hit_at')->setNullable()->setComment('最后命中时间'))
            ->addColumn(Column::tinyInteger('status')->setDefault(1)->setComment('1启用 0停用'))
            ->addColumn(Column::datetime('create_time')->setNullable()->setComment('创建时间'))
            ->addColumn(Column::datetime('update_time')->setNullable()->setComment('更新时间'))
            ->addIndex(['site_id', 'host', 'prefix'], ['name' => 'idx_redirect_space'])
            ->addIndex(['status'], ['name' => 'idx_status'])
            ->create();
    }

    public function down(): void
    {
        if ($this->hasTable('wise_url_redirect')) {
            $this->table('wise_url_redirect')->drop()->save();
        }
    }
}
