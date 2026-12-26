<?php

declare(strict_types=1);

namespace wise\url\storage\model;

use think\Model;

/**
 * 前缀绑定模型（隔离键 + 激活指针）
 *
 * @property int    $id
 * @property int    $site_id
 * @property string $host          空间维度：具体域名或空串（主域名空间标识）
 * @property string $app
 * @property string $prefix
 * @property int    $active_scheme_id
 * @property int    $prev_scheme_id
 * @property int    $canonical     1 = 该 host 为规范域
 * @property int    $status        1 = 启用
 * @property string $last_switched_at
 * @property string $last_switched_by
 * @property string $updated_at
 */
class PrefixModel extends Model
{
    protected $name = 'wise_url_prefix';

    protected $autoWriteTimestamp = false;
}
