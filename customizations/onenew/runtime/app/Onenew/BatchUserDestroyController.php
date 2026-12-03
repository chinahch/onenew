<?php

namespace App\Onenew;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Plugin\HookManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

class BatchUserDestroyController extends Controller
{
    public function destroy(Request $request)
    {
        $data = $request->validate([
            'user_ids' => 'required|array|min:1|max:200',
            'user_ids.*' => 'integer|min:1',
        ]);

        $ids = array_values(array_unique(array_map('intval', $data['user_ids'])));
        $users = User::whereIn('id', $ids)->get();

        $deleted = 0;
        $skippedAdmins = 0;
        $morphClass = (new User())->getMorphClass();

        foreach ($users as $user) {
            if ($user->is_admin) {
                $skippedAdmins++;
                continue;
            }
            HookManager::call('admin.user.destroy.before', [
                'user' => $user,
                'request' => $request,
            ]);
            DB::transaction(function () use ($user, $morphClass): void {
                $user->orders()->delete();
                $user->codes()->delete();
                $user->stat()->delete();
                $user->tickets()->delete();
                PersonalAccessToken::where('tokenable_type', $morphClass)
                    ->where('tokenable_id', $user->id)
                    ->delete();
                $user->delete();
            });
            HookManager::call('admin.user.destroy.after', [
                'user' => $user,
                'request' => $request,
            ]);
            $deleted++;
        }

        return response()->json([
            'deleted' => $deleted,
            'skipped_admins' => $skippedAdmins,
        ])->header('Cache-Control', 'no-store');
    }
}
