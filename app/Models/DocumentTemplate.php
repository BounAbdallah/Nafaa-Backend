<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DocumentTemplate extends Model
{
    use \App\Models\Concerns\BelongsToTenant;
    protected $fillable = ['tenant_id','name','type','content','description','is_default'];
    protected $casts    = ['is_default' => 'boolean'];

    public function tenant(): BelongsTo { return $this->belongsTo(Tenant::class); }

    /** Le HTML de l'éditeur est nettoyé avant stockage (SEC-019). */
    public function setContentAttribute($value): void
    {
        $this->attributes['content'] = $value === null ? null : \App\Support\HtmlSanitizer::clean($value);
    }
}
