<?php

namespace App\Services;

use App\Jobs\SendRsvpReceipt;
use App\Models\Event;
use App\Models\Guest;
use App\Models\Rsvp;
use Illuminate\Support\Facades\Bus;

class RsvpReceipt
{
    public static function offersWhatsapp(Event $event): bool
    {
        return $event->slug === 'james-and-poh-yee'
            && filled(config('services.rsvp_whatsapp.account_sid'))
            && filled(config('services.rsvp_whatsapp.api_key'))
            && filled(config('services.rsvp_whatsapp.api_secret'))
            && filled(config('services.rsvp_whatsapp.messaging_service_sid'))
            && filled(config('services.rsvp_whatsapp.attending_content_sid'))
            && filled(config('services.rsvp_whatsapp.declined_content_sid'));
    }

    public static function enqueue(Event $event, Rsvp $reply, ?string $email, ?string $phone, array $data, ?string $commentToken = null): void
    {
        if ($event->slug !== 'james-and-poh-yee') {
            return;
        }

        $email = trim($email ?? '');
        $mobile = Guest::normalizedRsvpMobile($phone);
        $language = $data['receipt_language'] ?? 'en';
        $attendance = [
            'attending' => $reply->attendance_status === Rsvp::STATUS_ATTENDING,
            'date' => $event->event_date?->toDateString(),
            'location' => implode(', ', array_unique(array_filter([
                trim($event->venue_name ?? ''), trim($event->venue_address ?? ''),
            ]))),
        ];

        if (!empty($data['whatsapp_receipt']) && $mobile && self::offersWhatsapp($event)) {
            $job = new SendRsvpReceipt($reply->id, 'whatsapp', '+'.$mobile, $language, $commentToken, $attendance);
        } elseif (filled(config('services.rsvp_resend.api_key'))
            && filled(config('services.rsvp_resend.from_address'))
            && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $job = new SendRsvpReceipt($reply->id, 'email', $email, $language, $commentToken, $attendance);
        } else {
            return;
        }

        // Insert the job on the RSVP's database connection so both writes commit together.
        Bus::dispatch($job->onConnection('database')->onQueue('rsvp-receipts')->beforeCommit());
    }
}
