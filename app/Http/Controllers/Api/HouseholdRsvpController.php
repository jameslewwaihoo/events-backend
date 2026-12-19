<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\Guest;
use App\Models\Rsvp;
use App\Services\RsvpReceipt;
use App\Services\WeddingWishAvatar;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class HouseholdRsvpController extends Controller
{
    public function show(Request $request, Event $event)
    {
        $guest = $this->invitation($request, $event)->with('householdReply')->firstOrFail();
        $reply = $guest->householdReply;
        $wish = $reply && $event->usesWeddingInvitation() ? $this->publicWish($reply) : null;

        return $this->response($event, $guest, $reply, $wish);
    }

    public function update(Request $request, Event $event)
    {
        $invitation = $this->invitation($request, $event);

        return DB::transaction(function () use ($request, $event, $invitation) {
            $event = Event::whereKey($event->id)->lockForUpdate()->firstOrFail();
            $guest = $invitation->lockForUpdate()->firstOrFail();

            if ($event->privateRsvpIsClosed()) {
                return response()->json(['message' => 'RSVP is closed.'], 422);
            }

            $data = $request->validate($this->replyRules($guest->party_size));
            $reply = $guest->householdReply()->firstOrNew();
            $firstReply = !$reply->exists;
            if ($firstReply && $this->hasPriorReply($event, [
                'email' => $this->normalizeContact('email', $guest->email),
                'phone' => $this->normalizeContact('phone', $guest->phone),
            ])) {
                return response()->json(['message' => 'An RSVP has already been submitted with this phone number or email.'], 409);
            }

            $reply->household_reply = true;
            $reply->fill($this->replyAttributes($event, $guest->name, $data));
            $guest->householdReply()->save($reply);
            $wish = $event->usesWeddingInvitation() ? $this->savePublicWish($reply, $data, $event->avatars_enabled) : null;
            if ($firstReply) {
                RsvpReceipt::enqueue($event, $reply, $guest->email, $guest->phone, $data, $wish?->submission_id);
            }

            return $this->response($event, $guest, $reply, $wish);
        }, 5);
    }

    public function submitShared(Request $request, Event $event)
    {
        abort_unless($event->status === Event::STATUS_PUBLISHED && $event->private_rsvp, 404);

        if ($event->privateRsvpIsClosed()) {
            return response()->json(['code' => 'closed'], 422);
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'contact' => ['required_if:attendance_status,attending', 'nullable', 'string', 'max:255'],
            'phone_country' => ['nullable', 'string', Rule::in(['60', '65'])],
        ] + $this->replyRules($event->sharedRsvpSeatLimit()));
        $contacts = [];
        if (isset($data['contact'])) {
            $country = $data['phone_country'] ?? null;
            $field = !$country && str_contains($data['contact'], '@') ? 'email' : 'phone';
            $contact = $field === 'phone' ? Guest::normalizedRsvpMobile($data['contact'], $country)
                : $this->normalizeContact($field, $data['contact']);
            if ($contact === null) {
                return response()->json(['code' => $country ? 'invalid_mobile' : 'invalid_contact'], 422);
            }
            if ($field === 'email' && Validator::make(['contact' => $contact], ['contact' => 'email'])->fails()) {
                return response()->json(['code' => 'invalid_contact'], 422);
            }
            $contacts[$field] = $contact;
        }

        return DB::transaction(function () use ($event, $contacts, $data) {
            $event = Event::whereKey($event->id)->lockForUpdate()->firstOrFail();
            abort_unless($event->status === Event::STATUS_PUBLISHED && $event->private_rsvp, 404);
            if ($event->privateRsvpIsClosed()) {
                return response()->json(['code' => 'closed'], 422);
            }

            if ($this->hasPriorReply($event, $contacts)) {
                return response()->json(['code' => 'duplicate_contact'], 409)->header('Cache-Control', 'no-store');
            }

            $reply = new Rsvp($this->replyAttributes($event, $data['name'], $data) + $contacts);
            $reply->household_reply = true;
            $reply->save();
            $wish = $event->usesWeddingInvitation() ? $this->savePublicWish($reply, $data, $event->avatars_enabled) : null;
            RsvpReceipt::enqueue($event, $reply, $reply->email, $reply->phone, $data, $wish?->submission_id);

            $receipt = $reply->only(['attendance_status', 'confirmed_seats', 'halal_meal']);
            if ($wish) {
                $receipt['public_wish_token'] = $wish->submission_id;
                if ($event->avatars_enabled && $wish->avatar !== null) {
                    $receipt += $this->avatarReceipt($event, $wish);
                }
            }

            return response()->json($receipt)
                ->header('Cache-Control', 'no-store');
        }, 5);
    }

    private function avatarReceipt(Event $event, object $wish): array
    {
        $result = ['public_wish_avatar' => WeddingWishAvatar::decode($wish->avatar)];
        $key = config('services.garden.key');
        if ($key && $event->slug === 'james-and-poh-yee') {
            $saved = DB::table('wedding_wishes')->where('event_id', $event->id)
                ->where('submission_id', $wish->submission_id)->first(['id', 'name', 'message']);
            $saved->avatar = $result['public_wish_avatar'];
            $payload = base64_encode(json_encode(['wish' => $saved, 'expires' => time() + 28800],
                JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            $result['garden_pass'] = $payload.'.'.hash_hmac('sha256', $payload, $key);
        }

        return $result;
    }

    private function publicWish(Rsvp $reply): ?object
    {
        return DB::table('wedding_wishes')->where('rsvp_id', $reply->id)->first(['submission_id', 'message', 'avatar']);
    }

    private function savePublicWish(Rsvp $reply, array $data, bool $enabled): ?object
    {
        if (!$enabled) {
            abort_if(isset($data['avatar']), 422, 'Avatars are disabled. Please submit a text wish.');
            unset($data['avatar']);
        }
        $existing = $this->publicWish($reply);
        if (!array_key_exists('public_wish', $data)) {
            return $existing;
        }

        $message = trim($data['public_wish'] ?? '');
        $wishes = DB::table('wedding_wishes');
        if ($message === '') {
            if ($existing) {
                $wishes->where('rsvp_id', $reply->id)->delete();
            }

            return null;
        }

        $attributes = ['message' => $message];
        if (array_key_exists('avatar', $data)) {
            $attributes['avatar'] = WeddingWishAvatar::encode($data['avatar']);
        }
        if ($existing) {
            $wishes->where('rsvp_id', $reply->id)->update($attributes);

            return (object) ($attributes + (array) $existing);
        }

        $token = (string) Str::uuid();
        $wishes->insert([
            'event_id' => $reply->event_id,
            'rsvp_id' => $reply->id,
            'submission_id' => $token,
            'name' => mb_substr($reply->name, 0, 100),
            'created_at' => now(),
        ] + $attributes);

        return (object) ($attributes + ['submission_id' => $token, 'avatar' => null]);
    }

    private function normalizeContact(string $field, ?string $value): ?string
    {
        return $field === 'phone'
            ? (Guest::normalizedRsvpMobile($value) ?? Guest::normalizedRsvpPhone($value))
            : mb_strtolower(trim($value ?? ''));
    }

    private function hasPriorReply(Event $event, array $contacts): bool
    {
        $contacts = array_filter($contacts);
        if (!$contacts) {
            return false;
        }

        return $event->rsvps()->with('guest')->lazyById()->contains(function (Rsvp $reply) use ($contacts) {
            foreach ($contacts as $field => $contact) {
                if ($this->normalizeContact($field, $reply->{$field}) === $contact
                    || ($reply->household_reply && $this->normalizeContact($field, optional($reply->guest)->{$field}) === $contact)) {
                    return true;
                }
            }

            return false;
        });
    }

    private function replyRules(int $seatLimit): array
    {
        return [
            'attendance_status' => ['required', Rule::in([Rsvp::STATUS_ATTENDING, Rsvp::STATUS_DECLINED])],
            'confirmed_seats' => [
                'exclude_unless:attendance_status,attending', 'required', 'integer', 'min:1', 'max:'.$seatLimit,
            ],
            'halal_meal' => ['exclude_unless:attendance_status,attending', 'nullable', 'boolean'],
            'remarks' => ['nullable', 'string', 'max:1000'],
            'public_wish' => ['required_with:avatar', 'nullable', 'string', 'max:1000'],
            'whatsapp_receipt' => ['sometimes', 'boolean'],
            'receipt_language' => ['sometimes', Rule::in(['en', 'zh'])],
        ] + WeddingWishAvatar::rules();
    }

    private function replyAttributes(Event $event, string $name, array $data): array
    {
        $attributes = [
            'event_id' => $event->id,
            'name' => $name,
            'attendance_status' => $data['attendance_status'],
            'confirmed_seats' => $data['confirmed_seats'] ?? 0,
            'submitted_at' => now(),
        ];

        if (array_key_exists('remarks', $data)) {
            $attributes['remarks'] = $data['remarks'];
        }

        if ($data['attendance_status'] === Rsvp::STATUS_DECLINED || array_key_exists('halal_meal', $data)) {
            $attributes['halal_meal'] = $data['halal_meal'] ?? null;
        }

        return $attributes;
    }

    private function invitation(Request $request, Event $event): Builder
    {
        abort_unless($event->status === Event::STATUS_PUBLISHED && $event->private_rsvp, 404);

        $token = $request->bearerToken();
        abort_unless($token && preg_match('/\A[a-f0-9]{64}\z/', $token), 404);

        return $event->guests()->where('invitation_token', $token)->getQuery();
    }

    private function response(Event $event, Guest $guest, ?Rsvp $reply, ?object $wish)
    {
        $replyData = $reply?->only(['attendance_status', 'confirmed_seats', 'remarks', 'halal_meal']);
        if ($wish) {
            $replyData['public_wish'] = $wish->message;
            $replyData['public_wish_token'] = $wish->submission_id;
            if ($event->avatars_enabled && $wish->avatar !== null) {
                $replyData += $this->avatarReceipt($event, $wish);
            }
        }

        return response()->json([
            'name' => $guest->name,
            'seat_limit' => (int) $guest->party_size,
            'closed' => $event->privateRsvpIsClosed(),
            'offers_whatsapp_receipt' => RsvpReceipt::offersWhatsapp($event) && Guest::normalizedRsvpMobile($guest->phone) !== null,
            'reply' => $replyData,
        ])->header('Cache-Control', 'no-store, private');
    }
}
