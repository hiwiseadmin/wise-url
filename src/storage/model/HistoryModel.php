<?php

declare(strict_types=1);

namespace wise\url\storage\model;

use think\Model;

/**
 * 历史 URL 模型（契约，只增不删）
 *
 * @property int         $id
 * @property int         $site_id
 * @property string      $host          空间域名，空=未区分空间（升级前数据）
 * @property string      $prefix
 * @property string      $entity_type
 * @property int         $entity_id
 * @property string      $url_path
 * @property int         $orphan
 * @property int         $scheme_version
 * @property int         $hit_count
 * @property string|null $last_hit_at
 */
class HistoryModel extends Model
{
    protected $name = 'wise_url_history';

    protected $autoWriteTimestamp = true;
    protected $createTime         = 'create_time';
    protected $updateTime         = false;
}
