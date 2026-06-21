<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Event;
use App\Models\Registration;
use App\Models\Refund;
use App\Models\TicketCategory;
use App\Models\LuckyDrawWinner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LuckyDrawTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Truncate tables for a clean slate
        \Illuminate\Support\Facades\Schema::disableForeignKeyConstraints();
        LuckyDrawWinner::truncate();
        Refund::truncate();
        Registration::truncate();
        TicketCategory::truncate();
        Event::truncate();
        User::truncate();
        \Illuminate\Support\Facades\Schema::enableForeignKeyConstraints();
    }

    public function test_drawing_requires_authenticated_admin()
    {
        $event = Event::create([
            'name' => 'Joy draw event',
            'location' => 'Jakarta',
            'start_date' => '2026-06-01',
            'end_date' => '2026-06-03',
            'start_time' => '08:00:00',
            'end_time' => '17:00:00',
            'capacity' => 100,
            'is_configured' => true,
        ]);

        // 1. Unauthenticated request
        $response = $this->postJson("/api/lucky-draw", [
            'event_id' => $event->id,
            'prize_name' => 'TV',
        ]);
        $response->assertStatus(401);

        // 2. Authenticated but participant role
        $participant = User::create([
            'name' => 'Participant Test',
            'email' => 'participant@test.com',
            'role' => 'participant',
            'password' => bcrypt('password'),
        ]);

        $response = $this->actingAs($participant, 'sanctum')->postJson("/api/lucky-draw", [
            'event_id' => $event->id,
            'prize_name' => 'TV',
        ]);
        $response->assertStatus(403);

        // 3. Authenticated Admin role
        $admin = User::create([
            'name' => 'Admin Test',
            'email' => 'admin@joyvent.com',
            'role' => 'admin',
            'password' => bcrypt('password'),
        ]);

        $ticketCategory = TicketCategory::create([
            'event_id' => $event->id,
            'name' => 'VIP',
            'price' => 500000,
            'quota' => 10,
        ]);

        $candidateUser = User::create([
            'name' => 'Candidate User',
            'email' => 'candidate@test.com',
            'role' => 'participant',
            'password' => bcrypt('password'),
        ]);

        Registration::create([
            'user_id' => $candidateUser->id,
            'event_id' => $event->id,
            'ticket_category_id' => $ticketCategory->id,
            'qr_code' => 'QR-TEST',
            'is_checked_in' => true,
            'status' => 'confirmed',
            'registration_status' => 'active',
            'payment_status' => 'paid',
        ]);

        $response = $this->actingAs($admin, 'sanctum')->postJson("/api/lucky-draw", [
            'event_id' => $event->id,
            'prize_name' => 'TV',
        ]);
        $response->assertStatus(200);
        $response->assertJsonPath('success', true);
    }

    public function test_only_valid_checked_in_active_paid_candidates_can_win()
    {
        $admin = User::create([
            'name' => 'Admin Test',
            'email' => 'admin@joyvent.com',
            'role' => 'admin',
            'password' => bcrypt('password'),
        ]);

        $event = Event::create([
            'name' => 'Joy draw event',
            'location' => 'Jakarta',
            'start_date' => '2026-06-01',
            'end_date' => '2026-06-03',
            'capacity' => 100,
            'is_configured' => true,
        ]);

        $ticketCategory = TicketCategory::create([
            'event_id' => $event->id,
            'name' => 'VIP',
            'price' => 500000,
            'quota' => 10,
        ]);

        // Candidate 1: Not checked-in
        $user1 = User::create([
            'name' => 'User 1',
            'email' => 'user1@test.com',
            'password' => bcrypt('password'),
        ]);
        $reg1 = Registration::create([
            'user_id' => $user1->id,
            'event_id' => $event->id,
            'ticket_category_id' => $ticketCategory->id,
            'qr_code' => 'QR-1',
            'is_checked_in' => false,
            'registration_status' => 'active',
            'payment_status' => 'paid',
        ]);

        // Candidate 2: Checked-in, but unpaid
        $user2 = User::create([
            'name' => 'User 2',
            'email' => 'user2@test.com',
            'password' => bcrypt('password'),
        ]);
        $reg2 = Registration::create([
            'user_id' => $user2->id,
            'event_id' => $event->id,
            'ticket_category_id' => $ticketCategory->id,
            'qr_code' => 'QR-2',
            'is_checked_in' => true,
            'registration_status' => 'active',
            'payment_status' => 'pending',
        ]);

        // Candidate 3: Checked-in, paid, but cancelled
        $user3 = User::create([
            'name' => 'User 3',
            'email' => 'user3@test.com',
            'password' => bcrypt('password'),
        ]);
        $reg3 = Registration::create([
            'user_id' => $user3->id,
            'event_id' => $event->id,
            'ticket_category_id' => $ticketCategory->id,
            'qr_code' => 'QR-3',
            'is_checked_in' => true,
            'registration_status' => 'cancelled',
            'payment_status' => 'paid',
        ]);

        // Candidate 4: Valid (checked-in, active, paid)
        $user4 = User::create([
            'name' => 'User 4',
            'email' => 'user4@test.com',
            'password' => bcrypt('password'),
        ]);
        $reg4 = Registration::create([
            'user_id' => $user4->id,
            'event_id' => $event->id,
            'ticket_category_id' => $ticketCategory->id,
            'qr_code' => 'QR-4',
            'is_checked_in' => true,
            'registration_status' => 'active',
            'payment_status' => 'paid',
        ]);

        // Draw
        $response = $this->actingAs($admin, 'sanctum')->postJson("/api/lucky-draw", [
            'event_id' => $event->id,
            'prize_name' => 'TV',
        ]);

        $response->assertStatus(200);
        $response->assertJsonPath('data.registration_id', $reg4->id);
    }

    public function test_excludes_refund_pending_and_approved_tickets()
    {
        $admin = User::create([
            'name' => 'Admin Test',
            'email' => 'admin@joyvent.com',
            'role' => 'admin',
            'password' => bcrypt('password'),
        ]);

        $event = Event::create([
            'name' => 'Joy draw event',
            'location' => 'Jakarta',
            'start_date' => '2026-06-01',
            'end_date' => '2026-06-03',
            'capacity' => 100,
            'is_configured' => true,
        ]);

        $ticketCategory = TicketCategory::create([
            'event_id' => $event->id,
            'name' => 'VIP',
            'price' => 500000,
            'quota' => 10,
        ]);

        // Candidate 1: Valid but refund is pending
        $user1 = User::create([
            'name' => 'User 1',
            'email' => 'user1@test.com',
            'password' => bcrypt('password'),
        ]);
        $reg1 = Registration::create([
            'user_id' => $user1->id,
            'event_id' => $event->id,
            'ticket_category_id' => $ticketCategory->id,
            'qr_code' => 'QR-1',
            'is_checked_in' => true,
            'registration_status' => 'active',
            'payment_status' => 'paid',
        ]);
        Refund::create([
            'registration_id' => $reg1->id,
            'amount' => 500000,
            'status' => 'pending',
            'reason' => 'test'
        ]);

        // Candidate 2: Valid but refund is approved
        $user2 = User::create([
            'name' => 'User 2',
            'email' => 'user2@test.com',
            'password' => bcrypt('password'),
        ]);
        $reg2 = Registration::create([
            'user_id' => $user2->id,
            'event_id' => $event->id,
            'ticket_category_id' => $ticketCategory->id,
            'qr_code' => 'QR-2',
            'is_checked_in' => true,
            'registration_status' => 'active',
            'payment_status' => 'paid',
        ]);
        Refund::create([
            'registration_id' => $reg2->id,
            'amount' => 500000,
            'status' => 'approved',
            'reason' => 'test'
        ]);

        // Candidate 3: Valid and refund is rejected (should be eligible)
        $user3 = User::create([
            'name' => 'User 3',
            'email' => 'user3@test.com',
            'password' => bcrypt('password'),
        ]);
        $reg3 = Registration::create([
            'user_id' => $user3->id,
            'event_id' => $event->id,
            'ticket_category_id' => $ticketCategory->id,
            'qr_code' => 'QR-3',
            'is_checked_in' => true,
            'registration_status' => 'active',
            'payment_status' => 'paid',
        ]);
        Refund::create([
            'registration_id' => $reg3->id,
            'amount' => 500000,
            'status' => 'rejected',
            'reason' => 'test'
        ]);

        // Draw
        $response = $this->actingAs($admin, 'sanctum')->postJson("/api/lucky-draw", [
            'event_id' => $event->id,
            'prize_name' => 'TV',
        ]);

        $response->assertStatus(200);
        $response->assertJsonPath('data.registration_id', $reg3->id);
    }

    public function test_excludes_users_that_already_won()
    {
        $admin = User::create([
            'name' => 'Admin Test',
            'email' => 'admin@joyvent.com',
            'role' => 'admin',
            'password' => bcrypt('password'),
        ]);

        $event = Event::create([
            'name' => 'Joy draw event',
            'location' => 'Jakarta',
            'start_date' => '2026-06-01',
            'end_date' => '2026-06-03',
            'capacity' => 100,
            'is_configured' => true,
        ]);

        $ticketCategory = TicketCategory::create([
            'event_id' => $event->id,
            'name' => 'VIP',
            'price' => 500000,
            'quota' => 10,
        ]);

        $user = User::create([
            'name' => 'User',
            'email' => 'user@test.com',
            'password' => bcrypt('password'),
        ]);

        // Ticket 1: Already Won
        $reg1 = Registration::create([
            'user_id' => $user->id,
            'event_id' => $event->id,
            'ticket_category_id' => $ticketCategory->id,
            'qr_code' => 'QR-1',
            'is_checked_in' => true,
            'registration_status' => 'active',
            'payment_status' => 'paid',
        ]);
        LuckyDrawWinner::create([
            'event_id' => $event->id,
            'registration_id' => $reg1->id,
            'prize_name' => 'Car',
            'won_at' => now(),
        ]);

        // Ticket 2: Owned by same User (Should be excluded)
        $reg2 = Registration::create([
            'user_id' => $user->id,
            'event_id' => $event->id,
            'ticket_category_id' => $ticketCategory->id,
            'qr_code' => 'QR-2',
            'is_checked_in' => true,
            'registration_status' => 'active',
            'payment_status' => 'paid',
        ]);

        // Draw
        $response = $this->actingAs($admin, 'sanctum')->postJson("/api/lucky-draw", [
            'event_id' => $event->id,
            'prize_name' => 'Bike',
        ]);

        $response->assertStatus(404); // No eligible candidates found
    }

    public function test_hybrid_mode_draws_all_participants()
    {
        $admin = User::create([
            'name' => 'Admin Test',
            'email' => 'admin@joyvent.com',
            'role' => 'admin',
            'password' => bcrypt('password'),
        ]);

        $event = Event::create([
            'name' => 'Joy draw event',
            'location' => 'Jakarta',
            'start_date' => '2026-06-01',
            'end_date' => '2026-06-03',
            'capacity' => 100,
            'is_configured' => true,
        ]);

        $ticketCategory = TicketCategory::create([
            'event_id' => $event->id,
            'name' => 'VIP',
            'price' => 500000,
            'quota' => 10,
        ]);

        // User not checked in, but paid and active
        $user = User::create([
            'name' => 'User',
            'email' => 'user@test.com',
            'password' => bcrypt('password'),
        ]);
        $reg = Registration::create([
            'user_id' => $user->id,
            'event_id' => $event->id,
            'ticket_category_id' => $ticketCategory->id,
            'qr_code' => 'QR-1',
            'is_checked_in' => false,
            'registration_status' => 'active',
            'payment_status' => 'paid',
        ]);

        // Draw in default mode (checked_in_only) -> should fail (404)
        $response = $this->actingAs($admin, 'sanctum')->postJson("/api/lucky-draw", [
            'event_id' => $event->id,
            'prize_name' => 'TV',
            'lucky_draw_mode' => 'checked_in_only'
        ]);
        $response->assertStatus(404);

        // Draw in all_participants mode -> should succeed (200)
        $response = $this->actingAs($admin, 'sanctum')->postJson("/api/lucky-draw", [
            'event_id' => $event->id,
            'prize_name' => 'TV',
            'lucky_draw_mode' => 'all_participants'
        ]);
        $response->assertStatus(200);
        $response->assertJsonPath('data.registration_id', $reg->id);
    }

    public function test_my_wins_only_returns_logged_in_user_wins()
    {
        $event = Event::create([
            'name' => 'Joy Event',
            'location' => 'Jakarta',
            'start_date' => '2026-06-01',
            'end_date' => '2026-06-03',
            'capacity' => 100,
            'is_configured' => true,
        ]);

        $ticketCategory = TicketCategory::create([
            'event_id' => $event->id,
            'name' => 'VIP',
            'price' => 500000,
            'quota' => 10,
        ]);

        $user1 = User::create([
            'name' => 'User 1',
            'email' => 'user1@test.com',
            'password' => bcrypt('password'),
        ]);

        $user2 = User::create([
            'name' => 'User 2',
            'email' => 'user2@test.com',
            'password' => bcrypt('password'),
        ]);

        $reg1 = Registration::create([
            'user_id' => $user1->id,
            'event_id' => $event->id,
            'ticket_category_id' => $ticketCategory->id,
            'qr_code' => 'QR-1',
            'is_checked_in' => true,
            'registration_status' => 'active',
            'payment_status' => 'paid',
        ]);

        $reg2 = Registration::create([
            'user_id' => $user2->id,
            'event_id' => $event->id,
            'ticket_category_id' => $ticketCategory->id,
            'qr_code' => 'QR-2',
            'is_checked_in' => true,
            'registration_status' => 'active',
            'payment_status' => 'paid',
        ]);

        $win1 = LuckyDrawWinner::create([
            'event_id' => $event->id,
            'registration_id' => $reg1->id,
            'prize_name' => 'Car',
            'won_at' => now(),
        ]);

        $win2 = LuckyDrawWinner::create([
            'event_id' => $event->id,
            'registration_id' => $reg2->id,
            'prize_name' => 'Bike',
            'won_at' => now(),
        ]);

        // Request wins as User 1
        $response = $this->actingAs($user1, 'sanctum')->getJson("/api/lucky-draw/my-wins");

        $response->assertStatus(200);
        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.id', $win1->id);
        $response->assertJsonPath('data.0.prize_name', 'Car');
        $response->assertJsonPath('data.0.event_name', 'Joy Event');
    }
}
