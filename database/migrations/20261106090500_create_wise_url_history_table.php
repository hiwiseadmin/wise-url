<?php

use think\migration\Migrator;
use think\migration\db\Column;

/**
 * 历史 URL 表（契约）
 *
 * 只增不删：实体改名 / 换栏目 / 删除时写入，方案切换时不写入。
 * orphan=1 为「墓碑」，命中返回 410，不可随清理删除。
 */
class CreateWiseUrlHistoryTable extends Migrator
{
    public function up(): void
    {
        $table = $this->table('wise_url_history', [
            'engine'    => 'InnoDB',
            'comment'   => '历史 URL（301 契约）',
            'collation' => 'utf8mb4_general_ci',
        ]);

        $table->addColumn(Column::integer('site_id')->setDefault(0)->setComment('站点ID'))
            ->addColumn(Column::string('host', 100)->setDefault('')->setComment('空间域名，空=未区分空间（升级前数据，读取时兜底）'))
            ->addColumn(Column::string('prefix', 100)->setDefault('/')->setComment('URL前缀'))
            ->addColumn(Column::string('entity_type', 20)->setDefault('')->setComment('实体类型'))
            ->addColumn(Column::integer('entity_id')->setDefault(0)->setComment('实体ID'))
            ->addColumn(Column::string('url_path', 255)->setDefault('')->setComment('曾对外发布过的路径'))
            ->addColumn(Column::tinyInteger('orphan')->setDefault(0)->setComment('1=实体已删除（410）'))
            ->addColumn(Column::integer('scheme_version')->setDefault(1)->setComment('产生该 URL 的方案版本'))
            ->addColumn(Column::integer('hit_count')->setDefault(0)->setComment('命中次数'))
            ->addColumn(Column::datetime('last_hit_at')->setNullable()->setComment('最后命中时间'))
            ->addColumn(Column::datetime('create_time')->setNullable()->setComment('创建时间'))
            ->addIndex(['site_id', 'host', 'prefix', 'url_path'], ['unique' => true, 'name' => 'uniq_history_space_path'])
            ->addIndex(['entity_type', 'entity_id'], ['name' => 'idx_history_entity'])
            ->addIndex(['hit_count'], ['name' => 'idx_history_hits'])
            ->create();
    }

    public function down(): void
    {
        if ($this->hasTable('wise_url_history')) {
            $this->table('wise_url_history')->drop()->save();
        }
    }
}
