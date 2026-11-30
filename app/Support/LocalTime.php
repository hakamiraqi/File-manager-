<?php

namespace App\Support;

/**
 * The time zone people of this installation live in: used for schedules
 * (OCR quiet hours, reminders), reports grouped by day and dates written
 * into messages. Stored dates stay in UTC (config app.timezone).
 */
class LocalTime
{
    public static function zone(): string
    {
        return (string) (config('filenest.timezone') ?: 'UTC');
    }
}
