<?php

namespace App\Models;

use App\Models\Concerns\HasCompany;
use Illuminate\Database\Eloquent\Model;

class CompanySmsSetting extends Model
{
    use HasCompany;

    protected $table = 'company_sms_settings';

    protected $fillable = ['company_id', 'enabled', 'provider', 'api_token', 'default_language', 'message_signature'];

    protected $hidden = ['api_token'];

    protected function casts(): array
    {
        return ['api_token' => 'encrypted', 'enabled' => 'boolean'];
    }

    public function configured(): bool
    {
        return filled($this->getRawOriginal('api_token'));
    }

    public function ready(): bool
    {
        return $this->enabled && $this->provider === 'kadolab' && $this->configured();
    }
}
