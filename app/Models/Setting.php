<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Single institute config row (spec §2.12). Use Setting::current().
 */
class Setting extends Model
{
    protected $fillable = [
        'name', 'bank', 'account', 'iban', 'next_challan_serial', 'twofa_required',
        'lead_whatsapp_message', 'lead_whatsapp_number',
        'lead_news_message', 'lead_news_at',
    ];

    /**
     * What the WhatsApp button on the Leads screen says when nobody has
     * written their own message. {name}, {course}, {institute} and {officer}
     * (whoever presses the button) are filled in for each lead.
     */
    public const DEFAULT_LEAD_WHATSAPP = "Assalam o Alaikum {name}!\n\n"
        .'This is {officer} from {institute}. Thank you for your interest in {course}. '
        .'We would love to tell you more about it. When is a good time to talk?';

    /** What the button says on the Follow up now list when there is no news to tell. */
    public const DEFAULT_LEAD_FOLLOW_UP = "Assalam o Alaikum {name}!\n\n"
        .'This is {officer} from {institute}. I am following up on your interest in {course}. '
        .'Do you have any questions, or would you like to reserve your seat?';

    /** The message the WhatsApp button types out, before a lead's details go in. */
    public function leadWhatsappMessage(): string
    {
        return trim((string) $this->lead_whatsapp_message) ?: self::DEFAULT_LEAD_WHATSAPP;
    }

    /**
     * The institute's WhatsApp number as staff dial it (0326 8880109), or null
     * when none is set. Only shown, as a check: the WhatsApp button sends from
     * whichever account is logged in on the officer's device.
     */
    public function leadWhatsappNumberLocal(): ?string
    {
        $n = trim((string) $this->lead_whatsapp_number);

        return $n === '' ? null : (str_starts_with($n, '+92 ') ? '0'.substr($n, 4) : $n);
    }

    protected $casts = [
        'next_challan_serial' => 'integer',
        'twofa_required' => 'boolean',
        'lead_news_at' => 'datetime',
    ];

    /**
     * The institute's settings row.
     *
     * Ordered explicitly. This is meant to be a singleton but nothing in the
     * schema enforces it, and an unordered `first()` lets the database return
     * whichever row it likes. If a second row ever appears, the institute name,
     * bank account and IBAN printed on fee challans would be chosen at the
     * engine's discretion, and could change between two requests.
     */
    public static function current(): self
    {
        return static::query()->orderBy('id')->firstOrFail();
    }
}
