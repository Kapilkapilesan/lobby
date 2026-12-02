<?php

namespace App\Models;

class SmsSettings extends BranchModel
{
    protected $table = 'sms_settings';

    protected $fillable = [
        'sms_enabled',
        'sms_user_id',
        'sms_api_key',
        'sms_sender_id',
        'sms_on_booking',
        'sms_on_checkin',
        'sms_on_checkout',
        'sms_on_call',
        'sms_on_housekeeping',
        'sms_on_maintenance',
        'sms_on_room_chat',
        'sms_msg_booking',
        'sms_msg_checkin',
        'sms_msg_checkout',
        'sms_msg_call',
        'sms_chat_order_numbers',
    ];

    protected $casts = [
        'sms_enabled'          => 'boolean',
        'sms_on_booking'       => 'boolean',
        'sms_on_checkin'       => 'boolean',
        'sms_on_checkout'      => 'boolean',
        'sms_on_call'          => 'boolean',
        'sms_on_housekeeping'  => 'boolean',
        'sms_on_maintenance'   => 'boolean',
        'sms_on_room_chat'     => 'boolean',
    ];
}
