<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class ProductImageAlternative extends Model
{
    protected $keyType = 'string';

    public $incrementing = false;

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($model) {
            if (empty($model->id)) {
                $model->id = (string)Str::uuid();
            }
        });
    }

    protected $fillable = ['id', 'product_id', 'main_image_id', 'image', 'version_number', 'thumbnail_image', 'sort_order', 'created_by', 'updated_by', 'created_at', 'updated_at'];

    public function product()
    {
        /*return $this->belongsTo(Catalog::class, 'product_id')->where(function ($q) {
            $q->whereIn('product_status', ['active','temporaryDisabled']);
        });*/

        return $this->belongsTo(Catalog::class,'product_id');
    }

    public function mainImage()
    {
        return $this->belongsTo(ProductImages::class, 'main_image_id', 'id');
    }
	
    public function imageObj()
    {
        return $this->belongsTo(SysFile::class, 'image');
    }

    /**
     * Number shown on the product screen: the order set by dragging, else the version_number.
     * Synced alternates have no sort_order (null or 0), only a version_number.
     */
    public function getDisplayOrderAttribute()
    {
        return $this->sort_order ?: $this->version_number;
    }

    /** Sort by the same number display_order shows. */
    public function scopeInDisplayOrder($query)
    {
        return $query->orderByRaw('COALESCE(NULLIF(sort_order, 0), version_number)')
            ->orderBy('version_number')
            ->orderBy('id');
    }
}
