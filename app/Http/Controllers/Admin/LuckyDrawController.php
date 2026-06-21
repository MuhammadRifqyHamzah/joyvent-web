<?php
 
namespace App\Http\Controllers\Admin;
 
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Event;
use App\Models\Registration;
use App\Models\LuckyDrawWinner;
 
class LuckyDrawController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | DISPLAY LUCKY DRAW RAFFLE SCREEN
    |--------------------------------------------------------------------------
    */
 
    public function index(Event $event, Request $request)
    {
        return redirect()->route('admin.events.show', ['event' => $event->id, 'tab' => 'lucky_draw']);
    }
 
    /*
    |--------------------------------------------------------------------------
    | RECORD RAFFLE WINNER (AJAX / POST)
    |--------------------------------------------------------------------------
    */
 
    public function draw(Request $request)
    {
        $request->validate([
            'event_id' => 'required|exists:events,id',
            'prize_name' => 'required|string|max:255',
            'lucky_draw_mode' => 'nullable|string|in:checked_in_only,all_participants',
        ]);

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
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Tidak ada kandidat peserta yang memenuhi syarat undian.'
                ], 404);
            }
            return redirect()
                ->back()
                ->with('error', 'Tidak ada kandidat peserta yang memenuhi syarat undian.');
        }

        // Create the winner entry
        $luckyWinner = LuckyDrawWinner::create([
            'event_id' => $request->event_id,
            'registration_id' => $winner->id,
            'prize_name' => $request->prize_name,
            'won_at' => now(),
        ]);

        // If request expects JSON (from our neon JS Slot Machine), return API payload
        if ($request->expectsJson() || $request->ajax()) {
            return response()->json([
                'success' => true,
                'message' => '🎉 Pemenang berhasil terpilih secara acak!',
                'data' => $luckyWinner->load('registration.user')
            ]);
        }

        return redirect()
            ->back()
            ->with('success', "🎉 Selamat! Pemenang undian berhasil disimpan!");
    }
 
    /*
    |--------------------------------------------------------------------------
    | RESET / DELETE A WINNER ENTRY
    |--------------------------------------------------------------------------
    */
 
    public function destroy($id)
    {
        $winner = LuckyDrawWinner::findOrFail($id);
        $winner->delete();
 
        return redirect()
            ->back()
            ->with('success', '🗑 Data pemenang undian berhasil di-reset!');
    }
}
