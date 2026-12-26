<?php

declare(strict_types=1);

namespace wise\url\storage\model;

use think\Model;

/**
 * 规则模型
 *
 * @property int    $id
 * @property int    $scheme_id
 * @property string $type
 * @property string $variant
 * @property string $pattern
 * @property string $pair_key
 * @property int    $priority
 * @property string $owner
 * @property int    $status
 */
class RuleModel extends Model
{
    protected $name = 'wise_url_rule';

    protected $autoWriteTimestamp = true;
    protected $createTime         = 'create_time';
    protected $updateTime         = 'update_time';

    public const VARIANT_DETAIL  = 'detail';
    public const VARIANT_LIST    = 'list';
    public const VARIANT_ARCHIVE = 'archive';
}
