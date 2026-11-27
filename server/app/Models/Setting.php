<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\EncryptsSettings;
use Illuminate\Database\Eloquent\Model;

/**
 * Cài đặt hệ thống dạng khoá - giá trị (bảng `settings`), tự động mã hoá tĩnh các khoá nhạy cảm.
 *
 * @property string      $k
 * @property string|null $v
 */
class Setting extends Model
{
    use EncryptsSettings;

    protected $table = 'settings';

    protected $primaryKey = 'k';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    /**
     * @var array<int, string>
     */
    protected $fillable = ['k', 'v'];
}
