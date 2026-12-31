<?php

declare(strict_types=1);

namespace wise\url\storage\model;

use think\Model;

/**
 * 方案模型
 *
 * @property int    $id
 * @property string $app
 * @property string $name
 * @property string $mode
 * @property string $suffix
 * @property string $source_preset
 * @property string $preset_version
 * @property int    $version
 * @property int    $status
 */
class SchemeModel extends Model
{
    protected $name = 'wise_url_scheme';

    protected $autoWriteTimestamp = true;
    protected $createTime         = 'create_time';
    protected $updateTime         = 'update_time';
}
