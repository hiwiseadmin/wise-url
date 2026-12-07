<?php

declare(strict_types=1);

namespace wise\url\storage\model;

use think\Model;

/**
 * 手工别名模型
 *
 * @property int    $id
 * @property int    $site_id
 * @property string $host          空间域名，空=未区分空间（升级前数据）
 * @property string $prefix
 * @property string $entity_type
 * @property int    $entity_id
 * @property string $url_path
 */
class AliasModel extends Model
{
    protected $name = 'wise_url_alias';

    protected $autoWriteTimestamp = true;
    protected $createTime         = 'create_time';
    protected $updateTime         = 'update_time';
}
