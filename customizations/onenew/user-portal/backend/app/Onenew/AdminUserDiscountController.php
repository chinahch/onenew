<?php
namespace App\Onenew;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

final class AdminUserDiscountController extends Controller
{
    public function index(Request $request)
    {
        $input = $request->validate([
            'user_id' => 'required|integer|min:1',
        ]);
        return response()->json([
            'items' => app(UserDiscountService::class)->listForUser((int) $input['user_id']),
        ]);
    }

    public function store(Request $request)
    {
        $input = $request->validate([
            'user_id' => 'required|integer|min:1',
            'type' => 'required|string|in:percent,amount',
            'value' => 'required|numeric|min:0.01',
            'expires_days' => 'nullable|integer|min:0|max:3650',
            'code' => 'nullable|string|max:32',
            'remark' => 'nullable|string|max:120',
        ]);

        $type = (string) $input['type'];
        $rawValue = $type === 'percent'
            ? (int) round((float) $input['value'])
            : (int) round((float) $input['value'] * 100);
        $expiresDays = isset($input['expires_days']) && (int) $input['expires_days'] > 0
            ? (int) $input['expires_days']
            : null;
        $adminId = $request->user()?->id ? (int) $request->user()->id : null;

        $item = app(UserDiscountService::class)->create(
            (int) $input['user_id'],
            $type,
            $rawValue,
            $expiresDays,
            $input['code'] ?? null,
            $input['remark'] ?? null,
            $adminId
        );

        return response()->json(['item' => $item], 201);
    }

    public function revoke(int $id)
    {
        return response()->json([
            'item' => app(UserDiscountService::class)->revoke($id),
        ]);
    }
}
