<?php

declare(strict_types=1);

namespace wise\url\storage\model;

use think\Model;

/**
 * 规则模型
 *
 * @property int         $id
 * @property int         $scheme_id
 * @property string      $type
 * @property string      $variant
 * @property string      $pattern
 * @property string      $name
 * @property string      $kind
 * @property string|null $regex
 * @property string|null $constraints
 * @property string|null $target
 * @property int         $status_code
 * @property int         $keep_query
 * @property int         $generate
 * @property int         $stop
 * @property string      $pair_key
 * @property int         $priority
 * @property string      $owner
 * @property int         $status
 * @property int         $archived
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
