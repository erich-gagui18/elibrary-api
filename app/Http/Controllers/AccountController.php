<?php

namespace App\Http\Controllers;

use App\Models\Bookmark;
use App\Models\Download;
use App\Models\LibraryItem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AccountController extends Controller
{
    /** GET /api/account/summary : what the Account page shows (same on the website and in the app). */
    public function summary(Request $request): JsonResponse
    {
        $user = $request->user();
        $limit = (int) config('elibrary.member_download_limit');
        $used = Download::where('user_id', $user->id)->count();

        $recent = Download::with('book:id,title,author')
            ->where('user_id', $user->id)
            ->latest()->latest('id')
            ->limit(8)
            ->get()
            ->map(fn ($d) => [
                'book_id' => $d->book_id,
                'title'   => $d->book?->title,
                'author'  => $d->book?->author,
                'at'      => $d->created_at?->toIso8601String(),
            ])
            ->values();

        return response()->json([
            'name'            => $user->name,
            'email'           => $user->email,
            'role'            => $user->role ?? 'member',
            'member_since'    => $user->created_at?->toDateString(),
            'email_confirmed' => $user->email_verified_at !== null,
            'downloads'       => ['limit' => $limit, 'used' => $used, 'remaining' => max(0, $limit - $used)],
            'stats' => [
                'saved'     => LibraryItem::where('user_id', $user->id)->count(),
                'favorites' => LibraryItem::where('user_id', $user->id)->where('is_favorite', true)->count(),
                'bookmarks' => Bookmark::where('user_id', $user->id)->count(),
                'downloads' => $used,
            ],
            'recent_downloads' => $recent,
        ]);
    }
}
