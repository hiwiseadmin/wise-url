<?php

use think\migration\Migrator;
use think\migration\db\Column;

/**
 * URL 方案表
 *
 * 一个方案 = 一组规则 + 后缀 + 运行模式；前缀与激活指针在 wise_url_prefix。
 */
class CreateWiseUrlSchemeTable extends Migrator
{
    public function up(): void
    {
        $table = $this->table('wise_url_scheme', [
            'engine'    => 'InnoDB',
            'comment'   => 'URL 方案表',
            'collation' => 'utf8mb4_general_ci',
        ]);

        $table->addColumn(Column::string('app', 50)->setDefault('')->setComment('归属应用/插件，空=全局'))
            ->addColumn(Column::string('name', 100)->setDefault('')->setComment('方案名'))
            ->addColumn(Column::string('mode', 20)->setDefault('tracked')->setComment('stateless/tracked/indexed'))
            ->addColumn(Column::string('suffix', 20)->setDefault('.html')->setComment('URL 后缀，空=无'))
            ->addColumn(Column::string('source_preset', 100)->setDefault('')->setComment('来源 preset id，空=纯自定义'))
            ->addColumn(Column::string('preset_version', 20)->setDefault('')->setComment('复制时的 preset 版本'))
            ->addColumn(Column::integer('version')->setDefault(1)->setComment('方案版本号'))
            ->addColumn(Column::tinyInteger('status')->setDefault(0)->setComment('0草稿 1启用'))
            ->addColumn(Column::datetime('create_time')->setNullable()->setComment('创建时间'))
            ->addColumn(Column::datetime('update_time')->setNullable()->setComment('更新时间'))
            ->addIndex(['app'], ['name' => 'idx_app'])
            ->addIndex(['status'], ['name' => 'idx_status'])
            ->create();
    }

    public function down(): void
    {
        if ($this->hasTable('wise_url_scheme')) {
            $this->table('wise_url_scheme')->drop()->save();
        }
    }
}
