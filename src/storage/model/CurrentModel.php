<?php

declare(strict_types=1);

namespace wise\url\storage\model;

use think\Model;

/**
 * 当前 URL 索引模型（派生，可重建）
 *
 * @property int    $id
 * @property int    $site_id
 * @property string $host          空间域名，空=未区分空间（升级前数据）
 * @property string $prefix
 * @property string $entity_type
 * @property int    $entity_id
 * @property string $url_path
 * @property int    $scheme_version
 */
class CurrentModel extends Model
{
    protected $name = 'wise_url_current';

    protected $autoWriteTimestamp = true;
    protected $createTime         = 'create_time';
    protected $updateTime         = 'update_time';
}
