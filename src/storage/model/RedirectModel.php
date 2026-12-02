<?php

declare(strict_types=1);

namespace wise\url\storage\model;

use think\Model;

/**
 * 手工 301 模型
 *
 * @property int    $id
 * @property int    $site_id
 * @property string $host          空间域名，空=未区分空间（升级前数据）
 * @property string $prefix
 * @property string $from_pattern
 * @property string $to_pattern
 * @property int    $status_code
 * @property int    $priority
 * @property int    $hits
 * @property int    $status
 */
class RedirectModel extends Model
{
    protected $name = 'wise_url_redirect';

    protected $autoWriteTimestamp = true;
    protected $createTime         = 'create_time';
    protected $updateTime         = 'update_time';
}
