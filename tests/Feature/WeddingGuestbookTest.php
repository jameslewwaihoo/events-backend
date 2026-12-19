<?php

namespace Tests\Feature;

use App\Models\Event;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class WeddingGuestbookTest extends TestCase
{
    use RefreshDatabase;

    public function test_wishes_are_public_without_contact_details_and_retries_do_not_duplicate_them()
    {
        $event = $this->event();
        $url = "/api/public/events/{$event->slug}/guestbook";
        $wish = [
            'submission_id' => (string) Str::uuid(),
            'name' => 'Wedding Guest',
            'message' => "Wishing you both a lifetime of happiness.\nWith love!",
            'contact_method' => 'email',
        ];

        $event->rsvps()->create(['name' => 'Earlier Guest', 'attendance_status' => 'declined', 'remarks' => 'Private RSVP note']);
        $this->getJson($url)->assertOk()->assertJsonPath('messages', []);
        $this->postJson($url, $wish)->assertJsonValidationErrors('contact');
        $this->postJson($url, $wish + ['contact' => 'invalid'])->assertJsonValidationErrors('contact');
        $this->postJson($url, $wish + ['contact' => 'guest@example.test'])->assertCreated();
        $this->postJson($url, $wish + ['contact' => 'guest@example.test'])->assertOk();

        $phoneWish = array_replace($wish, [
            'submission_id' => (string) Str::uuid(),
            'contact_method' => 'phone',
            'phone_country' => '65',
            'message' => 'Congratulations!',
        ]);
        $this->postJson($url, $phoneWish + ['contact' => '6789 1234'])->assertStatus(422)->assertJsonPath('code', 'invalid_mobile');
        $this->postJson($url, $phoneWish + ['contact' => '+65 9123 4567'])->assertCreated();

        $messages = $this->getJson($url)->assertOk()->assertJsonCount(2, 'messages')->json('messages');
        $this->assertSame(['id', 'name', 'message', 'created_at'], array_keys($messages[0]));
        $this->assertSame('Congratulations!', $messages[0]['message']);
        $this->assertSame($wish['message'], $messages[1]['message']);
        $this->assertDatabaseCount('wedding_wishes', 2);
    }

    public function test_guestbook_is_scoped_to_published_wedding_events_and_pages_through_wishes()
    {
        $event = $this->event();
        $preview = $this->event(['slug' => 'wedding-preview']);
        $url = "/api/public/events/{$event->slug}/guestbook";
        $oldestToken = (string) Str::uuid();
        foreach (range(1, 19) as $number) {
            DB::table('wedding_wishes')->insert([
                'event_id' => $event->id,
                'submission_id' => $number === 1 ? $oldestToken : (string) Str::uuid(),
                'name' => "Guest $number",
                'message' => "Wish $number",
                'created_at' => now(),
            ]);
        }

        $first = $this->getJson("$url?comment=$oldestToken")->assertOk()->assertJsonCount(18, 'messages')
            ->assertJsonPath('messages.0.message', 'Wish 19')->assertJsonPath('featured.message', 'Wish 1');
        $this->getJson("$url?before=".$first->json('before'))->assertOk()
            ->assertJsonCount(1, 'messages')->assertJsonPath('messages.0.message', 'Wish 1')->assertJsonPath('before', null);
        $this->getJson("/api/public/events/{$preview->slug}/guestbook?comment=$oldestToken")
            ->assertOk()->assertJsonCount(0, 'messages')->assertJsonPath('featured', null);
        $this->getJson($url.'?before[]=invalid')->assertJsonValidationErrors('before');
        $event->update(['status' => 'draft']);
        $this->getJson($url)->assertNotFound();
        $this->postJson($url, [])->assertNotFound();
        $this->event(['slug' => 'ordinary-event']);
        $this->getJson('/api/public/events/ordinary-event/guestbook')->assertNotFound();
    }

    public function test_the_wishes_navigation_appears_at_six_without_restricting_direct_links()
    {
        $event = $this->event();
        $preview = $this->event(['slug' => 'wedding-preview']);
        $url = "/api/public/events/{$event->slug}";

        $this->getJson($url)->assertOk()->assertJsonPath('show_wishes_in_navigation', false);

        $wishes = array_map(fn ($number) => [
            'event_id' => $event->id,
            'submission_id' => (string) Str::uuid(),
            'name' => "Guest $number",
            'message' => "Wish $number",
            'created_at' => now(),
        ], range(1, 6));
        DB::table('wedding_wishes')->insert(array_slice($wishes, 0, 5));
        DB::table('wedding_wishes')->insert(array_replace($wishes[5], ['event_id' => $preview->id]));

        $this->getJson($url)->assertOk()->assertJsonPath('show_wishes_in_navigation', false);
        $token = $wishes[0]['submission_id'];
        $this->getJson("$url/guestbook?comment=$token")->assertOk()
            ->assertJsonCount(5, 'messages')->assertJsonPath('featured.message', 'Wish 1');

        DB::table('wedding_wishes')->insert($wishes[5]);
        $this->getJson($url)->assertOk()->assertJsonPath('show_wishes_in_navigation', true);
    }

    private function event(array $attributes = []): Event
    {
        return Event::create($attributes + [
            'title' => 'James & Poh Yee',
            'slug' => 'james-and-poh-yee',
            'status' => Event::STATUS_PUBLISHED,
            'event_date' => '2027-09-25',
            'rsvp_deadline' => '2000-01-01',
            'private_rsvp' => true,
        ]);
    }
}
