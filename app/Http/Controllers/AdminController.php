<?php

namespace App\Http\Controllers;

use App\Models\AgentLog;
use App\Models\Book;
use App\Models\Download;
use App\Models\GuestSession;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class AdminController extends Controller
{
    /** GET /api/admin/stats (admin only): everything the website's dashboard shows, in one call. */
    public function stats(): JsonResponse
    {
        $days = 14;

        // Downloads per day for the last 14 days, zero-filled so the chart has no gaps.
        $perDay = Download::where('created_at', '>=', now()->subDays($days - 1)->startOfDay())
            ->selectRaw('DATE(created_at) as day, COUNT(*) as total')
            ->groupBy('day')
            ->pluck('total', 'day');

        $series = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $date = now()->subDays($i)->toDateString();
            $series[] = ['date' => $date, 'downloads' => (int) ($perDay[$date] ?? 0)];
        }

        $topBooks = Download::select('book_id', DB::raw('COUNT(*) as downloads'))
            ->groupBy('book_id')
            ->orderByDesc('downloads')
            ->orderBy('book_id')
            ->limit(5)
            ->with('book:id,title,author')
            ->get()
            ->map(fn ($d) => [
                'book_id'   => $d->book_id,
                'title'     => $d->book?->title,
                'author'    => $d->book?->author,
                'downloads' => (int) $d->downloads,
            ]);

        $byCategory = Download::join('books', 'books.id', '=', 'downloads.book_id')
            ->select('books.category', DB::raw('COUNT(*) as downloads'))
            ->groupBy('books.category')
            ->orderByDesc('downloads')
            ->limit(8)
            ->get()
            ->map(fn ($r) => ['category' => $r->category ?: 'General', 'downloads' => (int) $r->downloads]);

        $recentDownloads = Download::with(['book:id,title', 'user:id,name'])
            ->latest()->latest('id')
            ->limit(10)
            ->get()
            ->map(fn ($d) => [
                'book' => $d->book?->title,
                'who'  => $d->user?->name ?? 'Guest',
                'kind' => $d->user_id ? 'member' : 'guest',
                'at'   => $d->created_at?->toIso8601String(),
            ]);

        $recentMembers = User::latest('id')->limit(5)->get()
            ->map(fn ($u) => [
                'name'  => $u->name,
                'email' => $u->email,
                'role'  => $u->role ?? 'member',
                'at'    => $u->created_at?->toIso8601String(),
            ]);

        // Which tools the assistant used most (from the latest 1,000 requests).
        $toolUses = [];
        foreach (AgentLog::whereNotNull('tools')->latest('id')->limit(1000)->pluck('tools') as $csv) {
            foreach (array_filter(explode(',', $csv)) as $name) {
                $toolUses[$name] = ($toolUses[$name] ?? 0) + 1;
            }
        }
        arsort($toolUses);
        $byTool = collect($toolUses)->take(6)
            ->map(fn ($n, $name) => ['name' => $name, 'uses' => $n])->values();

        return response()->json([
            'generated_at' => now()->toIso8601String(),
            'totals' => [
                'books'              => Book::count(),
                'accounts'           => User::count(),
                'guest_sessions'     => GuestSession::count(),
                'downloads'          => Download::count(),
                'downloads_members'  => Download::whereNotNull('user_id')->count(),
                'downloads_guests'   => Download::whereNotNull('guest_session_id')->count(),
                'library_saves'      => DB::table('library_items')->count(),
                'favorites'          => DB::table('library_items')->where('is_favorite', true)->count(),
            ],
            'downloads_per_day' => $series,
            'top_books'         => $topBooks,
            'by_category'       => $byCategory,
            'assistant' => [
                'requests' => AgentLog::count(),
                'chained'  => AgentLog::where('tool_count', '>=', 2)->count(), // two or more chained tool calls
                'failed'   => AgentLog::where('failed', true)->count(),
                'by_tool'  => $byTool,
            ],
            'recent_downloads' => $recentDownloads,
            'recent_members'   => $recentMembers,
        ]);
    }
}
