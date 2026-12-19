<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Guest;
use App\Models\Rsvp;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class HouseholdRsvpTest extends TestCase
{
    use RefreshDatabase;

    public function test_households_can_reply_and_change_headcount_using_their_personal_link()
    {
        $event = $this->event();
        $solo = $this->invite($event, 'Solo Guest', 1);
        $couple = $this->invite($event, 'The Couple', 2);
        $family = $this->invite($event, 'The Family', 4);

        $url = "/api/public/events/{$event->slug}/household-rsvp";
        $this->getJson($url, $this->headers($family))
            ->assertOk()
            ->assertJson(['name' => 'The Family', 'seat_limit' => 4, 'closed' => false, 'reply' => null]);

        $this->reply($event, $solo, 'attending', 1)->assertOk();
        $this->reply($event, $couple, 'attending', 1)->assertOk();
        $this->reply($event, $family, 'attending', 5)->assertJsonValidationErrors('confirmed_seats');
        $this->reply($event, $family, 'attending', 4)->assertOk();
        $firstId = $family->householdReply()->firstOrFail()->id;
        $this->reply($event, $family, 'attending', 2)->assertOk();

        $this->getJson($url, $this->headers($family))
            ->assertOk()->assertJsonPath('reply.confirmed_seats', 2);
        $this->assertSame($firstId, $family->householdReply()->firstOrFail()->id);
        $this->assertSame(3, $event->reportableRsvps()->count());
        $this->assertEquals(4, $event->reportableRsvps()->sum('confirmed_seats'));

        $this->reply($event, $family, 'declined', 2)->assertOk()->assertJsonPath('reply.confirmed_seats', 0);
        $this->assertEquals(2, $event->reportableRsvps()->sum('confirmed_seats'));
    }

    public function test_private_replies_require_the_right_event_link_and_respect_the_local_deadline()
    {
        $event = $this->event(['rsvp_deadline' => '2027-09-10']);
        $guest = $this->invite($event, 'Private Guest', 2);
        $otherEvent = $this->event(['slug' => 'another-event']);
        $url = "/api/public/events/{$event->slug}";

        $this->getJson("$url/rsvp?email=guest@example.test")->assertNotFound();
        $this->postJson("$url/rsvp", ['name' => 'Test', 'attendance_status' => 'attending'])->assertNotFound();
        $this->getJson("$url/household-rsvp")->assertNotFound();
        $this->getJson("/api/public/events/{$otherEvent->slug}/household-rsvp", $this->headers($guest))->assertNotFound();

        try {
            \Carbon\Carbon::setTestNow('2027-09-10 15:59:00 UTC');
            $this->reply($event, $guest, 'attending', 2)->assertOk();
            \Carbon\Carbon::setTestNow('2027-09-10 16:00:00 UTC');
            $this->reply($event, $guest, 'declined', 0)->assertStatus(422);
            $this->getJson("$url/household-rsvp", $this->headers($guest))
                ->assertOk()->assertJsonPath('closed', true)->assertJsonPath('reply.confirmed_seats', 2);
        } finally {
            \Carbon\Carbon::setTestNow();
        }
    }

    public function test_the_admin_can_create_invitations_and_export_confirmed_seats()
    {
        config(['services.invitation.web_url' => 'http://localhost:5173']);
        $admin = User::factory()->create(['role' => 'admin']);
        $this->get('/login')->assertOk();
        $this->post('/login', ['email' => $admin->email, 'password' => 'password'])->assertRedirect('/dashboard');
        $this->get('/admin/events/create')->assertOk()->assertSee('Use the shared RSVP form with a guest count');
        $this->post('/admin/events', [
            'user_id' => $admin->id,
            'event_type' => 'wedding',
            'title' => 'Wedding Invitation',
            'slug' => 'wedding',
            'status' => 'published',
            'event_date' => '2027-09-25',
            'private_rsvp' => '1',
        ])->assertRedirect('/admin/events');
        $event = Event::where('slug', 'wedding')->firstOrFail();
        $path = "/my-events/{$event->id}/guests";
        $this->post($path, ['name' => 'Family Guest', 'party_size' => 4])->assertRedirect($path);
        $family = $event->guests()->firstOrFail();
        $family->issueInvitation();
        $family->save();
        $this->invite($event, 'Awaiting Reply', 2);

        $this->get($path)->assertOk()->assertSee('data-invitation-url="http://localhost:5173/e/wedding"', false)
            ->assertDontSee('#invite=');
        $this->reply($event, $family, 'attending', 3)->assertOk();

        $this->put("$path/{$family->id}", ['name' => $family->name, 'party_size' => 2, 'email' => $family->email])
            ->assertSessionHasErrors('party_size');

        $rsvpPath = "/admin/events/{$event->id}/rsvps";
        $this->get($rsvpPath)->assertOk()->assertSeeInOrder(['Confirmed seats', '<dd>3</dd>', 'Pending invitations', '<dd>1</dd>'], false);
        $this->get('/dashboard')->assertOk()->assertSee('3 confirmed seats')->assertSee('1 pending invitations');
        $csv = $this->get("$rsvpPath/export")->assertOk()->streamedContent();
        $this->assertStringContainsString("submitted_at,confirmed_seats,halal_meal\n", $csv);
        $this->assertMatchesRegularExpression('/^attending,"Family Guest",.*?,3,$/m', $csv);

        $reply = $family->householdReply()->firstOrFail();
        $this->put("/my-events/{$event->id}/rsvps/{$reply->id}", ['attendance_status' => 'declined'])
            ->assertRedirect("/my-events/{$event->id}/rsvps");
        $this->assertSame(0, $reply->fresh()->confirmed_seats);

        $this->actingAs(User::factory()->create())->get($path)->assertForbidden();
    }

    public function test_admin_can_copy_the_public_wedding_homepage_as_the_shared_rsvp_link()
    {
        config(['services.invitation.web_url' => 'https://whywedo.life']);
        $admin = User::factory()->create(['role' => 'admin']);
        $event = $this->event(['slug' => 'james-and-poh-yee', 'user_id' => $admin->id]);

        $this->actingAs($admin)->get("/my-events/{$event->id}/guests")
            ->assertOk()->assertSee('data-invitation-url="https://whywedo.life/"', false);
    }

    public function test_shared_rsvp_accepts_new_guests_and_blocks_repeat_contacts_without_overwriting()
    {
        $event = $this->event();
        $event->guests()->create(['name' => 'Pending Guest', 'party_size' => 1, 'phone' => '+60 12-345 6789']);
        $url = "/api/public/events/{$event->slug}/household-rsvp";
        $reply = ['name' => 'New Guest', 'contact' => '0060 (12) 345-6789', 'attendance_status' => 'attending', 'confirmed_seats' => 3];

        $this->getJson($url)->assertNotFound();
        $this->postJson($url, ['contact' => 'bad contact'] + $reply)->assertStatus(422)->assertExactJson(['code' => 'invalid_contact']);
        $this->postJson($url, $reply)->assertOk()->assertExactJson(['attendance_status' => 'attending', 'confirmed_seats' => 3, 'halal_meal' => null]);
        $this->postJson($url, ['name' => 'Another Guest', 'contact' => '+60 12-345 6789', 'attendance_status' => 'declined'] + $reply)
            ->assertStatus(409)->assertExactJson(['code' => 'duplicate_contact']);
        $saved = $event->reportableRsvps()->sole();
        $this->assertSame('New Guest', $saved->name);
        $this->assertSame(3, $saved->confirmed_seats);
        $this->assertSame('60123456789', $saved->phone);
        $this->assertNull($saved->guest_id);

        $this->postJson($url, ['contact' => 'New@EXAMPLE.test', 'attendance_status' => 'declined'] + $reply)
            ->assertOk()->assertJsonPath('confirmed_seats', 0);
        $this->postJson($url, ['contact' => 'new@example.test'] + $reply)->assertStatus(409);
        $this->assertSame(2, $event->reportableRsvps()->count());
        $other = $this->event(['slug' => 'another-wedding']);
        $this->postJson("/api/public/events/{$other->slug}/household-rsvp", $reply)->assertOk();
        $event->update(['rsvp_deadline' => '2000-01-01']);
        $this->postJson($url, $reply)->assertStatus(422)->assertExactJson(['code' => 'closed']);
    }

    public function test_shared_and_legacy_replies_are_deduplicated_and_admin_can_edit_shared_replies()
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $event = $this->event(['user_id' => $admin->id]);
        $legacy = $this->invite($event, 'Legacy Guest', 4);
        $legacy->update(['email' => 'legacy@example.test']);
        $this->reply($event, $legacy, 'attending', 2)->assertOk();
        $url = "/api/public/events/{$event->slug}/household-rsvp";
        $reply = ['name' => 'Guest', 'contact' => 'LEGACY@example.test', 'attendance_status' => 'attending', 'confirmed_seats' => 2];
        $this->postJson($url, $reply)->assertStatus(409);

        $newGuest = $this->invite($event, 'New Guest', 4);
        $newGuest->update(['email' => 'new@example.test']);
        $this->postJson($url, ['contact' => $newGuest->email] + $reply)->assertOk();
        $this->reply($event, $newGuest, 'attending', 2)->assertStatus(409);
        $this->reply($event, $legacy, 'attending', 3)->assertOk();

        $submitted = $event->reportableRsvps()->where('email', $newGuest->email)->sole();
        $adminPage = "/my-events/{$event->id}/rsvps/{$submitted->id}";
        $this->actingAs($admin)->get("$adminPage/edit")->assertOk()->assertSee($newGuest->email);
        $this->put($adminPage, ['attendance_status' => 'declined'])->assertRedirect("/my-events/{$event->id}/rsvps");
        $this->assertSame(0, $submitted->fresh()->confirmed_seats);
    }

    public function test_shared_rsvp_validates_mobile_numbers_for_the_selected_country()
    {
        $event = $this->event();
        $url = "/api/public/events/{$event->slug}/household-rsvp";
        $reply = ['name' => 'Guest', 'attendance_status' => 'declined'];

        foreach ([
            ['60', '012-345 6789', '60123456789'],
            ['60', '+60 11-1234 5678', '601112345678'],
            ['65', '8123 4567', '6581234567'],
            ['65', '+65 9123 4567', '6591234567'],
        ] as [$country, $contact, $savedPhone]) {
            $this->postJson($url, $reply + ['contact' => $contact, 'phone_country' => $country])->assertOk();
            $this->assertDatabaseHas('rsvps', ['event_id' => $event->id, 'phone' => $savedPhone]);
        }

        foreach ([
            ['60', '03-1234 5678'],
            ['60', '011-123 4567'],
            ['65', '6123 4567'],
            ['65', '9123 456'],
            ['60', '+65 9234 5678'],
        ] as [$country, $contact]) {
            $this->postJson($url, $reply + ['contact' => $contact, 'phone_country' => $country])
                ->assertStatus(422)->assertExactJson(['code' => 'invalid_mobile']);
        }

        $this->postJson($url, $reply + ['contact' => '0060 12-345 6789', 'phone_country' => '60'])
            ->assertStatus(409)->assertExactJson(['code' => 'duplicate_contact']);
        $this->assertSame(4, $event->reportableRsvps()->count());
    }

    public function test_shared_rsvp_uses_the_configured_limit_from_public_event_details()
    {
        config(['wedding.shared_rsvp_seat_limit' => 4]);
        $event = $this->event();
        $url = "/api/public/events/{$event->slug}";
        $data = ['name' => 'Guest', 'contact' => 'guest@example.test', 'attendance_status' => 'attending'];

        $this->getJson($url)->assertOk()->assertJsonPath('shared_rsvp_seat_limit', 4);
        $this->postJson("$url/household-rsvp", $data + ['confirmed_seats' => 5])
            ->assertUnprocessable()->assertJsonValidationErrors('confirmed_seats');
        $this->postJson("$url/household-rsvp", $data + ['confirmed_seats' => 4])
            ->assertOk()->assertJsonPath('confirmed_seats', 4);

        $household = $this->invite($event, 'Larger household', 7);
        $this->reply($event, $household, 'attending', 7)->assertOk();
    }

    public function test_rsvp_contact_is_required_only_when_attending()
    {
        $event = $this->event();
        $url = "/api/public/events/{$event->slug}/household-rsvp";
        $declined = ['name' => 'Guest', 'attendance_status' => 'declined'];
        $attending = ['attendance_status' => 'attending', 'confirmed_seats' => 1] + $declined;

        $this->postJson($url, $attending)->assertJsonValidationErrors('contact');
        $this->postJson($url, $attending + ['contact' => ' '])->assertJsonValidationErrors('contact');
        $this->postJson($url, $declined)->assertOk()->assertJsonPath('confirmed_seats', 0);
        $this->postJson($url, $declined + ['contact' => '', 'phone_country' => '60'])->assertOk();
        $this->assertSame(2, $event->reportableRsvps()->whereNull('phone')->whereNull('email')->count());

        $this->postJson($url, $declined + ['contact' => '6123 4567', 'phone_country' => '65'])
            ->assertStatus(422)->assertExactJson(['code' => 'invalid_mobile']);
        $this->postJson($url, $attending + ['contact' => 'guest@example.test'])->assertOk();
        $this->postJson($url, $declined + ['contact' => 'GUEST@example.test'])
            ->assertStatus(409)->assertExactJson(['code' => 'duplicate_contact']);
    }

    public function test_existing_public_events_keep_their_rsvp_flow()
    {
        $event = $this->event(['private_rsvp' => false]);
        $url = "/api/public/events/{$event->slug}/rsvp";
        $reply = ['name' => 'Existing Guest', 'email' => 'guest@example.test', 'attendance_status' => 'attending'];

        $this->postJson($url, $reply)->assertOk()->assertJsonPath('mode', 'created');
        $this->getJson($url . '?email=guest@example.test')->assertOk()->assertJsonPath('data.attendance_status', 'attending');
        $this->postJson($url, array_replace($reply, ['attendance_status' => 'declined']))
            ->assertOk()->assertJsonPath('mode', 'updated');
        $this->assertSame(1, Rsvp::where('event_id', $event->id)->count());
    }

    public function test_halal_meal_preferences_are_optional_and_available_in_admin_reports()
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $event = $this->event(['user_id' => $admin->id]);
        $url = "/api/public/events/{$event->slug}/household-rsvp";
        $data = ['name' => 'Guest', 'attendance_status' => 'attending', 'confirmed_seats' => 2];
        $this->postJson($url, $data + ['contact' => 'yes@example.test', 'halal_meal' => 'maybe'])
            ->assertJsonValidationErrors('halal_meal');
        $this->postJson($url, $data + ['contact' => 'yes@example.test', 'halal_meal' => '1'])->assertOk()
            ->assertJsonPath('halal_meal', true);
        $this->postJson($url, $data + ['contact' => 'no@example.test', 'halal_meal' => '0'])->assertOk()
            ->assertJsonPath('halal_meal', false);
        $this->postJson($url, $data + ['contact' => 'omitted@example.test'])->assertOk();
        $this->postJson($url, ['attendance_status' => 'declined'] + $data + [
            'contact' => 'declined@example.test', 'halal_meal' => '1',
        ])->assertOk();

        $replies = $event->reportableRsvps()->get()->keyBy('email');
        $this->assertTrue($replies['yes@example.test']->halal_meal);
        $this->assertFalse($replies['no@example.test']->halal_meal);
        $this->assertNull($replies['omitted@example.test']->halal_meal);
        $this->assertNull($replies['declined@example.test']->halal_meal);

        $legacy = $this->invite($event, 'Legacy Guest', 4);
        $this->putJson($url, $data + ['halal_meal' => true], $this->headers($legacy))->assertOk()
            ->assertJsonPath('reply.halal_meal', true);
        $this->reply($event, $legacy, 'attending', 3)->assertOk()->assertJsonPath('reply.halal_meal', true);
        $this->getJson($url, $this->headers($legacy))->assertOk()->assertJsonPath('reply.halal_meal', true);

        $this->actingAs($admin)->get("/admin/events/{$event->id}/rsvps")->assertOk()->assertSee('Halal meal');
        $csv = $this->get("/admin/events/{$event->id}/rsvps/export")->assertOk()->streamedContent();
        $this->assertMatchesRegularExpression('/^attending,Guest,yes@example\.test,.*?,2,Yes$/m', $csv);
        $this->assertMatchesRegularExpression('/^attending,Guest,no@example\.test,.*?,2,No$/m', $csv);
        $editor = "/my-events/{$event->id}/rsvps/{$replies['no@example.test']->id}";
        $this->get("$editor/edit")->assertOk()->assertSee('Halal meal needed if attending');
        $this->put($editor, $data + ['halal_meal' => '1'])->assertRedirect();
        $this->assertTrue($replies['no@example.test']->fresh()->halal_meal);
        $this->put($editor, ['attendance_status' => 'declined', 'halal_meal' => '1'])->assertRedirect();
        $this->assertNull($replies['no@example.test']->fresh()->halal_meal);
    }

    public function test_an_existing_rsvp_message_survives_an_update_without_remarks()
    {
        $event = $this->event(['slug' => 'james-and-poh-yee']);
        $guest = $this->invite($event, 'Guest', 2);
        $url = "/api/public/events/{$event->slug}/household-rsvp";
        $this->putJson($url, [
            'attendance_status' => 'attending', 'confirmed_seats' => 2, 'remarks' => 'An earlier message.',
        ], $this->headers($guest))->assertOk();

        $this->reply($event, $guest, 'attending', 1)->assertOk()
            ->assertJsonPath('reply.remarks', 'An earlier message.');
    }

    public function test_a_new_rsvp_queues_one_email_receipt_and_the_worker_sends_it()
    {
        config(['services.rsvp_resend' => [
            'api_key' => 'test-api-key', 'from_address' => 'wedding@example.test',
            'template_id' => 'rsvp-en', 'chinese_template_id' => 'rsvp-zh',
        ]]);
        config(['services.invitation.web_url' => 'https://whywedo.life']);
        $emailsUrl = 'https://api.resend.com/emails';
        Http::fake([$emailsUrl => Http::response(['id' => 'test-email'])]);
        $event = $this->event([
            'slug' => 'james-and-poh-yee', 'venue_name' => 'Garden Hall & Terrace', 'venue_address' => '1 Wedding Lane',
        ]);
        $guest = $this->invite($event, 'Guest', 2);
        $guest->update(['email' => 'household@example.test']);
        $url = "/api/public/events/{$event->slug}/household-rsvp";
        $reply = ['name' => 'Shared guest', 'attendance_status' => 'declined'];

        $this->postJson($url, $reply)->assertOk();
        $this->assertDatabaseCount('jobs', 0);

        $emailReply = $reply + ['contact' => 'guest@example.test', 'receipt_language' => 'zh', 'public_wish' => 'Congratulations!'];
        $commentToken = $this->postJson($url, $emailReply)->assertOk()->json('public_wish_token');
        $this->assertNotEmpty($commentToken);
        $this->getJson("/api/public/events/{$event->slug}/guestbook?comment=$commentToken")
            ->assertOk()->assertJsonPath('featured.message', 'Congratulations!');
        $this->postJson($url, $emailReply)->assertStatus(409);
        $this->reply($event, $guest, 'attending', 2)->assertOk();
        $this->reply($event, $guest, 'attending', 1)->assertOk();
        $this->assertDatabaseCount('jobs', 2);
        $this->assertStringNotContainsString('guest@example.test', DB::table('jobs')->first()->payload);

        Http::assertNothingSent();
        $this->workReceiptQueue();
        $this->assertDatabaseCount('jobs', 0);

        Http::assertSentCount(2);
        $replyId = $event->rsvps()->where('email', 'guest@example.test')->value('id');
        Http::assertSent(fn (Request $request) => $request->url() === $emailsUrl
            && $request['from'] === 'James & Poh Yee <wedding@example.test>'
            && $request['to'] === ['guest@example.test']
            && str_contains($request['text'], "https://whywedo.life/e/james-and-poh-yee/guestbook?comment=$commentToken")
            && str_contains($request['html'], 'href="https://whywedo.life/e/james-and-poh-yee/guestbook?comment='.$commentToken.'"')
            && $request['subject'] === '谢谢你回复我们的婚礼邀请'
            && str_contains($request['text'], '无法出席')
            && !str_contains($request['text'], 'Garden Hall')
            && $request->hasHeader('Idempotency-Key', 'wedding-rsvp/'.$replyId));
        Http::assertSent(fn (Request $request) => $request['to'] === ['household@example.test']
            && $request['subject'] === 'Your wedding RSVP is confirmed'
            && str_contains($request['text'], 'Saturday, 25 September 2027')
            && str_contains($request['text'], 'Garden Hall & Terrace, 1 Wedding Lane')
            && str_contains($request['html'], 'Garden Hall &amp; Terrace, 1 Wedding Lane')
            && !str_contains($request['text'], 'guestbook?comment='));
    }

    public function test_whatsapp_receipts_require_opt_in_and_delivery_failure_preserves_the_rsvp()
    {
        config(['services.rsvp_whatsapp' => [
            'account_sid' => 'ACtest', 'api_key' => 'SKtest', 'api_secret' => 'test-secret',
            'messaging_service_sid' => 'MGtest',
            'attending_content_sid' => 'HXattendEn', 'chinese_attending_content_sid' => 'HXattendZh',
            'declined_content_sid' => 'HXdeclineEn', 'chinese_declined_content_sid' => null,
        ]]);
        $messagesUrl = 'https://api.twilio.com/2010-04-01/Accounts/ACtest/Messages.json';
        Http::fake([$messagesUrl => Http::sequence()->push(['sid' => 'SMtest'], 201)->push([], 400)->push(['sid' => 'SMdecline'], 201)]);
        $event = $this->event(['slug' => 'james-and-poh-yee', 'venue_address' => '1 Wedding Lane']);
        $eventUrl = "/api/public/events/{$event->slug}";
        $url = "$eventUrl/household-rsvp";
        $reply = ['name' => 'Shared guest', 'attendance_status' => 'attending', 'confirmed_seats' => 1, 'phone_country' => '65'];

        $this->getJson($eventUrl)->assertJsonPath('offers_whatsapp_receipt', true);
        $this->postJson($url, $reply + ['contact' => '91234567'])->assertOk();
        $this->assertDatabaseCount('jobs', 0);
        $commentToken = $this->postJson($url, $reply + [
            'contact' => '91234568', 'whatsapp_receipt' => true, 'receipt_language' => 'zh', 'public_wish' => 'See you both!',
        ])->assertOk()->json('public_wish_token');
        $this->postJson($url, $reply + ['contact' => '91234569', 'whatsapp_receipt' => true])->assertOk();
        $this->postJson($url, [
            'attendance_status' => 'declined', 'contact' => '91234570', 'whatsapp_receipt' => true, 'receipt_language' => 'zh',
        ] + $reply)->assertOk();
        Http::assertNothingSent();

        $this->workReceiptQueue();

        Http::assertSentCount(3);
        Http::assertSent(fn (Request $request) => $request->url() === $messagesUrl
            && $request['To'] === 'whatsapp:+6591234568'
            && $request['MessagingServiceSid'] === 'MGtest'
            && json_decode($request['ContentVariables'], true) === [1 => '2027年9月25日', 2 => '1 Wedding Lane', 3 => $commentToken]
            && $request['ContentSid'] === 'HXattendZh');
        Http::assertSent(fn (Request $request) => $request['To'] === 'whatsapp:+6591234570'
            && $request['ContentSid'] === 'HXdeclineEn'
            && json_decode($request['ContentVariables'], true) === [1 => 'all']);
        $this->assertDatabaseHas('rsvps', ['phone' => '6591234569', 'attendance_status' => 'attending']);
        $this->assertDatabaseCount('failed_jobs', 1);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_a_household_can_edit_its_public_wish_without_changing_its_link_or_publishing_private_remarks()
    {
        $event = $this->event(['slug' => 'james-and-poh-yee']);
        $guest = $this->invite($event, 'Guest', 2);
        $url = "/api/public/events/{$event->slug}";
        $reply = ['attendance_status' => 'attending', 'confirmed_seats' => 2];

        $token = $this->putJson("$url/household-rsvp", $reply + [
            'public_wish' => 'First version', 'remarks' => 'Private RSVP detail',
        ], $this->headers($guest))->assertOk()->json('reply.public_wish_token');
        $this->assertNotEmpty($token);
        $this->putJson("$url/household-rsvp", $reply + ['public_wish' => 'Revised wish'], $this->headers($guest))
            ->assertOk()->assertJsonPath('reply.public_wish_token', $token);

        $this->getJson("$url/guestbook?comment=$token")->assertOk()
            ->assertJsonCount(1, 'messages')->assertJsonPath('featured.message', 'Revised wish')
            ->assertDontSee('Private RSVP detail');
        $this->getJson("$url/household-rsvp", $this->headers($guest))->assertOk()
            ->assertJsonPath('reply.public_wish', 'Revised wish');
    }

    public function test_admin_controls_garden_access_and_only_avatar_owners_receive_a_pass()
    {
        config(['services.garden.key' => 'test-only']);
        $admin = User::factory()->create(['role' => 'admin']);
        $fields = ['user_id' => $admin->id, 'event_type' => 'wedding', 'slug' => 'james-and-poh-yee',
            'title' => 'Wedding', 'status' => 'published', 'event_date' => '2027-09-25'];
        $event = $this->event($fields);
        $path = "/admin/events/{$event->id}";
        $url = "/api/public/events/{$event->slug}";
        $this->actingAs($admin)->get("$path/edit")->assertOk()->assertSee('Enable avatars and the Wish Garden');
        $this->getJson("$url/garden-status")->assertJsonPath('avatars_enabled', false);
        $this->put($path, $fields + ['avatars_enabled' => '1'])->assertRedirect('/admin/events');
        $this->getJson($url)->assertJsonPath('avatars_enabled', true);
        $pass = $this->postJson("$url/household-rsvp", ['name' => 'Garden Guest', 'attendance_status' => 'declined',
            'public_wish' => 'Congratulations!', 'avatar' => ['skin' => 'golden', 'hair' => 'bun',
                'hair_color' => 'espresso', 'outfit' => 'jade']])->assertOk()->json('garden_pass');
        [$payload, $signature] = explode('.', $pass);
        $this->assertSame(hash_hmac('sha256', $payload, 'test-only'), $signature);
        $this->getJson("$url/guestbook?view=avatars")->assertOk()->assertJsonMissingPath('messages.0.garden_pass');
        $this->put($path, $fields + ['avatars_enabled' => '0'])->assertRedirect('/admin/events');
        $this->getJson("$url/garden-status")->assertJsonPath('avatars_enabled', false);
        $this->getJson("$url/guestbook?view=avatars")->assertForbidden();
    }

    public function test_shared_and_invited_guests_can_publish_a_wish_with_an_optional_avatar()
    {
        $event = $this->event(['slug' => 'wedding-preview', 'avatars_enabled' => true]);
        $guest = $this->invite($event, 'Invited Guest', 2);
        $url = "/api/public/events/{$event->slug}";
        $avatar = ['skin' => 'golden', 'hair' => 'bun', 'hair_color' => 'espresso', 'outfit' => 'jade'];
        $wish = ['attendance_status' => 'declined', 'public_wish' => 'A wish in the garden', 'avatar' => $avatar];

        $this->postJson("$url/household-rsvp", ['name' => 'Shared Guest', 'attendance_status' => 'declined', 'avatar' => $avatar])
            ->assertJsonValidationErrors('public_wish');
        $this->postJson("$url/household-rsvp", ['name' => 'Shared Guest'] + array_replace($wish, [
            'avatar' => array_replace($avatar, ['outfit' => 'unknown']),
        ]))->assertJsonValidationErrors('avatar.outfit');
        $maleAvatar = array_replace($avatar, ['hair' => 'curls_glasses', 'outfit' => 'navy']);
        $this->postJson("$url/household-rsvp", ['name' => 'Shared Guest', 'avatar' => $maleAvatar] + $wish)
            ->assertOk()->assertJsonPath('public_wish_avatar', $maleAvatar);
        $token = $this->putJson("$url/household-rsvp", $wish, $this->headers($guest))
            ->assertOk()->assertJsonPath('reply.public_wish_avatar', $avatar)->json('reply.public_wish_token');

        $this->getJson("$url/guestbook?view=avatars&comment=$token")->assertOk()
            ->assertJsonCount(2, 'messages')->assertJsonPath('featured.avatar', $avatar)
            ->assertJsonPath('messages.1.avatar', $maleAvatar);
        $this->getJson("$url/guestbook")->assertOk()->assertJsonCount(2, 'messages')
            ->assertJsonMissingPath('messages.0.avatar');
        $this->getJson("$url/household-rsvp", $this->headers($guest))->assertOk()
            ->assertJsonPath('reply.public_wish_avatar', $avatar);
        $this->putJson("$url/household-rsvp", ['attendance_status' => 'declined', 'public_wish' => 'Revised wish'], $this->headers($guest))
            ->assertOk()->assertJsonPath('reply.public_wish_avatar', $avatar);
        $event->update(['avatars_enabled' => false]);
        $this->getJson("$url/guestbook")->assertJsonPath('avatars_enabled', false)->assertJsonCount(2, 'messages');
        $this->getJson("$url/guestbook?view=avatars")->assertForbidden();
        $this->postJson("$url/household-rsvp", ['name' => 'Blocked'] + $wish)->assertStatus(422);
        $this->putJson("$url/household-rsvp", ['attendance_status' => 'declined', 'public_wish' => 'Text only', 'avatar' => null], $this->headers($guest))
            ->assertOk()->assertJsonMissingPath('reply.public_wish_avatar');
        $event->update(['avatars_enabled' => true]);
        $this->getJson("$url/guestbook?view=avatars&comment=$token")->assertJsonPath('featured.avatar', $avatar);
        $this->putJson("$url/household-rsvp", array_replace($wish, ['avatar' => null]), $this->headers($guest))
            ->assertOk()->assertJsonPath('reply.public_wish_token', $token)->assertJsonMissingPath('reply.public_wish_avatar');
        $this->getJson("$url/guestbook?view=avatars&comment=$token")->assertOk()
            ->assertJsonCount(1, 'messages')->assertJsonPath('featured', null);
        $this->getJson("$url/guestbook?comment=$token")->assertOk()->assertJsonPath('featured.message', $wish['public_wish']);
    }

    private function workReceiptQueue(): void
    {
        // The daemon clears resolved facades between jobs.
        Http::swap(Http::getFacadeRoot());
        Artisan::call('queue:work', [
            'connection' => 'database', '--queue' => 'rsvp-receipts', '--stop-when-empty' => true, '--sleep' => 0,
        ]);
    }

    private function event(array $attributes = []): Event
    {
        return Event::create(array_replace([
            'title' => 'Wedding Invitation',
            'slug' => 'wedding',
            'status' => Event::STATUS_PUBLISHED,
            'event_date' => '2027-09-25',
            'private_rsvp' => true,
        ], $attributes));
    }

    private function invite(Event $event, string $name, int $seats): Guest
    {
        $guest = $event->guests()->make(['name' => $name, 'party_size' => $seats]);
        $guest->issueInvitation();
        $guest->save();

        return $guest;
    }

    private function headers(Guest $guest): array
    {
        return ['Authorization' => 'Bearer ' . $guest->invitation_token];
    }

    private function reply(Event $event, Guest $guest, string $status, int $seats)
    {
        return $this->putJson("/api/public/events/{$event->slug}/household-rsvp", [
            'attendance_status' => $status,
            'confirmed_seats' => $seats,
        ], $this->headers($guest));
    }
}
