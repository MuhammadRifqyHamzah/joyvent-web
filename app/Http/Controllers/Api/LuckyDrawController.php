<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

use App\Models\Registration;
use App\Models\LuckyDrawWinner;

class LuckyDrawController extends Controller
{
    public function draw(Request $request)
    {
        $request->validate([
            'event_id' => 'required|exists:events,id',
            'prize_name' => 'required|string',
            'lucky_draw_mode' => 'nullable|string|in:checked_in_only,all_participants',
        ]);

        if (auth()->user()->role !== 'admin') {
            return response()->json([
                'message' => 'Unauthorized. Admin role required.'
            ], 403);
        }

        $mode = $request->input('lucky_draw_mode', 'checked_in_only');

        // Mencegah pemenang ganda (berdasarkan User ID)
        $winnerUserIds = \DB::table('lucky_draw_winners')
            ->join('registrations', 'lucky_draw_winners.registration_id', '=', 'registrations.id')
            ->where('lucky_draw_winners.event_id', $request->event_id)
            ->pluck('registrations.user_id');

        $query = Registration::where('event_id', $request->event_id)
            ->where('registration_status', 'active')
            ->where('payment_status', 'paid')
            ->where('status', '!=', 'cancelled')
            ->whereNotIn('user_id', $winnerUserIds)
            // Cek tidak sedang refund pending dan tidak refund approved
            ->where(function ($q) {
                $q->whereDoesntHave('refund')
                    ->orWhereHas('refund', function ($qr) {
                        $qr->whereNotIn('status', ['pending', 'approved']);
                    });
            });

        if ($mode === 'checked_in_only') {
            $query->where('is_checked_in', 1);
        }

        $winner = $query->inRandomOrder()->first();

        if (!$winner) {
            return response()->json([
                'success' => false,
                'message' => 'Tidak ada kandidat peserta yang memenuhi syarat undian.'
            ], 404);
        }

        // Simpan winner
        $luckyWinner = LuckyDrawWinner::create([
            'event_id' => $request->event_id,
            'registration_id' => $winner->id,
            'prize_name' => $request->prize_name,
            'won_at' => now()
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Lucky draw berhasil',
            'winner' => $winner->load('user'),
            'data' => $luckyWinner
        ]);
    }
 
    public function getWinners($eventId)
    {
        $winners = LuckyDrawWinner::with('registration.user')
            ->where('event_id', $eventId)
            ->orderBy('won_at', 'desc')
            ->get();
 
        return response()->json([
            'success' => true,
            'data' => $winners
        ]);
    }

    public function getMyWins(Request $request)
    {
        $userId = $request->user()->id;

        $wins = LuckyDrawWinner::whereHas('registration', function ($query) use ($userId) {
            $query->where('user_id', $userId);
        })
        ->with('event')
        ->orderBy('won_at', 'desc')
        ->get()
        ->map(function ($win) {
            return [
                'id' => $win->id,
                'event_name' => $win->event->name ?? 'JoyVent Event',
                'event_id' => $win->event_id,
                'prize_name' => $win->prize_name,
                'won_at' => $win->won_at ? \Carbon\Carbon::parse($win->won_at)->format('Y-m-d H:i:s') : ($win->created_at ? \Carbon\Carbon::parse($win->created_at)->format('Y-m-d H:i:s') : null),
            ];
        });

        return response()->json([
            'success' => true,
            'data' => $wins
        ]);
    }
}