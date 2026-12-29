<?php

namespace App\Models;

use App\Models\Concerns\BelongsToLocation;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Contact extends Model
{
    use HasFactory, BelongsToLocation;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'location_id',
        'funnel_id',
        'first_name',
        'last_name',
        'email',
        'phone',
        'sms_opted_out_at',
    ];

    protected function casts(): array
    {
        return [
            'sms_opted_out_at' => 'datetime',
        ];
    }

    /**
     * True once the contact has texted STOP (or another opt-out keyword)
     * and not since texted START. Every outbound SMS path checks this:
     * MessageController (manual send), SendCampaignStep, SendSmsMessage.
     */
    public function hasOptedOutOfSms(): bool
    {
        return $this->sms_opted_out_at !== null;
    }

    /**
     * The Funnel this Contact was captured through, if any — null for
     * Facebook Lead Ads leads and manually-created contacts. Purely
     * informational (e.g. {{offer_code}} resolution), not a tenant
     * boundary: location_id is still what scopes a Contact.
     */
    public function funnel(): BelongsTo
    {
        return $this->belongsTo(Funnel::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }

    /**
     * This Contact's single most recent Message, for the conversations
     * index preview — lets the controller eager-load it directly
     * instead of pulling every message just to read the last one.
     */
    public function latestMessage(): HasOne
    {
        return $this->hasOne(Message::class)->latestOfMany();
    }
}
