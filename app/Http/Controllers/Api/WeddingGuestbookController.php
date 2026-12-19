<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\Guest;
use App\Services\WeddingWishAvatar;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class WeddingGuestbookController extends Controller
{
    private const PUBLIC_FIELDS = ['id', 'name', 'message', 'created_at'];
    private const PAGE_SIZE = 18;
    private const GARDEN_SIZE = 100;

    public function status(Event $event)
    {
        return response()->json(['avatars_enabled' => $event->status === Event::STATUS_PUBLISHED
            && $event->usesWeddingInvitation() && $event->avatars_enabled])->header('Cache-Control', 'no-store');
    }

    public function index(Request $request, Event $event)
    {
        abort_unless($event->status === Event::STATUS_PUBLISHED && $event->usesWeddingInvitation(), 404);
        $data = $request->validate([
            'before' => ['sometimes', 'required', 'integer', 'min:1'],
            'comment' => ['sometimes', 'required', 'uuid'],
            'view' => ['sometimes', 'required', Rule::in(['avatars'])],
        ]);

        $avatarRoom = ($data['view'] ?? null) === 'avatars';
        abort_if($avatarRoom && !$event->avatars_enabled, 403);
        $pageSize = $avatarRoom ? self::GARDEN_SIZE : self::PAGE_SIZE;
        $fields = $avatarRoom ? [...self::PUBLIC_FIELDS, 'avatar'] : self::PUBLIC_FIELDS;
        $wishes = DB::table('wedding_wishes')->where('event_id', $event->id)
            ->when($avatarRoom, fn ($query) => $query->whereNotNull('avatar'));
        $messages = (clone $wishes)
            ->when(isset($data['before']), fn ($query) => $query->where('id', '<', $data['before']))
            ->orderByDesc('id')->limit($pageSize + 1)->get($fields);
        $page = $messages->take($pageSize);

        $result = [
            'avatars_enabled' => (bool) $event->avatars_enabled,
            'title' => $event->title,
            'messages' => $page->map(fn ($wish) => $this->publicWish($wish)),
            'before' => $messages->count() > $pageSize ? $page->last()->id : null,
        ];
        if (isset($data['comment']) && !isset($data['before'])) {
            $featured = $wishes->where('submission_id', strtolower($data['comment']))->first($fields);
            $result['featured'] = $featured ? $this->publicWish($featured) : null;
        }

        return response()->json($result)->header('Cache-Control', 'no-store');
    }

    public function store(Request $request, Event $event)
    {
        abort_unless($event->status === Event::STATUS_PUBLISHED && $event->usesWeddingInvitation(), 404);

        $data = $request->validate([
            'submission_id' => ['required', 'uuid'],
            'name' => ['required', 'string', 'max:100'],
            'message' => ['required', 'string', 'max:1000'],
            'contact_method' => ['required', Rule::in(['phone', 'email'])],
            'contact' => [
                'required', 'string', 'max:255',
                Rule::when($request->input('contact_method') === 'email', ['email']),
            ],
            'phone_country' => ['exclude_unless:contact_method,phone', 'required', Rule::in(['60', '65'])],
        ] + ($event->avatars_enabled ? WeddingWishAvatar::rules() : ['avatar' => ['prohibited']]));

        if ($data['contact_method'] === 'phone' && Guest::normalizedRsvpMobile($data['contact'], $data['phone_country']) === null) {
            return response()->json(['code' => 'invalid_mobile'], 422);
        }

        // A retried request returns the already saved wish. Contact details are only used for validation.
        $key = ['event_id' => $event->id, 'submission_id' => strtolower($data['submission_id'])];
        $created = DB::table('wedding_wishes')->insertOrIgnore($key + [
            'name' => $data['name'],
            'message' => $data['message'],
            'created_at' => now(),
        ] + (isset($data['avatar']) ? ['avatar' => WeddingWishAvatar::encode($data['avatar'])] : []));

        $wish = DB::table('wedding_wishes')->where($key)
            ->first(isset($data['avatar']) ? [...self::PUBLIC_FIELDS, 'avatar'] : self::PUBLIC_FIELDS);

        return response()->json($this->publicWish($wish), $created ? 201 : 200)
            ->header('Cache-Control', 'no-store');
    }

    private function publicWish(object $wish): object
    {
        $wish->created_at = Carbon::parse($wish->created_at)->toIso8601String();
        if (isset($wish->avatar)) {
            $wish->avatar = WeddingWishAvatar::decode($wish->avatar);
        }

        return $wish;
    }
}
